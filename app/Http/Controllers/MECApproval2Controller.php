<?php

namespace App\Http\Controllers;

use App\Http\Services\MonthEndCountPostingService;
use App\Http\Services\MonthEndCountRejectionService;
use App\Models\MonthEndSchedule;
use App\Models\MonthEndCountItem;
use App\Models\MonthEndCountRejection;
use App\Models\StoreBranch;
use App\Models\ProductInventoryStock;
use App\Models\ProductInventoryStockManager;
use App\Support\StockQuantity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class MECApproval2Controller extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $user->load('store_branches');
        $userBranchIds = $user->store_branches->pluck('id');
        $tab = $request->input('tab', 'for_approval');

        // --- Main Query ---
        $statusesToQuery = ($tab === 'for_approval')
            ? ['level1_approved']
            : ['level2_approved'];

        $query = DB::table('month_end_count_items as meci')
            ->join('month_end_schedules as mes', 'meci.month_end_schedule_id', '=', 'mes.id')
            ->join('store_branches as sb', 'meci.branch_id', '=', 'sb.id')
            ->join('users as u', 'mes.created_by', '=', 'u.id')
            ->whereIn('meci.branch_id', $userBranchIds)
            ->whereIn('meci.status', $statusesToQuery)
            ->select(
                'mes.id as schedule_id',
                'mes.year',
                'mes.month',
                'mes.calculated_date',
                'sb.id as branch_id',
                'sb.name as branch_name',
                DB::raw("u.first_name + ' ' + u.last_name as creator_name"),
                'meci.status'
            )
            ->distinct();

        // Filtering
        $query->when($request->input('year'), fn ($q, $year) => $q->where('mes.year', 'like', "%{$year}%"));
        $query->when($request->input('month'), fn ($q, $month) => $q->where('mes.month', 'like', "%{$month}%"));
        $query->when($request->input('calculated_date'), fn ($q, $date) => $q->whereDate('mes.calculated_date', $date));
        $query->when($request->input('status'), fn ($q, $status) => $q->where('meci.status', 'like', "%{$status}%"));
        $query->when($request->input('creator_name'), fn ($q, $name) => $q->where(DB::raw("u.first_name + ' ' + u.last_name"), 'like', "%{$name}%"));
        $query->when($request->input('branch_name'), fn ($q, $name) => $q->where('sb.name', 'like', "%{$name}%"));

        // Sorting
        $sort = $request->input('sort', 'id');
        $direction = $request->input('direction', 'desc');
        $sort_map = [
            'id' => 'mes.id',
            'year' => 'mes.year',
            'month' => 'mes.month',
            'calculated_date' => 'mes.calculated_date',
            'status' => 'meci.status',
            'creator_name' => 'creator_name',
            'branch_name' => 'sb.name',
        ];
        if (array_key_exists($sort, $sort_map)) {
            $query->orderBy($sort_map[$sort], $direction);
        }

        $approvals = $query->paginate(15)->withQueryString();

        // --- Count Calculation ---
        $forApprovalSubQuery = DB::table('month_end_count_items')
            ->whereIn('branch_id', $userBranchIds)
            ->where('status', 'level1_approved')
            ->select('month_end_schedule_id', 'branch_id')
            ->distinct();
        $forApprovalCount = DB::table($forApprovalSubQuery, 'sub')->count();

        $approvedSubQuery = DB::table('month_end_count_items')
            ->whereIn('branch_id', $userBranchIds)
            ->where('status', 'level2_approved')
            ->select('month_end_schedule_id', 'branch_id')
            ->distinct();
        $approvedCount = DB::table($approvedSubQuery, 'sub')->count();

        $counts = [
            'for_approval' => $forApprovalCount,
            'approved' => $approvedCount,
        ];

        return Inertia::render('MECApproval2/Index', [
            'approvals' => $approvals,
            'filters' => $request->only(['year', 'month', 'calculated_date', 'status', 'creator_name', 'branch_name', 'sort', 'direction', 'tab']),
            'tab' => $tab,
            'counts' => $counts,
        ]);
    }

    public function show($scheduleId, $branchId)
    {
        $schedule = MonthEndSchedule::findOrFail($scheduleId);
        $branch = StoreBranch::findOrFail($branchId);
        $user = Auth::user();

        if (!$user->can('approve month end count level 2')) {
             abort(403, 'You do not have access to this page.');
        }

        $countItems = MonthEndCountItem::with(['sapMasterfile', 'uploader:id,first_name,last_name', 'level1Approver:id,first_name,last_name'])
            ->where('month_end_schedule_id', $schedule->id)
            ->where('branch_id', $branch->id)
            ->orderBy('item_name')
            ->get();

        $rejection = MonthEndCountRejection::with('rejecter:id,first_name,last_name')
            ->where('month_end_schedule_id', $schedule->id)
            ->where('branch_id', $branch->id)
            ->latest('id')
            ->first();

        return Inertia::render('MECApproval2/Show', [
            'schedule' => [
                'id' => $schedule->id,
                'year' => $schedule->year,
                'month' => $schedule->month,
                // A date string, not the model's UTC timestamp, which the page showed as the day before.
                'calculated_date' => $schedule->calculated_date ? $schedule->calculated_date->toDateString() : null,
                'status' => $schedule->status,
            ],
            'branch' => $branch->only(['id', 'name']),
            'countItems' => $countItems,
            'rejection' => $rejection?->toNotice(),
            'canApproveLevel2' => $user->can('approve month end count level 2'),
        ]);
    }

    private function clearMonthEndNotificationCaches(int $branchId, array $permissions): void
    {
        $userIds = \App\Models\UserAssignedStoreBranch::where('store_branch_id', $branchId)
            ->pluck('user_id');

        if ($userIds->isEmpty()) {
            return;
        }

        $affectedUserIds = \App\Models\User::whereIn('id', $userIds)
            ->get()
            ->filter(function ($user) use ($permissions) {
                foreach ($permissions as $permission) {
                    if ($user->can($permission)) return true;
                }
                return false;
            })
            ->pluck('id');

        foreach ($affectedUserIds as $userId) {
            Cache::forget('user_notifications_v7_' . $userId);
        }
    }

    /**
     * Send a count awaiting Level 2 back to the store, exactly as a Level 1 reject does:
     * the upload reopens for that branch until the approver's deadline, and the re-upload
     * replaces the rejected rows and goes through Level 1 and Level 2 again.
     */
    public function rejectLevel2(Request $request, $scheduleId, $branchId)
    {
        $schedule = MonthEndSchedule::findOrFail($scheduleId);
        $branch = StoreBranch::findOrFail($branchId);

        if (!Auth::user()->can('approve month end count level 2')) {
            abort(403, 'You do not have permission to reject at Level 2.');
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'reupload_until' => 'required|date',
        ]);

        try {
            $until = app(MonthEndCountRejectionService::class)
                ->returnToStore($schedule, $branch, 2, $validated['reason'], $validated['reupload_until'], Auth::id());
        } catch (\DomainException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        } catch (Exception $e) {
            \Log::error('Error during Level 2 rejection: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return back()->withErrors(['error' => 'Error during Level 2 rejection: ' . $e->getMessage()]);
        }

        Cache::forget('user_notifications_v7_' . Auth::id());
        $this->clearMonthEndNotificationCaches($branch->id, ['approve month end count level 2', 'view month end count approvals level 2', 'approve month end count level 1', 'view month end count approvals', 'upload month end count transaction']);

        return redirect()->route('month-end-count-approvals-level2.index')->with('success', sprintf(
            'Count returned to %s. They can re-upload until %s.',
            $branch->name,
            $until->format('M j, Y g:i A')
        ));
    }

    public function approveLevel2($scheduleId, $branchId)
    {
        $schedule = MonthEndSchedule::findOrFail($scheduleId);
        $branch = StoreBranch::findOrFail($branchId);

        if (!Auth::user()->can('approve month end count level 2')) {
            abort(403, 'You do not have permission to approve at Level 2.');
        }

        /*
        // Time-sensitive approval condition
        $deadline = Carbon::parse($schedule->calculated_date)->addDays(2)->endOfDay();
        if (Carbon::now('Asia/Manila')->greaterThan($deadline)) {
            MonthEndCountItem::where('month_end_schedule_id', $schedule->id)
                ->where('branch_id', $branch->id)
                ->where('status', 'level1_approved')
                ->update(['status' => 'expired']);
            return back()->withErrors(['error' => 'Approval deadline has passed. Items marked as expired.']);
        }
        */

        try {
            // The posting itself is shared with the Level 1 and submit paths of entities that
            // require fewer approvals (MonthEndCountPostingService).
            app(MonthEndCountPostingService::class)->post($schedule, $branch, MonthEndCountPostingService::FROM_LEVEL2, (int) Auth::id());

            Cache::forget('user_notifications_v7_' . Auth::id());
            $this->clearMonthEndNotificationCaches($branch->id, ['approve month end count level 2', 'view month end count approvals level 2']);
            return redirect()->route('month-end-count-approvals-level2.index')->with('success', 'Level 2 approval completed and inventory updated.');
        } catch (Exception $e) {
            \Log::error('Error during Level 2 approval: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return back()->withErrors(['error' => 'Error during Level 2 approval: ' . $e->getMessage()]);
        }
    }
}
