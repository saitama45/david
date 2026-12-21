<?php

namespace App\Http\Controllers;

use App\Enums\WastageStatus;
use App\Models\Wastage;
use App\Models\StoreBranch;
use App\Models\UserAssignedStoreBranch;
use App\Http\Services\WastageService;
use App\Http\Services\WastageApprovalSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Illuminate\Http\RedirectResponse;

class WastageApprovalLevel2Controller extends Controller
{
    protected $wastageService;

    public function __construct(
        WastageService $wastageService,
        private WastageApprovalSettingsService $approvalSettings
    ) {
        $this->wastageService = $wastageService;
    }

    /**
     * Display a listing of wastage records for level 2 approval
     */
    public function index(Request $request)
    {
        if (!$this->approvalSettings->shouldShowLevel2()) {
            abort(403, 'Wastage approval level 2 is not required.');
        }

        $user = Auth::user();
        $currentFilter = $request->get('currentFilter', 'approved_lvl1');
        $search = $request->get('search');

        // Get user's assigned stores
        $assignedStoreIds = UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        $filters = [
            'status' => $currentFilter,
            'store_branch_id' => $request->get('store_branch_id'),
            'date_range' => $request->get('date_range'),
            'search' => $search,
        ];

        // Get grouped wastage records for level 2 approval
        // Only show records that are approved at level 1
        $wastages = $this->wastageService->getGroupedWastageRecordsForUser($user, $filters);

        // Get counts for status tabs - Level 2 specific
        $baseQuery = Wastage::whereIn('store_branch_id', $assignedStoreIds);

        $allSubQuery = (clone $baseQuery)->select('wastage_no', 'store_branch_id')->distinct();
        $allCount = \Illuminate\Support\Facades\DB::table($allSubQuery, 'sub')->count();

        $approvedLvl1SubQuery = (clone $baseQuery)->where('wastage_status', WastageStatus::APPROVED_LVL1)
            ->select('wastage_no', 'store_branch_id')->distinct();
        $approvedLvl1Count = \Illuminate\Support\Facades\DB::table($approvedLvl1SubQuery, 'sub')->count();

        $cancelledSubQuery = (clone $baseQuery)->where('wastage_status', WastageStatus::CANCELLED)
            ->select('wastage_no', 'store_branch_id')->distinct();
        $cancelledCount = \Illuminate\Support\Facades\DB::table($cancelledSubQuery, 'sub')->count();

        $counts = [
            'all' => $allCount,
            'approved_lvl1' => $approvedLvl1Count,
            'cancelled' => $cancelledCount,
        ];

        return Inertia::render('WastageApprovalLevel2/Index', [
            'wastages' => $wastages,
            'counts' => $counts,
            'filters' => $request->only(['currentFilter', 'search']),
            'stores' => StoreBranch::whereIn('id', $assignedStoreIds)->get()
                ->map(fn($store) => [
                    'value' => $store->id,
                    'label' => $store->name . ' (' . $store->branch_code . ')',
                ]),
        ]);
    }

