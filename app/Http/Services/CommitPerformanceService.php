<?php

namespace App\Http\Services;

use App\Enum\OrderStatus;
use App\Models\Setting;
use App\Models\StoreOrder;
use App\Models\Supplier;
use App\Models\SupplierItems;
use App\Support\EntityContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Commit Performance report: how many of the stores' mass orders CS committed before the commit
 * cutoff, and how many the system had to commit instead (AutoCommitService).
 *
 *   Commit Rate = orders CS committed in full on time / orders whose commit was due
 *
 * Read from marks that never move: `cs_committed_at` (the first commit of a line; committed_date
 * is stamped again by every Confirm All), `auto_committed_at`, and the cutoff fixed on the order at
 * its first commit. Orders CS had no fair chance to commit are listed apart and never lower the
 * rate: those that reached it too close to the cutoff, and those still waiting for approval.
 *
 * Only orders placed since the marks exist are counted (trackedFrom()).
 */
class CommitPerformanceService
{
    /** What became of an order's commit, in the order the page shows it. */
    public const RESULTS = [
        'on_time' => 'On Time',
        'partly_auto' => 'Partly Auto-Committed',
        'fully_auto' => 'Fully Auto-Committed',
        'missed' => 'Not Committed on Time',
        'waiting' => 'Waiting for CS',
        'late_to_cs' => 'Reached CS Too Late',
        'waiting_approval' => 'Waiting for Approval',
    ];

    /** The results whose commit was due, so the only ones the Commit Rate is worked out from. */
    public const COUNTED = ['on_time', 'partly_auto', 'fully_auto', 'missed'];

    /** Who commits a line, by the same rule as the edit permissions (StoreOrderItem::userCanEditCommit()). */
    public const TEAMS = ['Finished Goods', 'Control', 'Others'];

    private const TEAM_SQL = "CASE WHEN UPPER(LTRIM(RTRIM(COALESCE(si.classification, '')))) = 'CONTROL' THEN 'Control'
        WHEN UPPER(LTRIM(RTRIM(COALESCE(si.category, '')))) IN ('FINISHED GOODS', 'FG', 'FINISHED GOOD') THEN 'Finished Goods'
        ELSE 'Others' END";

    private const TARGET_KEY = 'commit_performance.target';

    /** Since when the marks this report reads are kept. */
    public static function trackedFrom(): ?Carbon
    {
        $from = Setting::get('commit_performance.tracked_from');

        return $from ? Carbon::parse($from) : null;
    }

    // --- The target -----------------------------------------------------------------

    /** The Commit Rate the business aims for in the active entity, or null while none is set. */
    public function target(): ?float
    {
        $value = Setting::get($this->targetKey());

        return is_numeric($value) ? (float) $value : null;
    }

    public function setTarget(?float $target): void
    {
        Setting::set($this->targetKey(), $target === null ? '' : (string) $target);
    }

    private function targetKey(): string
    {
        return self::TARGET_KEY.'.entity_'.app(EntityContext::class)->id();
    }

    // --- The report -----------------------------------------------------------------

    /**
     * @param  array{date_from: string, date_to: string, store_ids: list<int>, supplier_ids?: list<int>}  $filters
     * @return array{summary: array, weeks: list<array>, templates: list<array>, stores: list<array>, teams: list<array>, orders: Collection}
     */
    public function report(array $filters): array
    {
        $orders = $this->orders($filters);

        return [
            'summary' => $this->tally($orders),
            'weeks' => $this->breakdown($orders->sortBy('order_date'), 'week'),
            'templates' => $this->breakdown($orders->sortBy('template'), 'template'),
            'stores' => $this->breakdown($orders->sortBy('store'), 'store'),
            'teams' => $this->teams($orders),
            'orders' => $orders,
        ];
    }

    /** Every order of the range with its result, newest delivery first. */
    private function orders(array $filters): Collection
    {
        $since = self::trackedFrom();

        if ($since === null || empty($filters['store_ids'])) {
            return collect();
        }

        $suppliers = Supplier::query()
            ->when(! empty($filters['supplier_ids']), fn ($q) => $q->whereIn('id', $filters['supplier_ids']))
            ->get()
            ->filter(fn (Supplier $supplier) => Supplier::hasCsCommit($supplier->supplier_code))
            ->keyBy('id');

        $query = StoreOrder::query()
            ->without(['sendingStore', 'encoder'])
            ->with('store_branch')
            ->where('variant', 'mass regular')
            ->where('order_status', '!=', OrderStatus::REJECTED->value)
            ->where('created_at', '>=', $since)
            ->whereDate('order_date', '>=', $filters['date_from'])
            ->whereDate('order_date', '<=', $filters['date_to'])
            ->whereIn('store_branch_id', $filters['store_ids'])
            ->whereIn('supplier_id', $suppliers->keys());

        $lines = $this->lines(clone $query);

        return $query->orderByDesc('order_date')->orderBy('order_number')->get()
            // An order whose every line came from an unlisted receipt has nothing to commit.
            ->filter(fn (StoreOrder $order) => $lines->has($order->id))
            ->map(fn (StoreOrder $order) => $this->row(
                $order->setRelation('supplier', $suppliers->get($order->supplier_id)),
                $lines->get($order->id),
            ))
            ->values();
    }

