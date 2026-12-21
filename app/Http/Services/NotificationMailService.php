<?php

namespace App\Http\Services;

use App\Mail\CommitVarianceMail;
use App\Mail\OrderApprovalReminderMail;
use App\Mail\WastageApprovedMail;
use App\Models\Entity;
use App\Models\Setting;
use App\Models\StoreBranch;
use App\Models\StoreOrder;
use App\Models\User;
use App\Models\Wastage;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The no-reply mailbox the system sends its notification emails from (Administration > Email
 * Notifications), and the emails it sends. The SMTP account lives in the `settings` table, its
 * password encrypted, and the mailer is built from it at send time, so nothing in .env changes.
 *
 * Notifications:
 *  - Commit variance: the store is told which lines CS Mass Commits committed at a quantity other
 *    than the one it ordered (`sendCommitVariance()`), at the store's emails in Store Branches.
 *  - Wastage approved: a wastage of the store got its final approval (`sendWastageApproved()`), at
 *    the store's Wastage Approval Email in Store Branches only.
 *  - Orders waiting for approval: approvers are reminded of the mass orders still waiting for them
 *    close to the delivery (`sendApprovalReminder()`), at their own login emails. When and to whom
 *    is OrderApprovalReminderService's.
 */
class NotificationMailService
{
    public const DRIVER_SMTP = 'smtp';

    /** Writes the email to the log instead of sending it: for trying the feature out. */
    public const DRIVER_LOG = 'log';

    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /** Settings keys, all under one prefix. */
    private const KEYS = [
        'from_name' => 'notification_mail.from_name',
        'from_address' => 'notification_mail.from_address',
        'driver' => 'notification_mail.driver',
        'host' => 'notification_mail.host',
        'port' => 'notification_mail.port',
        'encryption' => 'notification_mail.encryption',
        'username' => 'notification_mail.username',
        'password' => 'notification_mail.password',
        'commit_variance_enabled' => 'notification_mail.commit_variance_enabled',
        'wastage_approval_enabled' => 'notification_mail.wastage_approval_enabled',
        'approval_reminder_enabled' => 'notification_mail.approval_reminder_enabled',
        'approval_reminder_days_before' => 'notification_mail.approval_reminder_days_before',
        'approval_reminder_time_1' => 'notification_mail.approval_reminder_time_1',
        'approval_reminder_time_2' => 'notification_mail.approval_reminder_time_2',
    ];

    /** The most days before the delivery the approval reminder may start. */
    public const MAX_REMINDER_DAYS = 14;

    /** The Store Branches field that says who is emailed when a wastage of the store is approved. */
    public const WASTAGE_APPROVAL_FIELD = 'wastage_approval_email';

    /**
     * The Store Branches fields that hold the store's emails ("Head Chef Email" and so on). Each may
     * hold several addresses, separated by commas or semicolons.
     */
    public const BRANCH_EMAIL_FIELDS = [
        'head_chef' => 'Head Chef Email',
        'director_operations' => 'Director of Operations Email',
        'vp_operations' => 'VP of Operations Email',
        'aom' => 'AOM Email',
    ];

    /** The settings for the page. The password itself never leaves the server. */
    public function settings(): array
    {
        return [
            'from_name' => (string) Setting::get(self::KEYS['from_name'], 'DAVID Notifications (no-reply)'),
            'from_address' => (string) Setting::get(self::KEYS['from_address'], ''),
            'driver' => (string) Setting::get(self::KEYS['driver'], self::DRIVER_SMTP),
            'host' => (string) Setting::get(self::KEYS['host'], ''),
            'port' => (int) Setting::get(self::KEYS['port'], 587),
            'encryption' => (string) Setting::get(self::KEYS['encryption'], 'tls'),
            'username' => (string) Setting::get(self::KEYS['username'], ''),
            'has_password' => Setting::get(self::KEYS['password']) !== null && Setting::get(self::KEYS['password']) !== '',
            'commit_variance_enabled' => (bool) Setting::get(self::KEYS['commit_variance_enabled'], false),
            'wastage_approval_enabled' => (bool) Setting::get(self::KEYS['wastage_approval_enabled'], false),
            'approval_reminder_enabled' => (bool) Setting::get(self::KEYS['approval_reminder_enabled'], false),
            'approval_reminder_days_before' => (int) Setting::get(self::KEYS['approval_reminder_days_before'], 2),
            'approval_reminder_time_1' => (string) Setting::get(self::KEYS['approval_reminder_time_1'], '09:00'),
            'approval_reminder_time_2' => (string) Setting::get(self::KEYS['approval_reminder_time_2'], '16:00'),
        ];
    }

