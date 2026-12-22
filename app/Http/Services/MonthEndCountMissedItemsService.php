<?php

namespace App\Http\Services;

use App\Models\MonthEndCountItem;
use App\Models\MonthEndCountTemplate;
use App\Models\MonthEndSchedule;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Services\MonthEndStockAdjustment;
use App\Services\SubPrepCountStock;
use App\Support\ItemStockUnit;
use App\Support\StockQuantity;
use App\Support\SubPrepBreakdown;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Add Missed Items: the office adds to a store's posted month end count the items the store left
 * blank, and posts them as if they had been counted with the rest (business rule of 2026-12-22).
 *
 * - Add only. An item already in the count (in any unit) is never changed here.
 * - Only a posted count (every line `level2_approved`), and only the store's latest one: once a
 *   later count of the store is posted, the older one is history. There is no date cutoff.
 * - The lines are the active count template lines the count has no ItemCode of.
 * - Each added line is a normal count line (`level2_approved`), so the count, the Inventory
 *   Movement Report's Beg Bal / Actual MEC and the Qty / Cost Variance report see it, and it keeps
 *   who added it, when and why (`added_after_posting_*`).
 * - Its stock movement is dated the day the count was posted, against the book balance of that day,
 *   exactly what the count's own posting would have written: sales since then stay counted.
 * - Prep mixes (Sub-Preps) follow SubPrepCountStock's rule as a whole count would: a mix added late
 *   puts its contents onto the raw materials counted in the count, and a raw material added late gets
 *   its share of the mixes the count holds.
 */
class MonthEndCountMissedItemsService
{
    private const POSTED = 'level2_approved';

    /** Why missed items cannot be added to the store's count, or null when they can. */
    public function problem(MonthEndSchedule $schedule, StoreBranch $branch): ?string
    {
        $statuses = $this->countLines($schedule, $branch)->pluck('status')->unique();

        if ($statuses->isEmpty()) {
            return "{$branch->name} has not uploaded this count, so there is nothing to add items to.";
        }

        if ($statuses->contains(fn ($status) => $status !== self::POSTED)) {
            return "The count of {$branch->name} is not posted yet. Until it is, the store re-uploads it before submitting, or an approver returns it to the store.";
        }

        if ($later = $this->laterPostedCount($schedule, $branch)) {
            return "{$branch->name} already has a later count posted ("
                .Carbon::create($later->year, $later->month, 1)->format('F Y')
                .'), so missed items can no longer be added to this one.';
        }

        return null;
    }

    /**
     * Of the given stores, the ones whose count of this schedule can take missed items.
     *
     * @return array<int, int> store ids
     */
    public function openBranchIds(MonthEndSchedule $schedule, $branchIds): array
    {
        $posted = MonthEndCountItem::where('month_end_schedule_id', $schedule->id)
            ->whereIn('branch_id', $branchIds)
            ->where('status', '!=', 'rejected')
            ->selectRaw("branch_id, SUM(CASE WHEN status = '".self::POSTED."' THEN 0 ELSE 1 END) AS open_lines")
            ->groupBy('branch_id')
            ->get()
            ->filter(fn ($row) => (int) $row->open_lines === 0)
            ->map(fn ($row) => (int) $row->branch_id)
            ->values();

        if ($posted->isEmpty()) {
            return [];
        }

        $later = MonthEndCountItem::whereIn('branch_id', $posted)
            ->where('status', self::POSTED)
            ->whereHas('schedule', fn ($q) => $q->whereDate('calculated_date', '>', $schedule->calculated_date->toDateString()))
            ->distinct()
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id);

