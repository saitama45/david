<?php

namespace App\Http\Services;

use App\Models\MonthEndCountItem;
use App\Models\MonthEndSchedule;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Support\StockQuantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Posts a store's month end count to stock: the final step of a count, whoever takes it.
 *
 * An entity's Month End Count configuration says how many approvals come first
 * (`MonthEndCountSettingsService::approvalLevels()`): two (Level 2 posts, the rule until
 * 2026-12-21), one (Level 1 posts) or none (the store's submit posts). All three end here, so a
 * count is posted the same way whichever of them did it, and always ends `level2_approved` with
 * `level2_approved_at` set: the status and date every report and the closed dates read.
 */
class MonthEndCountPostingService
{
    /** The status a count is posted from, by who posts it. */
    public const FROM_SUBMIT = 'uploaded';

    public const FROM_LEVEL1 = 'pending_level1_approval';

    public const FROM_LEVEL2 = 'level1_approved';

    private const NOTHING_TO_POST = [
        self::FROM_SUBMIT => 'No uploaded items found to post.',
        self::FROM_LEVEL1 => 'No items awaiting Level 1 approval.',
        self::FROM_LEVEL2 => 'No items awaiting Level 2 approval.',
    ];

    /**
     * Sets the store's stock to what was counted and marks the count's rows final.
     *
     * Runs in its own transaction; a caller with more to write (the submit recalculates the
     * totals first) wraps both in one.
     *
     * @param  string  $fromStatus  one of the FROM_ constants: the rows waiting for this step
     *
     * @throws \RuntimeException when the count cannot be posted as it stands
     */
    public function post(MonthEndSchedule $schedule, StoreBranch $branch, string $fromStatus, int $userId): void
    {
        if (! isset(self::NOTHING_TO_POST[$fromStatus])) {
            throw new \InvalidArgumentException("A count cannot be posted from status {$fromStatus}.");
        }

        DB::transaction(function () use ($schedule, $branch, $fromStatus, $userId) {
            StoreBranch::whereKey($branch->id)->lockForUpdate()->firstOrFail();
            if (!$schedule->calculated_date) throw new \RuntimeException('Count schedule has no effective date.');
            // Preserve the existing rule: stock is reset when final approval occurs.
            $effectiveDate = Carbon::now()->toDateString();
            $countItems = MonthEndCountItem::where('month_end_schedule_id', $schedule->id)
                ->where('branch_id', $branch->id)
                ->where('status', $fromStatus)
                ->with('sapMasterfile') // Eager load the original masterfile to get the ItemCode
                ->lockForUpdate()->get();

            if ($countItems->isEmpty()) throw new \RuntimeException(self::NOTHING_TO_POST[$fromStatus]);
            if ($countItems->contains(fn ($item) => $item->sapMasterfile === null)) throw new \RuntimeException('A counted item has no SAP masterfile.');

            // Group items by the ItemCode of their related SAP Masterfile to aggregate quantities
            $groupedItems = $countItems->filter(function ($item) {
                return $item->sapMasterfile !== null;
            })->groupBy('sapMasterfile.ItemCode');

            // A counted Sub-Prep (prep mix) holds no stock: its contents go to the raw materials
            // counted with it, after their own counts, and its row is brought to 0 (SubPrepCountStock).
            $subPrepStock = app(\App\Services\SubPrepCountStock::class);
            $subPrepPlan = $subPrepStock->plan($branch, $countItems);

            foreach ($groupedItems as $itemCode => $items) {
                if (in_array(strtoupper(trim((string) $itemCode)), $subPrepPlan['mix_codes'], true)) {
                    continue;
                }

                // Stock lives on the item's SAP base-unit row; each counted unit converts into it.
                $stockUnit = \App\Support\ItemStockUnit::forItem($itemCode, (int) $branch->entity_id);
                $countsByRow = [];
                foreach ($items as $item) {
                    $target = $stockUnit->stockRowFor($item->uom);
                    $factor = $stockUnit->factor($item->uom);
                    if (!is_numeric($item->total_qty) || $item->total_qty < 0 || !$target || !$factor) {
                        throw new \RuntimeException("Count units or quantities require reconciliation for {$itemCode}.");
                    }
                    $countsByRow[$target->id] ??= ['target' => $target, 'qty' => 0.0];
                    $countsByRow[$target->id]['qty'] += (float) $item->total_qty * $factor;
                }

                $sameProductIds = SAPMasterfile::where('ItemCode', $itemCode)->pluck('id');
                if (MonthEndCountItem::where('branch_id', $branch->id)->whereIn('sap_masterfile_id', $sameProductIds)
                    ->where('status', 'level2_approved')->whereHas('schedule', fn ($q) => $q->whereDate('calculated_date', '>', $schedule->calculated_date->toDateString()))->exists()) {
                    throw new \RuntimeException("A later count is already approved for {$itemCode}; reconcile the count sequence before approving an older period.");
                }

                $remarkText = 'Month End Count Approved for the month of '.Carbon::createFromDate($schedule->year, $schedule->month, 1)->format('F Y');
                foreach ($countsByRow as $count) {
                    $totalAggregatedQty = StockQuantity::normalize($count['qty']);
                    app(\App\Services\MonthEndStockAdjustment::class)->post(
                        (int) $count['target']->id, (int) $branch->id, $totalAggregatedQty, $effectiveDate,
                        "{$remarkText}; counted {$totalAggregatedQty}; effective {$effectiveDate}||MEC_REF::{$schedule->id},{$branch->id}"
                    );
                }
            }
            $subPrepStock->post($subPrepPlan, $schedule, $branch, $effectiveDate);

            // After processing all groups, mark the original rows final. `level2_approved_by` is
            // whoever posted the count; a Level 1 approval that was the final one is stamped as
            // both, and a count posted by the store's submit carries no Level 1 approver.
            $now = Carbon::now();
            $stamps = [
                'status' => 'level2_approved',
                'level2_approved_by' => $userId,
                'level2_approved_at' => $now,
            ];
            if ($fromStatus === self::FROM_LEVEL1) {
                $stamps += ['level1_approved_by' => $userId, 'level1_approved_at' => $now];
            }
            foreach ($countItems as $item) {
                $item->update($stamps);
            }

            $pendingItems = MonthEndCountItem::where('month_end_schedule_id', $schedule->id)
                ->whereIn('status', ['uploaded', 'pending_level1_approval', 'level1_approved'])
                ->exists();

            if (!$pendingItems) {
                $schedule->status = 'level2_approved';
                $schedule->save();
            }
        });
    }
}