    /**
     * Save the page. A blank password keeps the one saved before.
     *
     * @param  array{from_name: string, from_address: string, driver: string, host: ?string, port: ?int, encryption: string, username: ?string, password: ?string, commit_variance_enabled: bool, wastage_approval_enabled?: bool, approval_reminder_enabled?: bool, approval_reminder_days_before?: int, approval_reminder_time_1?: string, approval_reminder_time_2?: ?string}  $data
     */
    public function save(array $data): void
    {
        Setting::set(self::KEYS['from_name'], trim($data['from_name']));
        Setting::set(self::KEYS['from_address'], trim($data['from_address']));
        Setting::set(self::KEYS['driver'], $data['driver']);
        Setting::set(self::KEYS['host'], trim((string) ($data['host'] ?? '')));
        Setting::set(self::KEYS['port'], (int) ($data['port'] ?? 587), 'integer');
        Setting::set(self::KEYS['encryption'], $data['encryption']);
        Setting::set(self::KEYS['username'], trim((string) ($data['username'] ?? '')));
        Setting::set(self::KEYS['commit_variance_enabled'], $data['commit_variance_enabled'] ? '1' : '0', 'boolean');
        Setting::set(self::KEYS['wastage_approval_enabled'], ! empty($data['wastage_approval_enabled']) ? '1' : '0', 'boolean');

        Setting::set(self::KEYS['approval_reminder_enabled'], ! empty($data['approval_reminder_enabled']) ? '1' : '0', 'boolean');

        // Left alone when the caller does not send them.
        if (isset($data['approval_reminder_days_before'])) {
            Setting::set(self::KEYS['approval_reminder_days_before'], (int) $data['approval_reminder_days_before'], 'integer');
        }
        if (isset($data['approval_reminder_time_1'])) {
            Setting::set(self::KEYS['approval_reminder_time_1'], $data['approval_reminder_time_1']);
            Setting::set(self::KEYS['approval_reminder_time_2'], (string) ($data['approval_reminder_time_2'] ?? ''));
        }

        if (($data['password'] ?? '') !== '') {
            Setting::set(self::KEYS['password'], Crypt::encryptString($data['password']));
        }
    }

    /** Whether the commit variance email is switched on and has an account to send from. */
    public function commitVarianceEnabled(): bool
    {
        $settings = $this->settings();

        return $settings['commit_variance_enabled'] && $this->hasAccount($settings);
    }

    /** Whether the wastage approved email is switched on and has an account to send from. */
    public function wastageApprovalEnabled(): bool
    {
        $settings = $this->settings();

        return $settings['wastage_approval_enabled'] && $this->hasAccount($settings);
    }

    /** Whether the approval reminder email is switched on and has an account to send from. */
    public function approvalReminderEnabled(): bool
    {
        $settings = $this->settings();

        return $settings['approval_reminder_enabled'] && $this->hasAccount($settings);
    }

    private function hasAccount(array $settings): bool
    {
        return $settings['from_address'] !== ''
            && ($settings['driver'] === self::DRIVER_LOG || $settings['host'] !== '');
    }

