<?php

namespace App\Http\Middleware;

use App\Models\SidebarMenuSetting;
use App\Http\Services\WastageApprovalSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        $notifications = [
            'massOrdersApprovalCount' => 0,
            'csMassCommitsCount' => 0,
            'csMassCommitsDates' => [],
            'csDtsMassCommitsCount' => 0,
            'csDtsMassCommitsBatches' => [],
            'intercoApprovalCount' => 0,
            'intercoApprovalDates' => [],
            'storeCommitsCount' => 0,
            'storeCommitsDates' => [],
            'wastageLvl1Count' => 0,
            'wastageLvl1Dates' => [],
            'wastageLvl2Count' => 0,
            'wastageLvl2Dates' => [],
            'monthEndLvl1Count' => 0,
            'monthEndLvl1Dates' => [],
            'monthEndLvl2Count' => 0,
            'monthEndLvl2Dates' => [],
            'orderReceivingCount' => 0,
            'orderReceivingDates' => [],
            'salesUploadReminderCount' => 0,
            'salesUploadMissingDetails' => [],
            'ruleExceptionApprovalCount' => 0,
        ];

        if ($user) {
            $cacheKey = 'user_notifications_v7_' . $user->id;

            $notifications = \Illuminate\Support\Facades\Cache::remember($cacheKey, now()->addMinutes(1), function () use ($user) {
                $data = [
                    'massOrdersApprovalCount' => 0,
                    'csMassCommitsCount' => 0,
                    'csMassCommitsDates' => [],
                    'csDtsMassCommitsCount' => 0,
                    'csDtsMassCommitsBatches' => [],
                    'intercoApprovalCount' => 0,
                    'intercoApprovalDates' => [],
                    'storeCommitsCount' => 0,
                    'storeCommitsDates' => [],
                    'wastageLvl1Count' => 0,
                    'wastageLvl1Dates' => [],
                    'wastageLvl2Count' => 0,
                    'wastageLvl2Dates' => [],
                    'monthEndLvl1Count' => 0,
                    'monthEndLvl1Dates' => [],
                    'monthEndLvl2Count' => 0,
                    'monthEndLvl2Dates' => [],
                    'orderReceivingCount' => 0,
                    'orderReceivingDates' => [],
                    'salesUploadReminderCount' => 0,
                    'salesUploadMissingDetails' => [],
                    'ruleExceptionApprovalCount' => 0,
                ];

                $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
                    ->pluck('store_branch_id');

                // Notifications are limited to the current calendar month only.
                // Anything dated before the first day of today's month is not shown.
                $monthStart = \Carbon\Carbon::now()->startOfMonth();
                $monthEnd = \Carbon\Carbon::now()->endOfMonth();

                if ($user->can('view store transactions') && $assignedStoreIds->isNotEmpty()) {
                    // Never look earlier than the start of the current month.
                    $startDate = \Carbon\Carbon::today()->subDays(30);
                    if ($startDate->lt($monthStart)) {
                        $startDate = $monthStart->copy();
                    }
                    $endDate = \Carbon\Carbon::yesterday();
                    
                    // CRITICAL FIX: Use distinct and select only needed columns to avoid pulling millions of rows
                    $existingTransactions = \App\Models\StoreTransaction::whereIn('store_branch_id', $assignedStoreIds)
                        ->whereBetween('order_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                        ->select('store_branch_id', 'order_date')
                        ->distinct()
                        ->get()
                        ->groupBy('store_branch_id')
                        ->map(function ($transactions) {
                            return $transactions->pluck('order_date')->map(function($date) {
                                return \Carbon\Carbon::parse($date)->format('Y-m-d');
                            })->toArray();
                        });

                    $branches = \App\Models\StoreBranch::whereIn('id', $assignedStoreIds)
                        ->where('is_active', true)
                        ->pluck('name', 'id');

                    $datesToCheck = [];
                    for ($date = $endDate->copy(); $date->gte($startDate); $date->subDay()) {
                        $datesToCheck[] = $date->format('Y-m-d');
                    }

                    foreach ($branches as $branchId => $branchName) {
                        $branchTransactions = $existingTransactions->get($branchId, []);
                        foreach ($datesToCheck as $checkDate) {
                            if (!in_array($checkDate, $branchTransactions)) {
                                $data['salesUploadMissingDetails'][] = [
                                    'branch' => $branchName,
                                    'date' => \Carbon\Carbon::parse($checkDate)->format('M d, Y'),
                                ];
                                if (count($data['salesUploadMissingDetails']) >= 50) break 2; // Hard limit for memory safety
                            }
                        }
                    }
                    $data['salesUploadReminderCount'] = count($data['salesUploadMissingDetails']);
                }

                if ($user->can('view approved orders')) {
                    $orderReceivingQuery = \App\Models\StoreOrder::where('order_status', \App\Enum\OrderStatus::COMMITTED->value)
                        ->whereBetween('order_date', [$monthStart, $monthEnd]);
                    if (!$user->hasRole('admin')) {
                        $orderReceivingQuery->whereIn('store_branch_id', $assignedStoreIds);
                    }
                    $data['orderReceivingCount'] = $orderReceivingQuery->count();
                    if ($data['orderReceivingCount'] > 0) {
                        $data['orderReceivingDates'] = $orderReceivingQuery->select('order_date')
                            ->distinct()
                            ->orderBy('order_date')
                            ->limit(10)
                            ->pluck('order_date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->values()
                            ->toArray();
                    }
                }

                if ($user->can('view mass order approval')) {
                    $suppliersForApproval = \App\Models\Supplier::forMassOrderApproval()->pluck('id');
                    // An approver counts only orders waiting for a level they decide
                    // (waiting for Level N = N - 1 levels passed); a viewer counts every pending one.
                    $approvalLevels = app(\App\Http\Services\MassOrderApprovalLevelService::class)->approvableLevels($user);
                    $data['massOrdersApprovalCount'] = \App\Models\StoreOrder::where('variant', 'mass regular')
                        ->whereIn('supplier_id', $suppliersForApproval)
                        ->where('order_status', 'pending')
                        ->when($approvalLevels, fn ($q) => $q->whereIn('approved_level', array_map(fn ($level) => $level - 1, $approvalLevels)))
                        ->whereBetween('order_date', [$monthStart, $monthEnd])
                        ->count();
                }

                if ($user->can('edit finished good commits') || $user->can('edit other commits') || $user->can('edit control commits')) {
                    // AO, EO and ALOC have no CS commit, even when placed approved with their
                    // approval switched off.
                    $csMassCommitsQuery = \App\Models\StoreOrder::where('variant', 'mass regular')
                        ->where('order_status', 'approved')
                        ->whereNotIn('supplier_id', \App\Models\Supplier::whereIn('supplier_code', \App\Models\Supplier::UNRESTRICTED_TEMPLATES)->select('id'))
                        ->whereBetween('order_date', [$monthStart, $monthEnd])
                        ->whereHas('storeOrderItems', function ($q) {
                            $q->where('quantity_commited', '>', 0);
                        });
                    $data['csMassCommitsCount'] = $csMassCommitsQuery->count();
                    if ($data['csMassCommitsCount'] > 0) {
                         $data['csMassCommitsDates'] = $csMassCommitsQuery->select('order_date')->distinct()->limit(10)->pluck('order_date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->values()
                            ->toArray();
                    }
                }

                if ($user->can('edit cs dts mass commit')) {
                    $csDtsQuery = \App\Models\StoreOrder::where('variant', 'mass dts')
                        ->where('order_status', 'approved')
                        ->whereNotNull('batch_reference')
                        ->whereBetween('order_date', [$monthStart, $monthEnd]);
                    $data['csDtsMassCommitsCount'] = $csDtsQuery->distinct('batch_reference')->count('batch_reference');
                    if ($data['csDtsMassCommitsCount'] > 0) {
                        $data['csDtsMassCommitsBatches'] = $csDtsQuery->distinct('batch_reference')->limit(10)->pluck('batch_reference')->toArray();
                    }
                }

                if ($user->can('view interco approvals') && $assignedStoreIds->isNotEmpty()) {
                    $intercoApprovalQuery = \App\Models\StoreOrder::whereNotNull('interco_number')
                        ->where('variant', 'INTERCO')
                        ->whereIn('store_branch_id', $assignedStoreIds)
                        ->where('interco_status', 'open')
                        ->whereBetween('order_date', [$monthStart, $monthEnd]);
                    $data['intercoApprovalCount'] = $intercoApprovalQuery->count();
                    if ($data['intercoApprovalCount'] > 0) {
                        $data['intercoApprovalDates'] = $intercoApprovalQuery->select('order_date')->distinct()->limit(10)->pluck('order_date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->values()
                            ->toArray();
                    }
                }

                if ($user->can('view store commits')) {
                    $storeCommitsQuery = \App\Models\StoreOrder::whereNotNull('interco_number')
                        ->where('interco_status', 'approved')
                        ->whereBetween('order_date', [$monthStart, $monthEnd]);
                    if (!$user->hasRole('admin')) {
                        $storeCommitsQuery->whereIn('sending_store_branch_id', $assignedStoreIds);
                    }
                    $data['storeCommitsCount'] = $storeCommitsQuery->count();
                    if ($data['storeCommitsCount'] > 0) {
                        $data['storeCommitsDates'] = $storeCommitsQuery->select('order_date')->distinct()->limit(10)->pluck('order_date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->values()
                            ->toArray();
                    }
                }
                
                if ($user->can('view wastage approval level 1') && $assignedStoreIds->isNotEmpty()) {
                    $baseWastageLvl1Query = \App\Models\Wastage::whereIn('store_branch_id', $assignedStoreIds)
                        ->where('wastage_status', 'pending')
                        ->whereBetween('created_at', [$monthStart, $monthEnd]);
                    
                    $data['wastageLvl1Count'] = \Illuminate\Support\Facades\DB::table(
                        (clone $baseWastageLvl1Query)->select('wastage_no', 'store_branch_id')->distinct(), 
                        'sub'
                    )->count();
                    
                    if ($data['wastageLvl1Count'] > 0) {
                        $data['wastageLvl1Dates'] = (clone $baseWastageLvl1Query)
                            ->selectRaw('COALESCE(wastage_date, CONVERT(date, created_at)) as date')
                            ->distinct()
                            ->orderBy('date')
                            ->limit(10)
                            ->pluck('date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->toArray();
                    }
                }

                if (app(WastageApprovalSettingsService::class)->shouldShowLevel2() && $user->can('view wastage approval level 2') && $assignedStoreIds->isNotEmpty()) {
                    $baseWastageLvl2Query = \App\Models\Wastage::whereIn('store_branch_id', $assignedStoreIds)
                        ->where('wastage_status', 'approved_lvl1')
                        ->whereBetween('created_at', [$monthStart, $monthEnd]);
                    
                    $data['wastageLvl2Count'] = \Illuminate\Support\Facades\DB::table(
                        (clone $baseWastageLvl2Query)->select('wastage_no', 'store_branch_id')->distinct(),
                        'sub'
                    )->count();
                    
                    if ($data['wastageLvl2Count'] > 0) {
                        $data['wastageLvl2Dates'] = (clone $baseWastageLvl2Query)
                            ->selectRaw('COALESCE(wastage_date, CONVERT(date, created_at)) as date')
                            ->distinct()
                            ->orderBy('date')
                            ->limit(10)
                            ->pluck('date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->toArray();
                    }
                }
                
                if (($user->can('view month end count approvals') || $user->can('approve month end count level 1')) && $assignedStoreIds->isNotEmpty()) {
                    $monthEndLvl1Query = \App\Models\MonthEndCountItem::whereIn('month_end_count_items.branch_id', $assignedStoreIds)
                        ->where('month_end_count_items.status', 'pending_level1_approval')
                        ->whereHas('schedule', function ($q) use ($monthStart, $monthEnd) {
                            $q->whereBetween('calculated_date', [$monthStart, $monthEnd]);
                        });
                    
                    $data['monthEndLvl1Count'] = \Illuminate\Support\Facades\DB::table(
                        (clone $monthEndLvl1Query)->select('month_end_schedule_id', 'branch_id')->distinct(),
                        'sub'
                    )->count();
                    
                    if ($data['monthEndLvl1Count'] > 0) {
                         $data['monthEndLvl1Dates'] = (clone $monthEndLvl1Query)
                            ->join('month_end_schedules as mes', 'month_end_count_items.month_end_schedule_id', '=', 'mes.id')
                            ->selectRaw('CONVERT(date, mes.calculated_date) as date')
                            ->distinct()
                            ->orderBy('date')
                            ->limit(10)
                            ->pluck('date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->toArray();
                    }
                }

                if (($user->can('view month end count approvals level 2') || $user->can('approve month end count level 2')) && $assignedStoreIds->isNotEmpty()) {
                    $monthEndLvl2Query = \App\Models\MonthEndCountItem::whereIn('month_end_count_items.branch_id', $assignedStoreIds)
                        ->where('month_end_count_items.status', 'level1_approved')
                        ->whereHas('schedule', function ($q) use ($monthStart, $monthEnd) {
                            $q->whereBetween('calculated_date', [$monthStart, $monthEnd]);
                        });
                    
                    $data['monthEndLvl2Count'] = \Illuminate\Support\Facades\DB::table(
                        (clone $monthEndLvl2Query)->select('month_end_schedule_id', 'branch_id')->distinct(),
                        'sub'
                    )->count();
                    
                    if ($data['monthEndLvl2Count'] > 0) {
                         $data['monthEndLvl2Dates'] = (clone $monthEndLvl2Query)
                            ->join('month_end_schedules as mes', 'month_end_count_items.month_end_schedule_id', '=', 'mes.id')
                            ->selectRaw('CONVERT(date, mes.calculated_date) as date')
                            ->distinct()
                            ->orderBy('date')
                            ->limit(10)
                            ->pluck('date')
                            ->map(fn($date) => \Carbon\Carbon::parse($date)->format('M d, Y'))
                            ->toArray();
                    }
                }

                // Business-rule exception requests this user can decide.
                $data['ruleExceptionApprovalCount'] = app(\App\Http\Services\RuleExceptionService::class)
                    ->decidableQuery($user)
                    ->count();

                return $data;
            });
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? $request->user()->load('roles', 'permissions') : null,
                'roles' => $request->user() ? $request->user()->getRoleNames() : [],
                'permissions' => $request->user() ? $request->user()->getAllPermissions()->pluck('name') : [],
                'is_admin' => $request->user() ? $request->user()->hasRole('admin') : false,
                'entities' => $request->user()
                    ? $request->user()->accessibleEntities()->where('is_active', true)
                        ->orderBy('name')->get(['entities.id', 'name', 'code', 'logo_path'])
                    : [],
                'activeEntity' => app(\App\Support\EntityContext::class)->id(),
            ],
            // Banners written in Sidebar Management > Announcements for the module of this page.
            // Not "announcements": a page prop of that name (Sidebar Management's list) would replace it.
            'pageAnnouncements' => function () use ($request, $user) {
                $menuKey = $user ? \App\Http\Middleware\CheckSidebarMenuActive::menuKeyFor($request->route()?->getName()) : null;

                return $menuKey
                    ? \App\Models\Announcement::showingOn($menuKey, app(\App\Support\EntityContext::class)->id(), now('Asia/Manila')->toDateString())
                        ->get(['id', 'title', 'message', 'tone'])
                    : [];
            },
            'workflowGuidance' => function () use ($request, $user) {
                // Hidden on every page while Sidebar Management's switch is off.
                if ($user && ! app(\App\Http\Services\WorkflowGuidanceService::class)->panelVisible()) return null;
                if (!$user || !$request->routeIs('mass-orders.*', 'dts-mass-orders.*', 'mass-orders-approval.*', 'cs-mass-commits.*', 'cs-dts-mass-commits.*', 'orders-receiving.*', 'receiving-approvals.*', 'store-transactions.*', 'wastage.*', 'wastage-approval-lvl1.*', 'wastage-approval-lvl2.*', 'month-end-count.*', 'month-end-count-approvals.*', 'month-end-count-approvals-level2.*', 'interco.*', 'interco-approval.*', 'interco-receiving.*', 'store-commits.*')) return null;
                return [
                    'catalog' => app(\App\Http\Services\WorkflowGuidanceService::class)->catalog($user),
                    'branches' => $user->store_branches()->get(['store_branches.id', 'name']),
                    'suppliers' => $user->suppliers()->get(['suppliers.id', 'name', 'suppliers.supplier_code']),
                ];
            },
            'notifications' => $notifications,
            // Sidebar badge on Inbound Orders: deliveries due today not received yet, in the user's
            // stores. Cached a minute, like the bell; the key carries the entity and the day.
            'inboundDueToday' => function () use ($user) {
                if (! $user || ! $user->can('view approved orders')) {
                    return null;
                }

                $key = 'inbound_due_today_v1_'.$user->id.'_'.app(\App\Support\EntityContext::class)->id()
                    .'_'.now('Asia/Manila')->toDateString();

                return \Illuminate\Support\Facades\Cache::remember($key, now()->addMinute(),
                    fn () => app(\App\Http\Services\OrderReceivingService::class)->dueToday());
            },
            'flash' => [
                'message' => $request->session()->get('message'),
                'import_summary' => $request->session()->get('import_summary'),
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'info' => $request->session()->get('info'),
                'skippedItems' => $request->session()->get('skippedItems'),
                'warning' => $request->session()->get('warning'),
                'skipped_import_rows' => $request->session()->get('skipped_import_rows'),
                'created_count' => $request->session()->get('created_count'),
                'skipped_stores' => $request->session()->get('skipped_stores'),
                'summary_messages' => $request->session()->get('summary_messages'),
                'summary_counts' => $request->session()->get('summary_counts'),
            ],
            'previous' => fn() => URL::previous(),
            'sidebarSettings' => fn() => $request->user() ? SidebarMenuSetting::getSettingsMap() : [],
            'wastageApprovalConfig' => fn() => $request->user() ? app(WastageApprovalSettingsService::class)->sharedConfig() : null,
            // The active entity's month end count approval levels, and which approval pages still have work.
            'mecApprovalConfig' => fn() => $request->user() ? app(\App\Http\Services\MonthEndCountSettingsService::class)->approvalConfig() : null,
        ];
    }
}