    /** Per order and team: its lines, and how many CS and the system committed. */
    private function lines($orders): Collection
    {
        return DB::table('store_order_items as soi')
            ->join('store_orders as so', 'so.id', '=', 'soi.store_order_id')
            ->join('suppliers as sup', 'sup.id', '=', 'so.supplier_id')
            // Matched on the unit the order was placed in, as the CS Mass Commits grid is.
            ->leftJoinSub(SupplierItems::singleRowPerJoinKey(), 'si', fn ($join) => $join
                ->on('si.ItemCode', '=', 'soi.item_code')
                ->on('si.SupplierCode', '=', 'sup.supplier_code')
                ->on('si.uom', '=', DB::raw('COALESCE(soi.original_uom, soi.uom)')))
            ->whereIn('so.id', $orders->reorder()->select('store_orders.id'))
            // Unlisted items received outside the order were never CS's to commit.
            ->where('soi.quantity_ordered', '>', 0)
            ->groupBy('so.id', DB::raw(self::TEAM_SQL))
            ->selectRaw('so.id as order_id, '.self::TEAM_SQL.' as team, COUNT(*) as line_count,
                SUM(CASE WHEN soi.cs_committed_at IS NOT NULL THEN 1 ELSE 0 END) as cs_count,
                SUM(CASE WHEN soi.auto_committed_at IS NOT NULL THEN 1 ELSE 0 END) as auto_count,
                MAX(soi.cs_committed_at) as last_cs_commit')
            ->get()
            ->groupBy('order_id');
    }

    private function row(StoreOrder $order, Collection $lines): array
    {
        $cutoff = AutoCommitService::orderDeadline($order);
        $teams = $lines->map(fn ($line) => [
            'team' => $line->team,
            'lines' => (int) $line->line_count,
            'cs' => (int) $line->cs_count,
            'auto' => (int) $line->auto_count,
            'last_cs' => $line->last_cs_commit,
            'result' => $this->result($order, $cutoff, (int) $line->line_count, (int) $line->cs_count, (int) $line->auto_count, $line->last_cs_commit),
        ])->sortBy(fn (array $team) => array_search($team['team'], self::TEAMS, true))->values();

        $lastCommit = $teams->max('last_cs');
        $result = $this->result($order, $cutoff, $teams->sum('lines'), $teams->sum('cs'), $teams->sum('auto'), $lastCommit);
        $delivery = Carbon::parse(Carbon::parse($order->order_date)->toDateString());
        $monday = $delivery->copy()->startOfWeek(Carbon::MONDAY);
        $show = fn (?Carbon $moment) => $moment?->copy()->timezone(OrderingCutoffService::TIMEZONE)->format('M j, Y g:i A');

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'order_date' => $delivery->toDateString(),
            'delivery_date' => $delivery->format('M j, Y'),
            'week' => $monday->format('M j').' - '.$monday->copy()->addDays(6)->format('M j, Y'),
            'store' => (string) $order->store_branch?->name,
            'template' => (string) $order->supplier->supplier_code,
            'template_name' => (string) $order->supplier->name,
            // Pending, it has not reached CS yet.
            'reached_cs' => $order->order_status === OrderStatus::PENDING->value ? null : $show(AutoCommitService::readyAt($order)),
            'cutoff' => $show($cutoff),
            'last_cs_commit' => $lastCommit ? $show(Carbon::parse($lastCommit)) : null,
            'lines' => $teams->sum('lines'),
            'cs' => $teams->sum('cs'),
            'auto' => $teams->sum('auto'),
            'result' => $result,
            'result_label' => self::RESULTS[$result],
            // Still pending although its cutoff has passed: the store may run out of stock.
            'overdue_approval' => $result === 'waiting_approval' && now()->gt($cutoff),
            // The teams whose items kept the order from being on time.
            'missed_by' => in_array($result, ['partly_auto', 'fully_auto', 'missed'], true)
                ? $teams->reject(fn (array $team) => $team['result'] === 'on_time')->pluck('team')->values()->all()
                : [],
            'teams' => $teams->map(fn (array $team) => ['team' => $team['team'], 'result' => $team['result']])->all(),
        ];
    }

    private function result(StoreOrder $order, Carbon $cutoff, int $lines, int $cs, int $auto, ?string $lastCommit): string
    {
        return match (true) {
            $order->order_status === OrderStatus::PENDING->value => 'waiting_approval',
            AutoCommitService::isShortNotice($order) => 'late_to_cs',
            $auto > 0 => $auto >= $lines ? 'fully_auto' : 'partly_auto',
            $cs >= $lines && Carbon::parse($lastCommit)->lte($cutoff) => 'on_time',
            now()->lte($cutoff) => 'waiting',
            default => 'missed',
        };
    }

    // --- Counting -------------------------------------------------------------------

    /** Orders per result, how many were due, and the Commit Rate (null while none was due). */
    private function tally(Collection $orders): array
    {
        $counts = $orders->countBy('result');
        $due = $counts->only(self::COUNTED)->sum();

        return collect(array_keys(self::RESULTS))->mapWithKeys(fn (string $result) => [$result => (int) $counts->get($result, 0)])->all() + [
            'total' => $orders->count(),
            'due' => $due,
            'rate' => $due > 0 ? round($counts->get('on_time', 0) / $due * 100, 4) : null,
            'overdue_approval' => $orders->where('overdue_approval', true)->count(),
        ];
    }

    private function breakdown(Collection $orders, string $by): array
    {
        return $orders->groupBy($by)
            ->map(fn (Collection $same, $name) => ['name' => (string) $name] + $this->tally($same))
            ->values()
            ->all();
    }

    /** An order counts once for each team with items in it, by that team's own items. */
    private function teams(Collection $orders): array
    {
        $rows = $orders->flatMap(fn (array $order) => array_map(
            fn (array $team) => $team + ['overdue_approval' => $order['overdue_approval']],
            $order['teams'],
        ))->groupBy('team');

        return collect(self::TEAMS)
            ->filter(fn (string $team) => $rows->has($team))
            ->map(fn (string $team) => ['name' => $team] + $this->tally($rows->get($team)))
            ->values()
            ->all();
    }
}
