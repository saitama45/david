<?php

namespace App\Http\Services;

use App\Models\MonthEndSchedule;
use App\Models\StoreOrder;
use App\Services\MonthEndStockVariance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * What still has to be finished before a store's Month End Count template can carry a
 * trustworthy Current SOH.
 *
 * Current SOH is the Inventory Movement Report's Theoretical SOH over the period of the
 * count (countPeriod()). That figure only counts approved receipts, level 2 approved wastage and the previous
 * month's count, so any order, transfer, wastage or count still open in the period would
 * leave it wrong. The template is withheld until the store's period is settled.
 */
class MonthEndCountReadinessService
{
    /**
     * Regular orders that are not RECEIVED yet: approval or receiving still open.
     *
     * Committing is not a step the store waits on - an approved order is received straight
     * from Inbound Receiving (OrderReceivingService::COMMITTED_STATUSES) - so an approved
     * or partially committed order is simply one that has not been received yet. The exception
     * is an order its template's CS Commit Required holds back: blockers() counts those apart,
     * as waiting for CS commit, since the store cannot find or receive them.
     */
    private const ORDER_STAGES = [
        'pending' => ['awaiting approval', 'mass-orders-approval.index'],
        'approved' => ['not yet received', 'orders-receiving.index'],
        'partial_committed' => ['not yet received', 'orders-receiving.index'],
        'committed' => ['not yet received', 'orders-receiving.index'],
        'incomplete' => ['not yet fully received', 'orders-receiving.index'],
    ];

    /**
     * The dates a count is settled over: the period it is read over everywhere else
     * (MonthEndStockVariance::periodFor() - the 1st of the month counted through its MEC
     * Scheduled Date, kept inside that month), ending today while that date is still ahead.
     *
     * It must not run on to today once the date has passed. September's count is taken in
     * October, and an October order still waiting for its delivery then held the September
     * count back, although it belongs to October's.
     *
     * @return array{0: string, 1: string} [Y-m-d from, Y-m-d through]
     */
    private function countPeriod(?MonthEndSchedule $schedule, Carbon $today): array
    {
        $thisMonth = $today->copy()->startOfMonth()->toDateString();

        if (! $schedule) {
            return [$thisMonth, $today->toDateString()];
        }

        [$from, $through] = MonthEndStockVariance::periodFor((int) $schedule->year, (int) $schedule->month, $schedule->calculated_date);

        return [min($from, $thisMonth), min($through, $today->toDateString())];
    }

    /**
     * The period each branch's template covers: that of the count the branch takes next
     * (countPeriod()).
     *
     * That count is the last scheduled one while the branch has not submitted it, else
     * the next one on the schedule. A count is taken after its month has ended (September's
     * on October 1), so the calendar month of today would start a new month with nothing
     * in it and leave every Current SOH at zero.
     *
     * @return array<int, array{0: string, 1: string}> branch id => [Y-m-d from, Y-m-d through]
     */
    public function periods($branchIds, Carbon $today): array
    {
        $branchIds = collect($branchIds)->map(fn ($id) => (int) $id)->unique()->values();

        [$last, $owing] = $this->owedPastCount($branchIds, $today);
        $next = MonthEndSchedule::where('calculated_date', '>=', $today->toDateString())->orderBy('calculated_date')->first();

        $periods = [];
        foreach ($branchIds as $branchId) {
            $periods[$branchId] = $this->countPeriod(in_array($branchId, $owing, true) ? $last : $next, $today);
        }

        return $periods;
    }

    /**
     * The count whose MEC Scheduled Date has passed most recently, and the branches that
     * still owe it. A rejected count was sent back to the store; it is not a count.
     *
     * @return array{0: ?MonthEndSchedule, 1: list<int>} [the count, branch ids owing it]
     */
    public function owedPastCount($branchIds, Carbon $today): array
    {
        $branchIds = collect($branchIds)->map(fn ($id) => (int) $id)->unique()->values();
        $last = MonthEndSchedule::where('calculated_date', '<', $today->toDateString())->orderByDesc('calculated_date')->first();

        if (! $last || $branchIds->isEmpty()) {
            return [$last, []];
        }

        $submitted = DB::table('month_end_count_items')
            ->where('month_end_schedule_id', $last->id)
            ->whereIn('branch_id', $branchIds->all())
            ->where('status', '!=', 'rejected')
            ->distinct()
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id);