    /**
     * Display the specified wastage record for level 2 approval
     */
    public function show(Wastage $wastage)
    {
        if (!$this->approvalSettings->shouldShowLevel2()) {
            abort(403, 'Wastage approval level 2 is not required.');
        }

        $user = Auth::user();

        // Debug logging
        \Log::info('WastageApprovalLevel2 show method called', [
            'wastage_id' => $wastage->id,
            'wastage_no' => $wastage->wastage_no,
            'user_id' => $user->id,
            'user_email' => $user->email,
            'wastage_store_branch_id' => $wastage->store_branch_id,
        ]);

        // Check if user has access to this wastage record
        $assignedStoreIds = UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        \Log::info('User assigned stores', [
            'assigned_store_ids' => $assignedStoreIds,
            'assigned_store_count' => count($assignedStoreIds),
        ]);

        // Check if user has access to ANY record in this wastage group (wastage_no)
        $hasAccessToGroup = Wastage::where('wastage_no', $wastage->wastage_no)
            ->whereIn('store_branch_id', $assignedStoreIds)
            ->exists();

        \Log::info('Wastage group access check', [
            'wastage_no' => $wastage->wastage_no,
            'has_access_to_group' => $hasAccessToGroup,
            'query_sql' => Wastage::where('wastage_no', $wastage->wastage_no)
                ->whereIn('store_branch_id', $assignedStoreIds)
                ->toSql(),
        ]);

        if (!$hasAccessToGroup) {
            \Log::warning('Access denied for wastage record', [
                'wastage_id' => $wastage->id,
                'wastage_no' => $wastage->wastage_no,
                'wastage_store_id' => $wastage->store_branch_id,
                'user_assigned_stores' => $assignedStoreIds,
            ]);
            abort(403, 'You do not have permission to view this wastage record');
            }

        // Validate wastage record exists and has valid data
        if (!$wastage->wastage_no) {
            \Log::error('Invalid wastage record - missing wastage_no', [
                'wastage_id' => $wastage->id,
                'wastage_data' => $wastage->toArray(),
            ]);
            abort(404, 'Wastage record not found or invalid');
        }

        if (empty($assignedStoreIds)) {
            \Log::warning('User has no assigned stores', [
                'user_id' => $user->id,
                'user_email' => $user->email,
            ]);
            abort(403, 'You do not have any assigned stores. Please contact administrator.');
        }

        // Load the primary wastage record with relationships
        try {
            $wastage->load([
                'storeBranch',
                'encoder',
                'approver1',
                'approver2',
                'canceller'
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to load wastage relationships', [
                'wastage_id' => $wastage->id,
                'error' => $e->getMessage(),
            ]);
            abort(500, 'Failed to load wastage record details');
        }

        // Fetch all wastage records with the same wastage_no (grouped transaction)
        $relatedWastageRecords = Wastage::where('wastage_no', $wastage->wastage_no)
            ->with(['sapMasterfile', 'posMasterfile'])
            ->get();

        // The same permission that shows Total Cost on the list. Without it no cost is sent at all.
        $canViewCost = $user->can('view total cost in wastage approval level 2');

        // Structure the data to match what Vue component expects
        $wastageData = [
            'id' => $wastage->id,
            'wastage_no' => $wastage->wastage_no,
            'store_branch_id' => $wastage->store_branch_id,
            'wastage_reason' => $wastage->reason,
            'wastage_status' => $wastage->wastage_status,
            'created_by' => $wastage->created_by,
            'wastage_date' => $wastage->wastageDay(),
            'created_at' => $wastage->created_at,
            'updated_at' => $wastage->updated_at,
            'storeBranch' => $wastage->storeBranch,
            'encoder' => $wastage->encoder,
            'approver1' => $wastage->approver1,
            'approver2' => $wastage->approver2,
            'canceller' => $wastage->canceller,
            'approved_level1_date' => $wastage->approved_level1_date,
            'approved_level2_date' => $wastage->approved_level2_date,
            'cancelled_date' => $wastage->cancelled_date,
            'image_urls' => json_decode($wastage->image_url, true) ?? [],
            'items' => $relatedWastageRecords->map(function ($record) use ($canViewCost) {
                return [
                    'id' => $record->id,
                    'sap_masterfile_id' => $record->sap_masterfile_id,
                    'pos_masterfile_id' => $record->pos_masterfile_id,
                    'wastage_qty' => $record->wastage_qty,
                    'approverlvl1_qty' => $record->approverlvl1_qty,
                    'approverlvl2_qty' => $record->approverlvl2_qty,
                    'cost' => $canViewCost ? $record->cost : null,
                    'reason' => $record->reason,
                    'image_url' => $record->image_url,
                    // The line's item: its SAP row, or - a Sub-Prep line - the POS item under the same keys.
                    'sap_masterfile' => $record->lineItem(),
                ];
            })->toArray(),
        ];

        // Items this approval would take below zero SOH, for the confirmation dialog.
        $awaitingApproval = $relatedWastageRecords->filter(fn ($record) => $record->wastage_status === WastageStatus::APPROVED_LVL1);
        $negativeStockItems = $awaitingApproval->isNotEmpty()
            ? $this->wastageService->getApprovalStockCheck($awaitingApproval->values(), $wastage->store_branch_id, 'level2')['negative']
            : [];

        return Inertia::render('WastageApprovalLevel2/Show', [
            'wastage' => $wastageData,
            'negative_stock_items' => $negativeStockItems,
            'permissions' => [
                'can_approve' => $user->hasPermissionTo('approve wastage level 2'),
                'can_edit' => $user->hasPermissionTo('edit wastage approval level 2'),
                'can_delete' => $user->hasPermissionTo('delete wastage approval level 2'),
                'can_view_cost' => $canViewCost,
            ],
            'approval_error' => session('approval_error'),
            'approval_stock_errors' => session('approval_stock_errors', []),
        ]);
    }

