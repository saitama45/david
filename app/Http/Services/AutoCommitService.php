<?php

namespace App\Http\Services;

use App\Enum\OrderStatus;
use App\Jobs\SendCommitVarianceEmails;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Models\Supplier;
use App\Support\EntityContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Auto-commit: a mass order CS has not finished committing by its commit cutoff is committed by
 * the system, at the quantity already on each line, so the store can still receive it.
 *
 * The cutoff is set per ordering template in Ordering Template Approval: a number of days before
 * the delivery and a time (1 day before, 11:59 PM). An order that reached CS less than the
 * template's minimum hours before the cutoff is given those hours first ("short notice"), and the
 * Commit Performance report does not hold it against CS.
 *
 * Only an approved order is ever committed: a pending one still waits for Mass Orders Approval.
 * A line committed this way keeps `auto_committed_at` for good, has no committer, and CS can no
 * longer change it (CSMassCommitsController).
 *
 * orders:auto-commit runs it for every entity. CS Mass Commits and Inbound Orders also run it for
 * what they are about to show, so the cutoff holds even while that background check is not running.
 */
class AutoCommitService
{
    public const DEFAULT_DAYS_BEFORE = 1;

    public const DEFAULT_TIME = '23:59';

    public const DEFAULT_MIN_HOURS = 4;

    public const MAX_DAYS_BEFORE = 14;

    public const MAX_MIN_HOURS = 72;

    public const LOCKED_MESSAGE = 'This item was auto-committed after the commit cutoff, so CS can no longer change it.';

    /** Statuses in which CS still has something to commit. */
    private const OPEN_STATUSES = [OrderStatus::APPROVED->value, OrderStatus::PARTIAL_COMMITTED->value];

    public function __construct(private OrderReceivingService $receiving) {}

    // --- The cutoff -----------------------------------------------------------------

    /** The last moment CS may commit a template's delivery: its days before, to the end of its minute. */
    public static function deadlineFor(?Supplier $supplier, $deliveryDate): Carbon
    {
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $supplier?->auto_commit_time)
            ? $supplier->auto_commit_time
            : self::DEFAULT_TIME;
        $daysBefore = (int) ($supplier?->auto_commit_days_before ?? self::DEFAULT_DAYS_BEFORE);