    /**
     * A mailer for the saved account, or for the account typed on the page (`$override`) while it
     * is being tried out before saving. A blank password in `$override` uses the saved one.
     */
    public function mailer(?array $override = null): Mailer
    {
        $settings = array_merge($this->settings(), $override ?? []);

        if ($settings['driver'] === self::DRIVER_LOG) {
            return Mail::build(['transport' => 'log', 'channel' => null]);
        }

        $password = ($override['password'] ?? '') !== '' ? $override['password'] : $this->savedPassword();

        return Mail::build([
            'transport' => 'smtp',
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'encryption' => $settings['encryption'] === 'none' ? null : $settings['encryption'],
            'username' => $settings['username'] !== '' ? $settings['username'] : null,
            'password' => $password !== '' ? $password : null,
            'timeout' => 20,
        ]);
    }

    /**
     * Log in to the SMTP server with the account, and send a test email to `$sendTo` if given.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(?array $override = null, ?string $sendTo = null): array
    {
        $settings = array_merge($this->settings(), $override ?? []);

        try {
            $mailer = $this->mailer($override);
            $transport = $mailer->getSymfonyTransport();

            if (method_exists($transport, 'start')) {
                $transport->start(); // connects and logs in, or throws
            }

            if ($sendTo) {
                $mailer->raw(
                    "This is a test email from the DAVID Inventory System.\n\n"
                    ."It was sent from the no-reply notification mailbox set up in Administration > Email Notifications. "
                    ."Do not reply to it: replies to this mailbox are not read.",
                    fn ($message) => $message->to($sendTo)
                        ->from($settings['from_address'], $settings['from_name'])
                        ->subject('DAVID test email (no-reply)')
                );

                return ['ok' => true, 'message' => "Connected, and a test email was sent to {$sendTo}."];
            }

            return ['ok' => true, 'message' => $settings['driver'] === self::DRIVER_LOG
                ? 'Log only: emails are written to the application log, nothing is sent.'
                : "Connected to {$settings['host']} and logged in."];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'The connection failed: '.$e->getMessage()];
        }
    }

    /**
     * The store's email addresses from Store Branches, each once. Text that is not an email
     * address is left out.
     *
     * @return list<string>
     */
    public function recipientsFor(StoreBranch $branch): array
    {
        $addresses = [];

        foreach (array_keys(self::BRANCH_EMAIL_FIELDS) as $field) {
            foreach (self::splitAddresses((string) $branch->{$field}) as $address) {
                $addresses[strtolower($address)] ??= $address; // the same address in other letters: once
            }
        }

        return array_values($addresses);
    }

    /**
     * Who is emailed when a wastage of the store is approved: its Wastage Approval Email in Store
     * Branches, each address once. The store's other emails are not used.
     *
     * @return list<string>
     */
    public function wastageApprovalRecipientsFor(StoreBranch $branch): array
    {
        $addresses = [];

        foreach (self::splitAddresses((string) $branch->{self::WASTAGE_APPROVAL_FIELD}) as $address) {
            $addresses[strtolower($address)] ??= $address;
        }

        return array_values($addresses);
    }

    /**
     * The addresses in one Store Branches email field: separated by commas, semicolons or spaces,
     * keeping only valid email addresses.
     *
     * @return list<string>
     */
    public static function splitAddresses(string $value): array
    {
        return collect(preg_split('/[\s,;]+/', trim($value)) ?: [])
            ->filter(fn ($part) => $part !== '' && Validator::make(['e' => $part], ['e' => 'email'])->passes())
            ->values()
            ->all();
    }

    /**
     * Whether a committed line differs from what the store ordered (to 4 decimals) and that
     * committed quantity has not been emailed yet. A quantity changed again is emailed again.
     */
    public static function needsVarianceNotice(\App\Models\StoreOrderItem $line): bool
    {
        $committed = round((float) $line->quantity_commited, 4);

        if ($committed === round((float) $line->quantity_ordered, 4)) {
            return false;
        }

        return $line->commit_variance_notified_qty === null
            || round((float) $line->commit_variance_notified_qty, 4) !== $committed;
    }

