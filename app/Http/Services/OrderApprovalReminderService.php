<?php

namespace App\Http\Services;

use App\Enum\OrderStatus;
use App\Models\Entity;
use App\Models\Setting;
use App\Models\StoreOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Support\EntityContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;

/**
 * Emails approvers the mass orders still waiting for them close to the delivery date: an order
 * nobody approves is never committed or delivered (auto-commit leaves it alone), so the store may
 * run out of stock.
 *
 * Switched on in Administration > Email Notifications, with how many days before the delivery it
 * starts and the one or two times a day it is sent. Each approver gets one email per time and
 * entity, listing only the orders they can approve right now.
 */
class OrderApprovalReminderService
{
    /** The last time of day already sent ("2026-12-21 09:00"), so each is sent once. */
    private const LAST_SLOT_KEY = 'notification_mail.approval_reminder_last_slot';

    public function __construct(
        private NotificationMailService $mail,
        private MassOrderApprovalLevelService $levels,
        private EntityContext $entities,
    ) {}

    /**
     * Send the reminders whose time has come. Safe to call every few minutes.
     *
     * @return int emails sent
     */
    public function run(): int
    {
        if (! $this->mail->approvalReminderEnabled()) {
            return 0;
        }

        $slot = $this->latestSlot();

        return $slot !== null && $this->claim($slot) ? $this->send() : 0;
    }

    /** The latest of today's reminder times that has passed, or null before the first. */
    public function latestSlot(): ?string
    {
        $now = now(OrderingCutoffService::TIMEZONE);
        $settings = $this->mail->settings();

        return collect([$settings['approval_reminder_time_1'], $settings['approval_reminder_time_2']])
            ->filter(fn ($time) => $time !== '' && $time <= $now->format('H:i'))
            ->map(fn ($time) => $now->format('Y-m-d').' '.$time)
            ->max();
    }

    /**
     * Take a time of day, so that it is sent once however many servers run this. Also called when
     * the reminder is switched on or its times change: the first email is then the next time to
     * come, not one that has already passed.
     */
    public function claim(?string $slot): bool
    {
        if ($slot === null) {
            return false;
        }

        Setting::firstOrCreate(['key' => self::LAST_SLOT_KEY], ['value' => '', 'type' => 'string']);

        // One statement, so two servers cannot both take it.
        return Setting::where('key', self::LAST_SLOT_KEY)
            ->whereRaw('CAST([value] AS NVARCHAR(20)) < ?', [$slot])
            ->update(['value' => $slot]) === 1;
    }

    private function send(): int
    {
        $sent = 0;

        foreach (Entity::where('is_active', true)->orderBy('id')->get() as $entity) {
            $sent += $this->entities->runAs((int) $entity->id, fn () => $this->sendForEntity($entity));
        }

        return $sent;
    }

    private function sendForEntity(Entity $entity): int
    {
        $orders = $this->waitingOrders();

        if ($orders->isEmpty()) {
            return 0;
        }

        /** @var array<int, array{user: User, orders: list<StoreOrder>}> $perApprover */
        $perApprover = [];
        $nobody = [];

        foreach ($orders->groupBy(fn (StoreOrder $order) => $this->levels->decisionLevel($order)) as $level => $atLevel) {
            $approvers = $this->approvers($entity, (int) $level, $atLevel->pluck('store_branch_id')->unique()->all());

            foreach ($atLevel as $order) {
                $mine = $approvers->filter(fn (User $user) => $user->store_branches->contains('id', $order->store_branch_id));

                if ($mine->isEmpty()) {
                    $nobody[] = $order->order_number;
                }

                foreach ($mine as $user) {
                    $perApprover[$user->id]['user'] = $user;
                    $perApprover[$user->id]['orders'][] = $order;
                }
            }
        }

        if ($nobody !== []) {
            Log::warning('Approval reminder: nobody with an email can approve these orders. Check Ordering Template Approval, Roles and the stores assigned to approvers.', [
                'entity' => $entity->name, 'orders' => $nobody,
            ]);
        }

        return collect($perApprover)
            ->filter(fn (array $row) => $this->mail->sendApprovalReminder($row['user'], collect($row['orders']), $entity))
            ->count();
    }

    /** Orders on Mass Orders Approval, delivered from today to the set number of days ahead. */
    private function waitingOrders(): Collection
    {
        $today = Carbon::today(OrderingCutoffService::TIMEZONE);

        return StoreOrder::query()
            ->with(['supplier', 'store_branch'])
            ->where('variant', 'mass regular')
            ->where('order_status', OrderStatus::PENDING->value)
            ->whereIn('supplier_id', Supplier::forMassOrderApproval()->select('id'))
            ->whereDate('order_date', '>=', $today->toDateString())
            ->whereDate('order_date', '<=', $today->copy()->addDays($this->mail->settings()['approval_reminder_days_before'])->toDateString())
            ->orderBy('order_date')
            ->orderBy('order_number')
            ->get();
    }

    /**
     * Active users whose own role approves at this level, in this entity, for one of these stores.
     * Admin holds every permission, so it does not count as an approver, as on Ordering Template
     * Approval.
     */
    private function approvers(Entity $entity, int $level, array $storeIds): Collection
    {
        $permission = MassOrderApprovalLevelService::approvePermission($level);

        $roleIds = Role::where('name', '!=', 'admin')
            ->whereHas('permissions', fn ($q) => $q->where('name', $permission))
            ->pluck('id');

        return User::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->whereHas('roles', fn ($r) => $r->whereIn('roles.id', $roleIds))
                ->orWhereHas('permissions', fn ($p) => $p->where('name', $permission)))
            ->whereHas('roles', fn ($r) => $r->whereIn('roles.id', $entity->roles()->pluck('roles.id')))
            ->whereHas('store_branches', fn ($s) => $s->whereIn('store_branches.id', $storeIds))
            ->with('store_branches')
            ->get()
            ->filter(fn (User $user) => NotificationMailService::splitAddresses((string) $user->email) !== [])
            ->values();
    }
}
