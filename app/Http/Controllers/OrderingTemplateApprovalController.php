<?php

namespace App\Http\Controllers;

use App\Enum\OrderStatus;
use App\Http\Services\AutoCommitService;
use App\Http\Services\CommitPerformanceService;
use App\Http\Services\MassOrderApprovalLevelService;
use App\Models\StoreOrder;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;

class OrderingTemplateApprovalController extends Controller
{
    public function __construct(
        private MassOrderApprovalLevelService $approvalLevels,
        private CommitPerformanceService $performance,
    ) {
    }

    public function index()
    {
        $suppliers = Supplier::where('is_active', 1)
            ->get(['id', 'supplier_code', 'name', 'is_forapproval_massorders', 'mass_order_approval_levels', 'cs_commit_required_from', 'auto_commit_from', 'auto_commit_days_before', 'auto_commit_time', 'auto_commit_min_hours'])
            ->map(fn (Supplier $supplier) => [
                ...$supplier->only(['id', 'supplier_code', 'name', 'is_forapproval_massorders']),
                'mass_order_approval_levels' => MassOrderApprovalLevelService::clamp($supplier->mass_order_approval_levels),
                'has_cs_commit' => Supplier::hasCsCommit($supplier->supplier_code),
                'cs_commit_required' => $supplier->cs_commit_required_from !== null,
                'cs_commit_required_since' => $supplier->cs_commit_required_from?->format('M j, Y g:i A'),
                'auto_commit' => $supplier->auto_commit_from !== null,
                'auto_commit_since' => $supplier->auto_commit_from?->copy()->timezone('Asia/Manila')->format('M j, Y g:i A'),
                'auto_commit_days_before' => $supplier->auto_commit_days_before ?? AutoCommitService::DEFAULT_DAYS_BEFORE,
                'auto_commit_time' => $supplier->auto_commit_time ?: AutoCommitService::DEFAULT_TIME,
                'auto_commit_min_hours' => $supplier->auto_commit_min_hours ?? AutoCommitService::DEFAULT_MIN_HOURS,
            ]);

        return Inertia::render('OrderingTemplateApproval/Index', [
            'suppliers' => $suppliers,
            'maxLevels' => MassOrderApprovalLevelService::MAX_LEVELS,
            // Each level's permissions and the roles holding them.
            'levelRoles' => $this->approvalLevels->levelRoles(),
            'maxCommitDaysBefore' => AutoCommitService::MAX_DAYS_BEFORE,
            'maxCommitHours' => AutoCommitService::MAX_MIN_HOURS,
            'commitTarget' => $this->performance->target(),
        ]);
    }

    public function update(Request $request, Supplier $supplier)
    {
        $validated = $request->validate([
            'is_forapproval_massorders' => 'required|boolean',
            'mass_order_approval_levels' => 'sometimes|required|integer|between:1,'.MassOrderApprovalLevelService::MAX_LEVELS,
            'cs_commit_required' => 'sometimes|required|boolean',
            'auto_commit' => 'sometimes|required|boolean',
            'auto_commit_days_before' => 'sometimes|required|integer|between:0,'.AutoCommitService::MAX_DAYS_BEFORE,
            'auto_commit_time' => 'sometimes|required|date_format:H:i',
            'auto_commit_min_hours' => 'sometimes|required|integer|between:0,'.AutoCommitService::MAX_MIN_HOURS,
        ], [
            'auto_commit_days_before.*' => 'The commit cutoff must be 0 to '.AutoCommitService::MAX_DAYS_BEFORE.' days before the delivery.',
            'auto_commit_time.*' => 'The commit cutoff needs a time, such as 11:59 PM.',
            'auto_commit_min_hours.*' => 'The hours CS must have must be 0 to '.AutoCommitService::MAX_MIN_HOURS.'.',
        ]);

        $changes = Arr::except($validated, ['cs_commit_required', 'auto_commit']);

        if ($request->has('auto_commit')) {
            $on = $request->boolean('auto_commit');

            if ($on && ! Supplier::hasCsCommit($supplier->supplier_code)) {
                return redirect()->back()->withErrors(['error' => "{$supplier->supplier_code} orders have no CS commit, so there is nothing to auto-commit."]);
            }

            // As with CS Commit Required, only a real change moves the moment: turned on, it
            // applies to orders placed from now on.
            if ($on !== ($supplier->auto_commit_from !== null)) {
                $changes['auto_commit_from'] = $on ? now() : null;
            }
        }

        if ($request->has('cs_commit_required')) {
            $required = $request->boolean('cs_commit_required');

            if ($required && ! Supplier::hasCsCommit($supplier->supplier_code)) {
                return redirect()->back()->withErrors(['error' => "{$supplier->supplier_code} orders have no CS commit, so they cannot wait for one."]);
            }

            // Only a real change moves the moment: the page sends this with every save, and
            // orders placed since it was turned on must keep waiting when the levels change.
            if ($required !== ($supplier->cs_commit_required_from !== null)) {
                $changes['cs_commit_required_from'] = $required ? now() : null;
            }
        }

        $switchingOff = $supplier->is_forapproval_massorders && ! $request->boolean('is_forapproval_massorders');

        // Switched off, the template leaves Mass Orders Approval, and its orders still waiting
        // there would be left pending with nowhere to approve them.
        $waiting = $switchingOff
            ? StoreOrder::where('supplier_id', $supplier->id)->where('variant', 'mass regular')->where('order_status', OrderStatus::PENDING->value)->count()
            : 0;

        if ($waiting > 0) {
            return redirect()->back()->withErrors(['error' => "{$supplier->supplier_code} has {$waiting} mass order(s) waiting in Mass Orders Approval. Approve or reject them first, then switch its approval off."]);
        }

        // A new number of levels applies to orders nobody has approved yet; an order
        // already approved at a level keeps the levels it started with.
        $supplier->update($changes);

        return redirect()->back()->with('success', 'Supplier updated successfully.');
    }

    /** The Commit Rate the entity aims for, shown on the Commit Performance report. Blank for none. */
    public function updateTarget(Request $request)
    {
        $validated = $request->validate(
            ['target' => 'nullable|numeric|between:0,100'],
            ['target.*' => 'The Commit Rate target must be 0 to 100, or blank for no target.'],
        );

        $this->performance->setTarget(isset($validated['target']) ? (float) $validated['target'] : null);

        return redirect()->back()->with('success', 'Commit Rate target saved.');
    }
}