    /**
     * Email the store the lines of its order that CS committed at a quantity other than the one it
     * ordered. Never throws: a mail problem must not undo or block the commit, so it is logged.
     *
     * @param  Collection<int, \App\Models\StoreOrderItem>  $lines  only the lines with a variance
     * @return bool whether an email was sent
     */
    public function sendCommitVariance(StoreOrder $order, Collection $lines, ?User $committedBy = null): bool
    {
        if ($lines->isEmpty() || ! $this->commitVarianceEnabled()) {
            return false;
        }

        $order->loadMissing(['store_branch', 'supplier']);
        $recipients = $order->store_branch ? $this->recipientsFor($order->store_branch) : [];

        if ($recipients === []) {
            Log::warning('Commit variance email not sent: the store has no email in Store Branches.', [
                'order_number' => $order->order_number,
                'store_branch_id' => $order->store_branch_id,
            ]);

            return false;
        }

        $settings = $this->settings();

        try {
            $this->mailer()->to($recipients)->send(
                (new CommitVarianceMail($order, $lines, $committedBy))->from($settings['from_address'], $settings['from_name'])
            );

            Log::info('Commit variance email sent.', [
                'order_number' => $order->order_number,
                'recipients' => $recipients,
                'lines' => $lines->count(),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::error('Commit variance email failed.', [
                'order_number' => $order->order_number,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Email the store's Wastage Approval Email the lines of a wastage that got its final approval.
     * Never throws: a mail problem must not undo or block the approval, so it is logged.
     *
     * @param  Collection<int, Wastage>  $lines  the approved lines of one wastage, of one store
     * @return bool whether an email was sent
     */
    public function sendWastageApproved(StoreBranch $branch, Collection $lines, ?User $approvedBy = null): bool
    {
        if ($lines->isEmpty() || ! $this->wastageApprovalEnabled()) {
            return false;
        }

        $wastageNo = $lines->first()->wastage_no;
        $recipients = $this->wastageApprovalRecipientsFor($branch);

        if ($recipients === []) {
            Log::info('Wastage approved email not sent: the store has no Wastage Approval Email in Store Branches.', [
                'wastage_no' => $wastageNo,
                'store_branch_id' => $branch->id,
            ]);

            return false;
        }

        $settings = $this->settings();

        try {
            $this->mailer()->to($recipients)->send(
                (new WastageApprovedMail($branch, $lines, $approvedBy))->from($settings['from_address'], $settings['from_name'])
            );

            Log::info('Wastage approved email sent.', [
                'wastage_no' => $wastageNo,
                'recipients' => $recipients,
                'lines' => $lines->count(),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::error('Wastage approved email failed.', [
                'wastage_no' => $wastageNo,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Email an approver the mass orders waiting for them. Never throws: a mail problem with one
     * approver must not keep the others from being reminded, so it is logged.
     *
     * @param  Collection<int, StoreOrder>  $orders  the orders they can approve now, of one entity
     * @return bool whether an email was sent
     */
    public function sendApprovalReminder(User $approver, Collection $orders, Entity $entity): bool
    {
        $recipients = self::splitAddresses((string) $approver->email);

        if ($orders->isEmpty() || $recipients === [] || ! $this->approvalReminderEnabled()) {
            return false;
        }

        $settings = $this->settings();

        try {
            $this->mailer()->to($recipients)->send(
                (new OrderApprovalReminderMail($approver, $orders, $entity))->from($settings['from_address'], $settings['from_name'])
            );

            Log::info('Order approval reminder sent.', ['user_id' => $approver->id, 'entity' => $entity->name, 'orders' => $orders->count()]);

            return true;
        } catch (Throwable $e) {
            Log::error('Order approval reminder failed.', ['user_id' => $approver->id, 'entity' => $entity->name, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function savedPassword(): string
    {
        $stored = (string) Setting::get(self::KEYS['password'], '');

        if ($stored === '') {
            return '';
        }

        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            // Saved under another APP_KEY: it has to be typed again.
            return '';
        }
    }
}