    /**
     * Approve wastage record at level 2
     */
    public function approve(Request $request)
    {
        if (!$this->approvalSettings->shouldShowLevel2()) {
            abort(403, 'Wastage approval level 2 is not required.');
        }

        $user = Auth::user();
        $validated = $request->validate([
            'order_id' => 'required|integer',
            'remarks' => 'nullable|string|max:1000',
        ]);

        try {
            $wastage = Wastage::findOrFail($validated['order_id']);
            $storeBranchId = $wastage->store_branch_id;

            // Authorization Check
            $assignedStoreIds = UserAssignedStoreBranch::where('user_id', $user->id)
                ->pluck('store_branch_id')
                ->toArray();
            if (!in_array($storeBranchId, $assignedStoreIds)) {
                abort(403, 'You do not have permission to approve this wastage record');
            }

            // Get all related wastage items that are ready for level 2 approval
            $relatedWastages = Wastage::where('wastage_no', $wastage->wastage_no)
                ->where('wastage_status', WastageStatus::APPROVED_LVL1)
                ->with(['sapMasterfile', 'posMasterfile'])
                ->get();

            if ($relatedWastages->isEmpty()) {
                return back()->with('info', 'No items are awaiting Level 2 approval.');
            }

            \DB::beginTransaction();

            $stockProblem = $this->wastageService->approvalStockProblem(
                $relatedWastages,
                $storeBranchId,
                'level2',
                $request->boolean('confirm_negative_stock')
            );

            if ($stockProblem) {
                \DB::rollBack();
                return redirect()->back()->with($stockProblem);
            }

            $this->wastageService->finalizeWastageApproval(
                $relatedWastages,
                $storeBranchId,
                $user->id,
                'level2',
                false,
                'Wastage Approval Level 2'
            );

            \DB::commit();

            return redirect()
                ->route('wastage-approval-lvl2.show', $wastage->id)
                ->with('success', 'Wastage record approved at level 2 successfully. Inventory stock updated.');

        } catch (\Illuminate\Validation\ValidationException $e) {
            // Re-throw validation exceptions (like stock errors) as-is
            throw $e;
        } catch (\Exception $e) {
            \DB::rollBack();

            \Log::error('Failed to approve wastage record at level 2: ' . $e->getMessage(), [
                'wastage_id' => $validated['order_id'] ?? null,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Failed to approve wastage record: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Cancel wastage record from level 2
     */
    public function cancel(Request $request): RedirectResponse
    {
        if (!$this->approvalSettings->shouldShowLevel2()) {
            abort(403, 'Wastage approval level 2 is not required.');
        }

        $user = Auth::user();
        $validated = $request->validate([
            'order_id' => 'required|integer',
            'remarks' => 'nullable|string|max:1000',
        ]);

        try {
            $wastage = Wastage::findOrFail($validated['order_id']);

            // Check if user can cancel this wastage record
            $assignedStoreIds = UserAssignedStoreBranch::where('user_id', $user->id)
                ->pluck('store_branch_id')
                ->toArray();

            if (!in_array($wastage->store_branch_id, $assignedStoreIds)) {
                abort(403, 'You do not have permission to cancel this wastage record');
            }

            // Update all records with the same wastage_no
            Wastage::where('wastage_no', $wastage->wastage_no)
                ->update([
                    'wastage_status' => WastageStatus::CANCELLED,
                    'cancelled_by' => $user->id,
                    'cancelled_date' => now(),
                ]);

            return redirect()
                ->route('wastage-approval-lvl2.show', $wastage->id)
                ->with('success', 'Wastage record cancelled successfully.');

        } catch (\Exception $e) {
            \Log::error('Failed to cancel wastage record: ' . $e->getMessage(), [
                'wastage_id' => $validated['order_id'] ?? null,
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Failed to cancel wastage record: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Update quantity for wastage approval level 2
     */
    public function updateQuantity(Request $request, $itemId): RedirectResponse
    {
        if (!$this->approvalSettings->shouldShowLevel2()) {
            abort(403, 'Wastage approval level 2 is not required.');
        }

        $user = Auth::user();
        $validated = $request->validate([
            'approverlvl2_qty' => 'required|numeric|min:0',
        ]);

        try {
            $wastage = Wastage::findOrFail($itemId);

            // Check if user can edit this wastage record
            $assignedStoreIds = UserAssignedStoreBranch::where('user_id', $user->id)
                ->pluck('store_branch_id')
                ->toArray();

            if (!in_array($wastage->store_branch_id, $assignedStoreIds)) {
                abort(403, 'You do not have permission to edit this wastage record');
            }

            $wastage->update([
                'approverlvl2_qty' => $validated['approverlvl2_qty'],
            ]);

            return back()
                ->with('success', 'Quantity updated successfully.');

        } catch (\Exception $e) {
            \Log::error('Failed to update wastage quantity: ' . $e->getMessage(), [
                'wastage_id' => $itemId,
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return back()
                ->with('error', 'Failed to update quantity: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Delete a single wastage item.
     */
    public function destroyItem($itemId): RedirectResponse
    {
        if (!$this->approvalSettings->shouldShowLevel2()) {
            abort(403, 'Wastage approval level 2 is not required.');
        }

        $user = Auth::user();

        try {
            $wastage = Wastage::findOrFail($itemId);

            // Check if user can delete this wastage record based on store assignment
            $assignedStoreIds = UserAssignedStoreBranch::where('user_id', $user->id)
                ->pluck('store_branch_id')
                ->toArray();

            if (!in_array($wastage->store_branch_id, $assignedStoreIds)) {
                abort(403, 'You do not have permission to delete this item.');
            }

            // Check if the item is in a state that allows deletion (approved level 1)
            if ($wastage->wastage_status !== WastageStatus::APPROVED_LVL1) {
                return back()->with('error', 'Only items in APPROVED LEVEL 1 status can be deleted.');
            }

            $wastage->delete();

            return back()->with('success', 'Item deleted successfully.');

        } catch (\Exception $e) {
            \Log::error('Failed to delete wastage item: ' . $e->getMessage(), [
                'wastage_id' => $itemId,
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return back()->with('error', 'Failed to delete item: ' . $e->getMessage());
        }
    }
}
