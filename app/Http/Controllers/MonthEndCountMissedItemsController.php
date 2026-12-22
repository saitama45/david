<?php

namespace App\Http\Controllers;

use App\Http\Services\MonthEndCountMissedItemsService;
use App\Models\MonthEndCountItem;
use App\Models\MonthEndSchedule;
use App\Models\StoreBranch;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Month End Schedules > Store Progress > Add Missed Items: the office (Accounting) adds to a store's
 * posted count the items the store left blank. Rules in MonthEndCountMissedItemsService.
 */
class MonthEndCountMissedItemsController extends Controller
{
    public function __construct(private MonthEndCountMissedItemsService $missedItems) {}

    public function show(MonthEndSchedule $schedule, StoreBranch $branch)
    {
        $problem = $this->missedItems->problem($schedule, $branch);

        $lines = MonthEndCountItem::with(['level2Approver:id,first_name,last_name', 'addedBy:id,first_name,last_name'])
            ->where('month_end_schedule_id', $schedule->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', 'rejected')
            ->get();
        $counted = $lines->whereNull('added_after_posting_at');
        $postedBy = $counted->sortByDesc('level2_approved_at')->first()?->level2Approver;
        $name = fn ($user) => $user ? trim("{$user->first_name} {$user->last_name}") : null;

        return Inertia::render('MonthEndSchedule/MissedItems', [
            'schedule' => [
                'id' => $schedule->id,
                'label' => Carbon::create($schedule->year, $schedule->month, 1)->format('F Y'),
                'calculated_date' => $schedule->calculated_date->format('M j, Y'),
            ],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'problem' => $problem,
            'postedOn' => $lines->isNotEmpty() && $counted->every(fn ($line) => $line->status === 'level2_approved')
                ? Carbon::parse($this->missedItems->postedOn($schedule, $branch))->format('M j, Y')
                : null,
            'postedBy' => $name($postedBy),
            'countedLines' => $counted->count(),
            'missingLines' => $problem ? [] : $this->missedItems->missingLines($schedule, $branch)
                ->map(fn ($template) => $template->only(['id', 'item_code', 'item_name', 'category', 'area', 'category_2', 'packaging_config', 'config', 'uom', 'loose_uom']))
                ->values(),
            'added' => $lines->whereNotNull('added_after_posting_at')
                ->sortByDesc('added_after_posting_at')
                ->map(fn ($line) => [
                    'id' => $line->id,
                    'item_code' => $line->item_code,
                    'item_name' => $line->item_name,
                    'uom' => $line->uom,
                    'loose_uom' => $line->loose_uom,
                    'bulk_qty' => $line->bulk_qty,
                    'loose_qty' => $line->loose_qty,
                    'total_qty' => $line->total_qty,
                    'added_by' => $name($line->addedBy),
                    'added_at' => $line->added_after_posting_at?->format('M j, Y g:i A'),
                    'reason' => $line->added_after_posting_reason,
                ])
                ->values(),
        ]);
    }

    public function store(Request $request, MonthEndSchedule $schedule, StoreBranch $branch)
    {
        $validated = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.template_id' => 'required|integer',
            'lines.*.bulk_qty' => 'nullable|numeric|min:0',
            'lines.*.loose_qty' => 'nullable|numeric|min:0',
            'reason' => 'required|string|max:1000',
        ], [
            'lines.required' => 'Enter the quantity counted for at least one item.',
            'reason.required' => 'Give the reason the items were left out of the count.',
        ]);

        $added = $this->missedItems->add($schedule, $branch, $validated['lines'], trim($validated['reason']), Auth::user());

        return redirect()
            ->route('month-end-count.missed-items.show', ['schedule' => $schedule->id, 'branch' => $branch->id])
            ->with('success', $added === 1
                ? '1 missed item was added to the count and posted to stock.'
                : "{$added} missed items were added to the count and posted to stock.");
    }
}