        return [$last, $branchIds->diff($submitted)->values()->all()];
    }

    /**
     * Unfinished work per branch, each within its own period.
     *
     * @param  array<int, array{0: string, 1: string}>  $periods  as periods() returns them
     * @return array<int, list<array{key: string, label: string, count: int, url: ?string}>> branch id => blockers
     */
    public function blockersForPeriods(array $periods): array
    {
        $blockers = [];
        $branchesByPeriod = collect($periods)->keys()->groupBy(fn ($branchId) => implode('|', $periods[$branchId]));

        foreach ($branchesByPeriod as $period => $branchIds) {
            [$from, $through] = explode('|', $period);
            $blockers += $this->blockers($branchIds, $from, $through);
        }

        return $blockers;
    }

    /**
     * The period a schedule's count must be settled over before it can be uploaded
     * (countPeriod()). For the count a branch takes next this is the same period its
     * template's Current SOH covers.
     *
     * @return array{0: string, 1: string} [Y-m-d from, Y-m-d through]
     */
    public function uploadPeriod(MonthEndSchedule $schedule, Carbon $today): array
    {
        return $this->countPeriod($schedule, $today);
    }

    /**
     * Unfinished work that keeps a branch from uploading this schedule's count. The count
     * is taken against the template's Current SOH, and the template is withheld while
     * anything in the period is open - so a count uploaded then was not taken on it.
     *
     * @return array<int, list<array{key: string, label: string, count: int, url: ?string}>> branch id => blockers
     */
    public function blockersForUpload(MonthEndSchedule $schedule, $branchIds, Carbon $today): array
    {
        return $this->blockers($branchIds, ...$this->uploadPeriod($schedule, $today));
    }

    /**
     * Unfinished work per branch in the period.
     *
     * @return array<int, list<array{key: string, label: string, count: int, url: ?string}>> branch id => blockers
     */
    public function blockers($branchIds, string $from, string $through): array
    {
        $branchIds = collect($branchIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        $blockers = [];

        if ($branchIds === []) {
            return $blockers;
        }

        $add = function (int $branchId, string $key, int $count, string $label, ?string $route, array $parameters = []) use (&$blockers) {
            if ($count > 0) {
                $blockers[$branchId][] = [
                    'key' => $key,
                    'label' => $label,
                    'count' => $count,
                    'url' => $route && Route::has($route) ? route($route, $parameters) : null,
                ];
            }
        };
        $plural = fn (int $count, string $one, string $many) => $count.' '.($count === 1 ? $one : $many);

        // Orders and interco transfers are dated by order_date, as the report's Received is.
        $orders = DB::table('store_orders')
            ->whereNull('interco_number')
            ->whereIn('store_branch_id', $branchIds)
            ->whereBetween('order_date', [$from, $through])
            ->whereIn('order_status', array_keys(self::ORDER_STAGES))
            ->select('store_branch_id', 'order_status', DB::raw('COUNT(*) as total'))
            ->groupBy('store_branch_id', 'order_status')
            ->get();

        // All `approved`, but not "not yet received": Inbound Orders does not offer them until CS
        // commits them, so there is nothing for the store to open. It still holds the count.
        $waitingForCsCommit = DB::table('store_orders')
            ->whereNull('interco_number')
            ->whereIn('store_branch_id', $branchIds)
            ->whereBetween('order_date', [$from, $through])
            ->whereExists(StoreOrder::csCommitWait())
            ->select('store_branch_id', DB::raw('COUNT(*) as total'))
            ->groupBy('store_branch_id')
            ->pluck('total', 'store_branch_id');

        $byStage = [];
        foreach ($orders as $row) {
            [$stage, $route] = self::ORDER_STAGES[$row->order_status];
            $total = (int) $row->total - ($row->order_status === 'approved' ? (int) ($waitingForCsCommit[$row->store_branch_id] ?? 0) : 0);
            $byStage[(int) $row->store_branch_id][$stage] = [($byStage[(int) $row->store_branch_id][$stage][0] ?? 0) + $total, $route];
        }
        foreach ($byStage as $branchId => $stages) {
            foreach ($stages as $stage => [$count, $route]) {
                $add($branchId, 'orders_'.str_replace(' ', '_', $stage), $count, $plural($count, 'order', 'orders').' '.$stage, $route);
            }
        }
        foreach ($waitingForCsCommit as $branchId => $count) {
            $add((int) $branchId, 'orders_waiting_for_cs_commit', (int) $count, $plural((int) $count, 'order', 'orders').' waiting for CS commit', null);
        }

        // A RECEIVED order with items recorded but not posted: the store confirmed the delivery
        // and has not clicked Final Receive All yet, the only action that posts to stock. The
        // report's Received counts posted lines only ('approved' is the posted state: nobody
        // approves a receipt in Inbound Orders).
        //
        // Each is named and linked to its own page; Inbound Orders lists them all under its
        // For Final Receive All tab.
        //
        // Only an item the store can still post, and that is missing from stock, holds it back.
        // Not a delivery locked by Final Receive All, not a zero (Unserved) line, which moves
        // no stock, and not a row beside a receipt of the same item that is already posted,
        // recorded or not: that is a leftover, and posting it would add the item twice.
        $unconfirmedReceipts = DB::table('store_orders as so')
            ->join('store_order_items as soi', 'soi.store_order_id', '=', 'so.id')
            ->join('ordered_item_receive_dates as oird', 'oird.store_order_item_id', '=', 'soi.id')
            ->whereNull('so.interco_number')
            ->whereIn('so.store_branch_id', $branchIds)
            ->whereBetween('so.order_date', [$from, $through])
            ->where('so.order_status', 'received')
            ->whereNull('so.receiving_finalized_at')
            ->where('oird.status', 'received')
            ->whereRaw('COALESCE(oird.quantity_received, 0) <> 0')
            ->whereNotExists(fn ($posted) => $posted->select(DB::raw(1))
                ->from('ordered_item_receive_dates as posted')
                ->whereColumn('posted.store_order_item_id', 'soi.id')
                ->where('posted.status', 'approved'))
            ->select('so.store_branch_id', 'so.order_number', DB::raw('COUNT(DISTINCT soi.id) as items'))
            ->groupBy('so.store_branch_id', 'so.id', 'so.order_number')
            ->orderBy('so.id')
            ->get();
        foreach ($unconfirmedReceipts as $row) {
            $add((int) $row->store_branch_id, 'receipt_confirmation_'.$row->order_number, (int) $row->items,
                $row->order_number.' has '.$plural((int) $row->items, 'item', 'items').' waiting for Final Receive All',
                'orders-receiving.show', [$row->order_number]);
        }

        // Interco: the receiving store waits until its transfer is received. The sending
        // store is not held to committing what it sends - by request, no commit of any kind
        // stands between a store and its count.
        $intercoIncoming = DB::table('store_orders')
            ->whereNotNull('interco_number')
            ->whereIn('store_branch_id', $branchIds)
            ->whereBetween('order_date', [$from, $through])
            ->whereIn('interco_status', ['open', 'approved', 'committed', 'in_transit'])
            ->select('store_branch_id', DB::raw('COUNT(*) as total'))
            ->groupBy('store_branch_id')
            ->get();
        foreach ($intercoIncoming as $row) {
            $add((int) $row->store_branch_id, 'interco_receive', (int) $row->total,
                $plural((int) $row->total, 'interco transfer', 'interco transfers').' not yet received', 'interco-receiving.index');
        }

        // A quantity received short or over waits for the sending store to confirm it (or
        // re-send it), and holds the sending store's count too: neither store's stock has
        // moved for that line. This is not the dropped "not committed" check.
        $intercoToConfirm = DB::table('store_orders as so')
            ->whereNotNull('so.interco_number')
            ->whereIn('so.sending_store_branch_id', $branchIds)
            ->whereBetween('so.order_date', [$from, $through])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('store_order_items as soi')
                ->join('ordered_item_receive_dates as oird', 'oird.store_order_item_id', '=', 'soi.id')
                ->whereColumn('soi.store_order_id', 'so.id')
                ->where('oird.status', IntercoReceivingService::FOR_CONFIRMATION))
            ->select('so.sending_store_branch_id', DB::raw('COUNT(*) as total'))
            ->groupBy('so.sending_store_branch_id')
            ->get();
        foreach ($intercoToConfirm as $row) {
            $add((int) $row->sending_store_branch_id, 'interco_confirm', (int) $row->total,
                $plural((int) $row->total, 'interco transfer', 'interco transfers').' waiting for your confirmation of the received quantity',
                'interco.index', ['status' => IntercoReceivingService::FOR_CONFIRMATION]);
        }

        // Wastage counts under its Wastage Date, as the report's Wastage does.
        $wastageLevels = [
            'pending' => ['wastage_level1', 'awaiting level 1 approval', 'wastage-approval-lvl1.index'],
            'approved_lvl1' => ['wastage_level2', 'awaiting level 2 approval', 'wastage-approval-lvl2.index'],
        ];
        $wastages = DB::table('wastages')
            ->whereIn('store_branch_id', $branchIds)
            ->whereBetween(InventoryMovementService::wastageDate('wastages'), [$from, $through])
            ->whereIn('wastage_status', array_keys($wastageLevels))
            ->select('store_branch_id', 'wastage_status', DB::raw('COUNT(DISTINCT wastage_no) as total'))
            ->groupBy('store_branch_id', 'wastage_status')
            ->get();
        foreach ($wastages as $row) {
            [$key, $stage, $route] = $wastageLevels[$row->wastage_status];
            $add((int) $row->store_branch_id, $key, (int) $row->total,
                $plural((int) $row->total, 'wastage report', 'wastage reports').' '.$stage, $route);
        }

        // The previous month's count is the Beginning Balance; it must be fully approved.
        $previousMonth = Carbon::parse($from)->subMonthNoOverflow();
        $previous = MonthEndSchedule::where('year', $previousMonth->year)->where('month', $previousMonth->month)->first();
        if ($previous) {
            $counts = DB::table('month_end_count_items')
                ->where('month_end_schedule_id', $previous->id)
                ->whereIn('branch_id', $branchIds)
                ->where('status', '!=', 'level2_approved')
                ->select('branch_id', DB::raw('MIN(status) as status'))
                ->groupBy('branch_id')
                ->get();
            foreach ($counts as $row) {
                $add((int) $row->branch_id, 'previous_count', 1,
                    $previousMonth->format('F Y').' month end count is not fully approved yet ('.str_replace('_', ' ', $row->status).')',
                    'month-end-count-approvals.index');
            }
        }

        // Unapproved SOH adjustments do not block the count either (removed by request).

        return $blockers;
    }
}