        return Carbon::parse(Carbon::parse($deliveryDate)->toDateString()." {$time}:59", OrderingCutoffService::TIMEZONE)
            ->subDays($daysBefore)
            ->timezone(config('app.timezone'));
    }

    /** When the order reached CS: its last approval, or when it was placed if it needed none. */
    public static function readyAt(StoreOrder $order): Carbon
    {
        return Carbon::parse($order->getRawOriginal('approval_action_date') ?? $order->getRawOriginal('created_at'));
    }

    /** The order's own cutoff: the one fixed at its first commit, else its template's today. */
    public static function orderDeadline(StoreOrder $order): Carbon
    {
        return $order->commit_deadline_at?->copy() ?? self::deadlineFor($order->supplier, $order->order_date);
    }

    /** Whether the order reached CS with less than the template's minimum hours left to commit it. */
    public static function isShortNotice(StoreOrder $order): bool
    {
        return $order->commit_short_notice
            ?? self::readyAt($order)->addHours(self::minHours($order->supplier))->gt(self::orderDeadline($order));
    }

    /** When the system commits the order: its cutoff, or the minimum hours after it reached CS if later. */
    public static function commitsAt(StoreOrder $order): Carbon
    {
        return self::orderDeadline($order)->max(self::readyAt($order)->addHours(self::minHours($order->supplier)));
    }

    /** What My Actions shows as CS's deadline for the order. */
    public static function csDeadline(StoreOrder $order): Carbon
    {
        return self::covers($order) ? self::commitsAt($order) : self::orderDeadline($order);
    }

    private static function minHours(?Supplier $supplier): int
    {
        return (int) ($supplier?->auto_commit_min_hours ?? self::DEFAULT_MIN_HOURS);
    }

    /** Whether auto-commit applies to the order: its template has it on, since before it was placed. */
    public static function covers(StoreOrder $order): bool
    {
        $from = $order->supplier?->auto_commit_from;

        return $from !== null
            && $order->variant === 'mass regular'
            && Supplier::hasCsCommit($order->supplier->supplier_code)
            && Carbon::parse($order->getRawOriginal('created_at'))->gte($from);
    }

    /**
     * Fix the cutoff the order is measured against, at its first commit: a template's cutoff
     * changed later must not turn an order committed on time into a late one. Not saved here.
     */
    public static function fixDeadline(StoreOrder $order): void
    {
        if ($order->commit_deadline_at === null) {
            $shortNotice = self::isShortNotice($order);
            $order->commit_deadline_at = self::orderDeadline($order);
            $order->commit_short_notice = $shortNotice;
        }
    }

    // --- Committing -----------------------------------------------------------------

    /**
     * Commit every order of the active entity whose cutoff has passed.
     *
     * @param  array{order_dates?: list<string>, order_ids?: list<int>}  $only  limit it to these orders
     * @return array{orders: int, lines: int, variances: array<int, list<int>>}  variances: order id => lines
     *         committed at a quantity other than ordered, not emailed to the store yet
     */
    public function runDue(array $only = []): array
    {
        $result = ['orders' => 0, 'lines' => 0, 'variances' => []];

        $this->openOrders($only)->with('supplier')->chunkById(200, function ($orders) use (&$result) {
            foreach ($orders as $order) {
                if (! self::covers($order) || now()->lte(self::commitsAt($order))) {
                    continue;
                }

                try {
                    $committed = $this->commit($order->id);
                } catch (\Throwable $e) {
                    // One order that cannot be committed must not stop the ones after it.
                    Log::error('Auto-commit failed for an order.', ['order_number' => $order->order_number, 'error' => $e->getMessage()]);

                    continue;
                }

                if ($committed === null) {
                    continue;
                }

                $result['orders']++;
                $result['lines'] += $committed['lines'];
                if ($committed['variances'] !== []) {
                    $result['variances'][$order->id] = $committed['variances'];
                }
            }
        });

        return $result;
    }

    /**
     * runDue() from a page: the orders it is about to show, with the store emails sent after the
     * response. Never stops the page from opening.
     */
    public function runDueForPage(array $only = []): void
    {
        try {
            $result = $this->runDue($only);

            if ($result['variances'] !== []) {
                SendCommitVarianceEmails::dispatchAfterResponse($result['variances']);
            }
        } catch (\Throwable $e) {
            Log::error('Auto-commit could not run for a page.', ['error' => $e->getMessage()]);
        }
    }

    /** runDueForPage() for a whole list, at most once a minute per entity. */
    public function runDueForList(): void
    {
        $entityId = app(EntityContext::class)->id();

        if ($entityId !== null && Cache::add("auto-commit:list:{$entityId}", true, 60)) {
            $this->runDueForPage();
        }
    }

    private function openOrders(array $only): Builder
    {
        return StoreOrder::query()
            ->without(['sendingStore', 'store_branch', 'encoder'])
            ->where('variant', 'mass regular')
            ->whereIn('order_status', self::OPEN_STATUSES)
            ->whereDate('order_date', '<=', now(OrderingCutoffService::TIMEZONE)->addDays(self::MAX_DAYS_BEFORE)->toDateString())
            ->whereExists(fn ($suppliers) => $suppliers->selectRaw('1')->from('suppliers')
                ->whereColumn('suppliers.id', 'store_orders.supplier_id')
                ->whereNotNull('suppliers.auto_commit_from')
                ->whereColumn('store_orders.created_at', '>=', 'suppliers.auto_commit_from'))
            ->when(isset($only['order_dates']), fn ($q) => $q->whereIn(DB::raw('CONVERT(date, order_date)'), $only['order_dates']))
            ->when(isset($only['order_ids']), fn ($q) => $q->whereIn('id', $only['order_ids']));
    }

    /**
     * Commit what is left of one order, at the quantity on each line.
     *
     * @return array{lines: int, variances: list<int>}|null  null when CS or a store moved it on first
     */
    private function commit(int $orderId): ?array
    {
        return DB::transaction(function () use ($orderId) {
            $order = StoreOrder::query()->with('supplier')->lockForUpdate()->find($orderId);

            if (! $order || ! in_array($order->order_status, self::OPEN_STATUSES, true)) {
                return null;
            }

            $now = now();
            $lines = $order->store_order_items()->whereNull('committed_by')->whereNull('auto_committed_at')->get();

            // Query updates: a page may run this for the user opening it, and the audit trail
            // must not say that user committed the order.
            StoreOrderItem::whereIn('id', $lines->pluck('id'))->update([
                'auto_committed_at' => $now,
                'committed_date' => $now,
            ]);

            self::fixDeadline($order);
            StoreOrder::whereKey($order->id)->update([
                'order_status' => OrderStatus::COMMITTED->value,
                'commited_action_date' => $now,
                'commit_deadline_at' => $order->commit_deadline_at,
                'commit_short_notice' => $order->commit_short_notice,
            ]);

            // The rows the store receives on, as CS's Confirm All opens them.
            $this->receiving->ensureReceivingPlaceholders($order->refresh());

            Log::info('Order auto-committed after its commit cutoff.', [
                'order_number' => $order->order_number,
                'cutoff' => $order->commit_deadline_at?->toDateTimeString(),
                'lines' => $lines->count(),
            ]);

            return [
                'lines' => $lines->count(),
                'variances' => $lines->filter(fn (StoreOrderItem $line) => NotificationMailService::needsVarianceNotice($line))
                    ->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ];
        });
    }
}