        return $posted->diff($later)->values()->all();
    }

    /**
     * The active count template lines whose item is not in the store's count: what the store left
     * blank (a blank line is not uploaded). Also what the store is warned about before submitting.
     *
     * @return Collection<int, MonthEndCountTemplate>
     */
    public function missingLines(MonthEndSchedule $schedule, StoreBranch $branch): Collection
    {
        $counted = [];
        foreach ($this->countLines($schedule, $branch) as $line) {
            foreach ([$line->item_code, $line->sapMasterfile?->ItemCode] as $code) {
                if (filled($code)) {
                    $counted[self::code($code)] = true;
                }
            }
        }

        return MonthEndCountTemplate::where('is_active', true)
            ->orderBy('item_name')
            ->orderBy('item_code')
            ->get()
            ->reject(fn ($template) => isset($counted[self::code($template->item_code)]))
            ->values();
    }

    /** The day the store's count was posted: the date its stock movements carry. */
    public function postedOn(MonthEndSchedule $schedule, StoreBranch $branch): string
    {
        $postedAt = MonthEndCountItem::where('month_end_schedule_id', $schedule->id)
            ->where('branch_id', $branch->id)
            ->where('status', self::POSTED)
            ->whereNull('added_after_posting_at')
            ->max('level2_approved_at');

        return $postedAt ? Carbon::parse($postedAt)->toDateString() : Carbon::now()->toDateString();
    }

    /**
     * Adds the lines to the store's posted count and posts them to stock.
     *
     * @param  array<int, array{template_id: int, bulk_qty: mixed, loose_qty: mixed}>  $lines
     * @return int the number of lines added
     *
     * @throws ValidationException when the count or a line cannot take it
     */
    public function add(MonthEndSchedule $schedule, StoreBranch $branch, array $lines, string $reason, User $user): int
    {
        return DB::transaction(function () use ($schedule, $branch, $lines, $reason, $user) {
            StoreBranch::whereKey($branch->id)->lockForUpdate()->firstOrFail();

            if ($problem = $this->problem($schedule, $branch)) {
                throw ValidationException::withMessages(['lines' => $problem]);
            }

            $missing = $this->missingLines($schedule, $branch)->keyBy('id');
            $postedOn = $this->postedOn($schedule, $branch);
            $now = Carbon::now();
            $added = new EloquentCollection;
            $sapRows = [];

            foreach (array_values($lines) as $i => $line) {
                $template = $missing->get((int) ($line['template_id'] ?? 0));
                if (! $template) {
                    throw ValidationException::withMessages(["lines.{$i}" => 'This item is already in the count or no longer on the count template, so it cannot be added.']);
                }

                $label = trim("{$template->item_code} {$template->item_name}");
                $bulk = $line['bulk_qty'] ?? null;
                $loose = $line['loose_qty'] ?? null;
                if (! is_numeric($bulk) && ! is_numeric($loose)) {
                    throw ValidationException::withMessages(["lines.{$i}" => "Enter the Bulk Qty or Loose Qty counted for {$label}."]);
                }

                $sap = SAPMasterfile::forUnit($template->item_code, $template->uom)->where('is_active', true)->first();
                if (! $sap) {
                    throw ValidationException::withMessages(["lines.{$i}" => "{$label} in {$template->uom} is not on the SAP Masterlist, so it cannot be posted."]);
                }
                if (isset($sapRows[$sap->id])) {
                    throw ValidationException::withMessages(["lines.{$i}" => "{$label} in {$template->uom} is listed twice."]);
                }
                $sapRows[$sap->id] = true;

                $bulk = (float) ($bulk ?? 0);
                $loose = (float) ($loose ?? 0);
                $config = (float) $template->config;

                $added->push(MonthEndCountItem::create([
                    'month_end_schedule_id' => $schedule->id,
                    'branch_id' => $branch->id,
                    'sap_masterfile_id' => $sap->id,
                    'item_code' => $template->item_code,
                    'item_name' => $template->item_name ?: 'N/A',
                    'area' => $template->area,
                    'category2' => $template->category_2,
                    'category' => $template->category,
                    'packaging_config' => $template->packaging_config,
                    'config' => $config,
                    'uom' => $template->uom,
                    'current_soh' => 0,
                    'bulk_qty' => $bulk,
                    'loose_qty' => $loose,
                    'loose_uom' => $template->loose_uom,
                    'total_qty' => $config > 0 ? $bulk + ($loose / $config) : $bulk + $loose,
                    'status' => self::POSTED,
                    'level2_approved_by' => $user->id,
                    'level2_approved_at' => $now,
                    'created_by' => $user->id,
                    'added_after_posting_at' => $now,
                    'added_after_posting_by' => $user->id,
                    'added_after_posting_reason' => $reason,
                ]));
            }

            $this->postToStock($schedule, $branch, $added, $postedOn, $now, $user);

            return $added->count();
        });
    }

    /**
     * Posts the added lines the way MonthEndCountPostingService posts a count, on the count's own
     * posting day: each raw material's stock row is set to what was counted, then the Sub-Prep parts.
     */
    private function postToStock(MonthEndSchedule $schedule, StoreBranch $branch, Collection $added, string $date, Carbon $now, User $user): void
    {
        $entityId = (int) $branch->entity_id;
        $added->load('sapMasterfile');
        $earlier = $this->countLines($schedule, $branch)->whereNotIn('id', $added->pluck('id')->all())->values();

        $subPreps = SubPrepBreakdown::forEntities([$entityId]);
        $isMix = fn ($line) => $subPreps->isSubPrep($entityId, (string) $line->sapMasterfile?->ItemCode);
        [$addedMixes, $addedRaw] = $added->partition($isMix);
        [$earlierMixes, $earlierRaw] = $earlier->partition($isMix);

        $stock = app(MonthEndStockAdjustment::class);
        $month = Carbon::create($schedule->year, $schedule->month, 1)->format('F Y');
        $who = trim("{$user->first_name} {$user->last_name}") ?: "user {$user->id}";

        foreach ($addedRaw->groupBy(fn ($line) => (string) $line->sapMasterfile->ItemCode) as $itemCode => $lines) {
            $stockUnit = ItemStockUnit::forItem($itemCode, $entityId);
            $countsByRow = [];
            foreach ($lines as $line) {
                $target = $stockUnit->stockRowFor($line->uom);
                $factor = $stockUnit->factor($line->uom);
                if (! is_numeric($line->total_qty) || $line->total_qty < 0 || ! $target || ! $factor) {
                    throw ValidationException::withMessages(['lines' => "Count units or quantities require reconciliation for {$itemCode}."]);
                }
                $countsByRow[$target->id] ??= ['target' => $target, 'qty' => 0.0];
                $countsByRow[$target->id]['qty'] += (float) $line->total_qty * $factor;
            }

            foreach ($countsByRow as $count) {
                $qty = StockQuantity::normalize($count['qty']);
                $stock->post((int) $count['target']->id, (int) $branch->id, $qty, $date,
                    "Month End Count Approved for the month of {$month}; counted {$qty}; effective {$date}; missed item added {$now->format('Y-m-d H:i')} by {$who}||MEC_REF::{$schedule->id},{$branch->id}");
            }
        }

        // A raw material added now takes its share of every mix in the count, old or new.
        $subPrepStock = app(SubPrepCountStock::class);
        if ($addedRaw->isNotEmpty()) {
            $forAddedRaw = $subPrepStock->plan($branch, $addedRaw->concat($earlierMixes)->concat($addedMixes));
            $forAddedRaw['mixes'] = []; // the mix rows are set below (new mixes) or already were (earlier ones)
            $subPrepStock->post($forAddedRaw, $schedule, $branch, $date);
        }

        // A mix added now puts its contents onto the raw materials the count already held, and its row to 0.
        if ($addedMixes->isNotEmpty()) {
            $subPrepStock->post($subPrepStock->plan($branch, $earlierRaw->concat($addedMixes)), $schedule, $branch, $date);
        }
    }

    /** The store's lines in the count, rejected ones aside, with their SAP row. */
    private function countLines(MonthEndSchedule $schedule, StoreBranch $branch): Collection
    {
        return MonthEndCountItem::with('sapMasterfile')
            ->where('month_end_schedule_id', $schedule->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', 'rejected')
            ->get();
    }

    private function laterPostedCount(MonthEndSchedule $schedule, StoreBranch $branch): ?MonthEndSchedule
    {
        $line = MonthEndCountItem::with('schedule')
            ->where('branch_id', $branch->id)
            ->where('status', self::POSTED)
            ->whereHas('schedule', fn ($q) => $q->whereDate('calculated_date', '>', $schedule->calculated_date->toDateString()))
            ->first();

        return $line?->schedule;
    }

    private static function code($code): string
    {
        return strtoupper(trim((string) $code));
    }
}
