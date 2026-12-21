<?php

namespace App\Http\Controllers;

use App\Http\Services\NotificationMailService;
use App\Http\Services\OrderApprovalReminderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration > Email Notifications: the no-reply SMTP mailbox the system sends its
 * notification emails from, and which notifications are switched on (commit variance,
 * wastage approved, orders waiting for approval).
 */
class EmailNotificationsController extends Controller
{
    public function __construct(private NotificationMailService $mail) {}

    public function index(): Response
    {
        return Inertia::render('EmailNotifications/Index', [
            'settings' => $this->mail->settings(),
            'encryptions' => NotificationMailService::ENCRYPTIONS,
            'recipientFields' => array_values(NotificationMailService::BRANCH_EMAIL_FIELDS),
            'maxReminderDays' => NotificationMailService::MAX_REMINDER_DAYS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $reminder = ['approval_reminder_enabled', 'approval_reminder_time_1', 'approval_reminder_time_2'];
        $before = Arr::only($this->mail->settings(), $reminder);
        $this->mail->save($this->validated($request));

        // Switched on, or moved to other times, in the middle of the day: the first reminder is the
        // next time to come, not one that has already passed.
        if (Arr::only($this->mail->settings(), $reminder) !== $before) {
            $reminders = app(OrderApprovalReminderService::class);
            $reminders->claim($reminders->latestSlot());
        }

        return back()->with('success', 'Email notification settings saved.');
    }

    /** Log in with the account as typed on the page (saved or not), and send a test email if asked. */
    public function test(Request $request): JsonResponse
    {
        $data = $this->validated($request, forTest: true);
        $result = $this->mail->test($data, $data['send_test_to'] ?? null);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    private function validated(Request $request, bool $forTest = false): array
    {
        $smtp = Rule::requiredIf(fn () => $request->input('driver') === NotificationMailService::DRIVER_SMTP);

        $data = $request->validate([
            'from_name' => ['required', 'string', 'max:100'],
            'from_address' => ['required', 'email', 'max:255'],
            'driver' => ['required', Rule::in([NotificationMailService::DRIVER_SMTP, NotificationMailService::DRIVER_LOG])],
            'host' => [$smtp, 'nullable', 'string', 'max:255'],
            'port' => [$smtp, 'nullable', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(NotificationMailService::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'commit_variance_enabled' => [$forTest ? 'nullable' : 'required', 'boolean'],
            'wastage_approval_enabled' => ['nullable', 'boolean'],
            'approval_reminder_enabled' => ['nullable', 'boolean'],
            'approval_reminder_days_before' => ['sometimes', 'required', 'integer', 'between:0,'.NotificationMailService::MAX_REMINDER_DAYS],
            'approval_reminder_time_1' => ['sometimes', 'required', 'date_format:H:i'],
            'approval_reminder_time_2' => ['nullable', 'date_format:H:i', 'different:approval_reminder_time_1'],
            'send_test_to' => ['nullable', 'email', 'max:255'],
        ], [
            'from_address.required' => 'The Sender Email Address (the no-reply address) is required.',
            'from_address.email' => 'The Sender Email Address must be an email address, such as no-reply@yourcompany.com.',
            'host.required' => 'The SMTP Host is required.',
            'port.required' => 'The Port is required.',
            'approval_reminder_days_before.*' => 'Start reminding must be 0 to '.NotificationMailService::MAX_REMINDER_DAYS.' days before the delivery.',
            'approval_reminder_time_1.*' => 'The first reminder needs a time, such as 9:00 AM.',
            'approval_reminder_time_2.*' => 'The second reminder must be a different time from the first, or blank.',
        ]);

        $data['commit_variance_enabled'] = (bool) ($data['commit_variance_enabled'] ?? false);
        $data['wastage_approval_enabled'] = (bool) ($data['wastage_approval_enabled'] ?? false);
        $data['approval_reminder_enabled'] = (bool) ($data['approval_reminder_enabled'] ?? false);

        return $data;
    }
}
