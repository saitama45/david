<?php

namespace App\Http\Controllers;

use App\Models\SAPMasterfile;
use App\Models\SapItemType;
use App\Models\StoreBranch;
use App\Models\Supplier;
use App\Models\StoreOrderItem;
use App\Models\StoreTransactionItem;
use App\Models\SupplierItems;
use App\Models\Wastage;
use App\Models\MonthEndCountItem;
use App\Models\MonthEndSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Carbon\Carbon;
use App\Exports\InventoryMovementDetailExport;
use App\Exports\InventoryMovementReportExport;
use App\Http\Services\InventoryMovementAdjustmentService;
use App\Http\Services\InventoryMovementDetailService;
use App\Http\Services\InventoryMovementService;
use App\Http\Services\SapItemTypeService;
use App\Support\BomConsumptions;
use App\Support\SubPrepBreakdown;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class InventoryMovementReportController extends Controller
{
    public function index(Request $request)
    {
        ini_set('max_execution_time', 600); // 10 minutes
        ini_set('memory_limit', '1024M');

        $user = Auth::user();
        $filters = $request->only(['date_from', 'date_to', 'branch_id', 'supplier_code', 'search', 'filter_item_type', 'per_page', 'sort_field', 'sort_direction']);

        // Defaults
        $filters['date_from'] = $filters['date_from'] ?? Carbon::today('Asia/Manila')->startOfMonth()->format('Y-m-d');
        $filters['date_to'] = $filters['date_to'] ?? Carbon::today('Asia/Manila')->format('Y-m-d');
        $filters['per_page'] = $filters['per_page'] ?? 50;
        $filters['inventory_class'] = SapItemType::inventoryClassOrDefault($request->input('inventory_class'));

        $user->load('store_branches');
        $assignedStoreIds = $user->store_branches->pluck('id');
        
        $branches = StoreBranch::whereIn('id', $assignedStoreIds)
            ->orderBy('name')
            ->get(['id', 'name', 'branch_code']);

        $suppliers = $this->getSupplierOptions($user);
        $assignedSupplierCodes = $suppliers->pluck('value')->toArray();

        if (!empty($filters['supplier_code']) && !in_array($filters['supplier_code'], $assignedSupplierCodes, true)) {
            unset($filters['supplier_code']);
        }

        if (!$request->has('branch_id') && $branches->isNotEmpty()) {
            $filters['branch_id'] = $branches->first()->id;
        }

        $allSapItems = $this->reportItems($filters);
        $allMovementData = collect($this->getMovementData($allSapItems, $filters));

        if (!empty($filters['sort_field'])) {
            $sortField = $filters['sort_field'];
            $sortDirection = $filters['sort_direction'] ?? 'asc';
            
            if ($sortDirection === 'desc') {
                $allMovementData = $allMovementData->sortByDesc($sortField, SORT_REGULAR);
            } else {
                $allMovementData = $allMovementData->sortBy($sortField, SORT_REGULAR);
            }
        }

        $currentPage = \Illuminate\Pagination\Paginator::resolveCurrentPage() ?: 1;
        $perPage = (int) $filters['per_page'];
        
        $paginatedData = new \Illuminate\Pagination\LengthAwarePaginator(
            $allMovementData->forPage($currentPage, $perPage)->values(),
            $allMovementData->count(),
            $perPage,
            $currentPage,
            ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]
        );
        $paginatedData->appends($request->all());

        return Inertia::render('Reports/InventoryMovementReport/Index', [
            'movementData' => $paginatedData->items(),
            'sapItems' => $paginatedData,
            'filters' => $filters,
            'branches' => $branches,
            'suppliers' => $suppliers,
            'inventoryClasses' => SapItemType::INVENTORY_CLASSES,
        ]);
    }

    /**
     * The transactions behind one figure of the report, for the popup a click on it opens:
     * one item, one column, one page of lines, each with the link of its reference.
     */
    public function details(Request $request)
    {
        [$sapRows, $branchId, $filters, $metric, $page] = $this->detailRequest($request);

        return response()->json(app(InventoryMovementDetailService::class)->details($sapRows, $branchId, $filters, $metric, $page));
    }

    /**
     * The popup's list as an Excel file: every line of the figure, not only the page of
     * them the popup is showing.
     */
    public function exportDetailsExcel(Request $request)
    {
        ini_set('max_execution_time', 600); // 10 minutes
        ini_set('memory_limit', '1024M');

        [$sapRows, $branchId, $filters, $metric] = $this->detailRequest($request);

        $branch = StoreBranch::find($branchId);
        $item = $sapRows->first();

        $fileName = 'inventory-movement-' . Str::slug(InventoryMovementDetailService::LABELS[$metric][0])
            . '-' . Str::slug($item->ItemCode)
            . ($branch ? '-' . Str::slug($branch->branch_code ?: $branch->name) : '')
            . '-' . $filters['date_from'] . '-to-' . $filters['date_to'] . '.xlsx';

        return Excel::download(
            new InventoryMovementDetailExport(
                app(InventoryMovementDetailService::class)->details($sapRows, $branchId, $filters, $metric, 1, null),
                $metric,
                (string) $item->ItemCode,
                (string) $item->ItemDescription,
                $branch,
                $filters,
                Auth::user()->full_name,
                Carbon::now('Asia/Manila')->format('Y-m-d H:i:s')
            ),
            $fileName
        );
    }

    /**
     * What a request for the transactions behind one figure asks for, checked: the popup
     * and its Excel export read the same item, store, period and column.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: int, 2: array{date_from: string, date_to: string}, 3: string, 4: int}
     */
    private function detailRequest(Request $request): array
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'sap_code' => ['required', 'string', 'max:255'],
            'metric' => ['required', \Illuminate\Validation\Rule::in(InventoryMovementDetailService::METRICS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // Only a store the user is assigned to, as the report's own store list.
        $user = Auth::user();
        $user->load('store_branches');
        abort_unless($user->store_branches->contains('id', (int) $validated['branch_id']), 403, 'You are not assigned to this store.');

        // The item's active rows, the ones the report converts its units with.
        $sapRows = SAPMasterfile::where('is_active', true)->where('ItemCode', $validated['sap_code'])->orderBy('id')->get();
        abort_if($sapRows->isEmpty(), 404);

        return [
            $sapRows,
            (int) $validated['branch_id'],
            ['date_from' => Carbon::parse($validated['date_from'])->toDateString(), 'date_to' => Carbon::parse($validated['date_to'])->toDateString()],
            $validated['metric'],
            (int) ($validated['page'] ?? 1),
        ];
    }

    /**
     * Enters, or replaces, the adjustment of one item's Variance with the reason for it.
     * It belongs to the store and the month of the report's To Date, and posts no stock.
     */
    public function saveAdjustment(Request $request, InventoryMovementAdjustmentService $adjustments)
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer'],
            'date_to' => ['required', 'date'],
            'sap_code' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'numeric', 'between:-999999999,999999999'],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'quantity.required' => 'Enter the adjustment quantity. Enter 0 to take an adjustment back.',
            'quantity.numeric' => 'The adjustment must be a number.',
            'reason.required' => 'Enter the reason for the adjustment.',
            'reason.max' => 'The reason may not be longer than 500 characters.',
        ]);

        // Only a store the user is assigned to, as the report's own store list.
        $user = Auth::user();
        $user->load('store_branches');
        abort_unless($user->store_branches->contains('id', (int) $validated['branch_id']), 403, 'You are not assigned to this store.');

        $branch = StoreBranch::findOrFail((int) $validated['branch_id']);

        // The item's active rows: the report shows it in their unit, and so is the adjustment.
        $sapRows = SAPMasterfile::where('is_active', true)->where('ItemCode', $validated['sap_code'])->orderBy('id')->get();
        abort_if($sapRows->isEmpty(), 404);

        $adjustment = $adjustments->save(
            $branch,
            (string) $sapRows->first()->ItemCode,
            ['date_to' => Carbon::parse($validated['date_to'])->toDateString()],
            (float) $validated['quantity'],
            $validated['reason'],
            app(InventoryMovementService::class)->itemUnits($sapRows)[0],
            $user->id
        );

        return response()->json(['adjustment' => $adjustments->fields($adjustment)]);
    }

    public function exportPdf(Request $request)
    {
        ['filters' => $filters, 'movementData' => $movementData, 'branch' => $branch, 'supplier' => $supplier, 'generatedAt' => $generatedAt]
            = $this->buildExportReport($request);

        $pdf = Pdf::loadView('pdf.inventory-movement-report', [
            'movementData' => $movementData,
            'filters' => $filters,
            'branch' => $branch,
            'supplier' => $supplier,
            'date_generated' => $generatedAt,
            'generated_by' => Auth::user()->full_name,
        ]);

        return $pdf->setPaper('legal', 'landscape')->stream('inventory-movement-report.pdf');
    }

    public function exportExcel(Request $request)
    {
        ['filters' => $filters, 'movementData' => $movementData, 'branch' => $branch, 'supplier' => $supplier, 'generatedAt' => $generatedAt]
            = $this->buildExportReport($request);

        $fileName = 'inventory-movement-report'
            . ($branch ? '-' . Str::slug($branch->branch_code ?: $branch->name) : '')
            . '-' . $filters['date_from'] . '-to-' . $filters['date_to'] . '.xlsx';

        return Excel::download(
            new InventoryMovementReportExport(
                $movementData,
                $filters,
                $branch,
                $supplier,
                Auth::user()->full_name,
                $generatedAt
            ),
            $fileName
        );
    }

    /**
     * Resolve the same filtered dataset both exports render, so the PDF and the
     * Excel file can never disagree about what the report contains.
     */
    private function buildExportReport(Request $request): array
    {
        ini_set('max_execution_time', 600); // 10 minutes
        ini_set('memory_limit', '1024M');

        $user = Auth::user();
        $filters = $request->only(['date_from', 'date_to', 'branch_id', 'supplier_code', 'search', 'filter_item_type']);

        $filters['date_from'] = $filters['date_from'] ?? Carbon::today('Asia/Manila')->startOfMonth()->format('Y-m-d');
        $filters['date_to'] = $filters['date_to'] ?? Carbon::today('Asia/Manila')->format('Y-m-d');
        $filters['inventory_class'] = SapItemType::inventoryClassOrDefault($request->input('inventory_class'));

        $assignedSupplierCodes = $this->getSupplierOptions($user)->pluck('value')->toArray();

        if (!empty($filters['supplier_code']) && !in_array($filters['supplier_code'], $assignedSupplierCodes, true)) {
            unset($filters['supplier_code']);
        }

        $sapItems = $this->reportItems($filters);

        return [
            'filters' => $filters,
            'movementData' => $this->getMovementData($sapItems, $filters),
            'branch' => StoreBranch::find($filters['branch_id']),
            'supplier' => !empty($filters['supplier_code'])
                ? Supplier::where('supplier_code', $filters['supplier_code'])->first()
                : null,
            // Stamped in Asia/Manila explicitly: APP_TIMEZONE is not set in every
            // environment, and a bare now() then prints the report 8 hours behind.
            'generatedAt' => Carbon::now('Asia/Manila')->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * The SAP rows the report lists: items with a movement at the store in the period, searched,
     * of the supplier and Item Type asked for. A Sub-Prep (a prep mix) is never one - whatever
     * moved under its code is charged to the raw materials on its BOM - so a raw material whose
     * only movement is a mix's (the mix was counted, a drink used it) is listed in its place.
     */
    private function reportItems(array $filters)
    {
        $query = SAPMasterfile::query()
            ->where('is_active', true);

        $entityId = !empty($filters['branch_id'])
            ? (InventoryMovementService::entitiesOf([(int) $filters['branch_id']])[(int) $filters['branch_id']] ?? null)
            : null;
        $subPreps = SubPrepBreakdown::forEntities([$entityId]);
        $subPrepCodes = $subPreps->codesOf($entityId);

        if (!empty($filters['branch_id'])) {
            $viaSubPreps = [];

            if ($subPrepCodes !== []) {
                // A count of a mix moves only raw materials counted themselves, already listed.
                $moved = SAPMasterfile::query()->whereIn('ItemCode', $subPrepCodes);
                $this->applyMovementFilter($moved, $filters, [], false);
                $viaSubPreps = $subPreps->ingredientCodes($entityId, $moved->distinct()->pluck('ItemCode')->all());
            }

            $this->applyMovementFilter($query, $filters, $viaSubPreps);
        }

        if ($subPrepCodes !== []) {
            $query->whereNotIn('ItemCode', $subPrepCodes);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function($q) use ($search) {
                $q->where('ItemCode', 'like', "%{$search}%")
                  ->orWhere('ItemDescription', 'like', "%{$search}%");
            });
        }

        $this->applySupplierFilter($query, $filters);

        return $this->withinItemTypeFilters($query->get(), $filters);
    }

    private function applySupplierFilter($query, $filters)
    {
        if (empty($filters['supplier_code']) || $filters['supplier_code'] === 'all') {
            return;
        }

        $supplierCode = $filters['supplier_code'];

        if ($supplierCode === 'CPO') {
            $branchId = $filters['branch_id'] ?? null;
            $dateFrom = $filters['date_from'] ?? null;
            $dateTo = $filters['date_to'] ?? null;

            $query->whereExists(function($sub) use ($supplierCode, $branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('store_order_items as soi')
                    ->join('store_orders as so', 'soi.store_order_id', '=', 'so.id')
                    ->join('suppliers as s', 'so.supplier_id', '=', 's.id')
                    ->whereColumn('soi.item_code', 'sap_masterfiles.ItemCode')
                    ->where('s.supplier_code', $supplierCode)
                    ->whereNull('so.interco_number');

                if (!empty($branchId)) {
                    $sub->where('so.store_branch_id', $branchId);
                }

                if (!empty($dateFrom) && !empty($dateTo)) {
                    $sub->whereBetween('so.order_date', [$dateFrom, $dateTo]);
                }
            });

            return;
        }

        $query->whereExists(function($sub) use ($supplierCode) {
            $sub->select(DB::raw(1))
                ->from('supplier_items')
                ->whereColumn('supplier_items.ItemCode', 'sap_masterfiles.ItemCode')
                ->where('supplier_items.SupplierCode', $supplierCode)
                ->where('supplier_items.is_active', true);
        });
    }

    private function getSupplierOptions($user)
    {
        $suppliers = $user->suppliers()
            ->where('suppliers.is_active', true)
            ->orderBy('name')
            ->get(['suppliers.supplier_code', 'suppliers.name']);

        if ($suppliers->isEmpty()) {
            $suppliers = Supplier::where('is_active', true)
                ->orderBy('name')
                ->get(['supplier_code', 'name']);
        }

        return $suppliers->map(fn ($supplier) => [
            'label' => $supplier->name . ' (' . $supplier->supplier_code . ')',
            'value' => $supplier->supplier_code,
        ])->values();
    }

    /**
     * @param  array<int, string>  $alsoItems  item codes listed whatever moved (a Sub-Prep's raw materials)
     * @param  bool  $withCounts  whether a month end count of the item is a movement
     */
    private function applyMovementFilter($query, $filters, array $alsoItems = [], bool $withCounts = true)
    {
        $branchId = $filters['branch_id'];
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];

        $query->where(function($q) use ($branchId, $dateFrom, $dateTo, $alsoItems, $withCounts) {
            // Check for procurement activity (Ordered, Committed, or Received) based on order_date
            $q->whereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('store_order_items as soi')
                    ->join('store_orders as so', 'soi.store_order_id', '=', 'so.id')
                    ->whereColumn('soi.item_code', 'sap_masterfiles.ItemCode')
                    ->where('so.store_branch_id', $branchId)
                    ->whereBetween('so.order_date', [$dateFrom, $dateTo]);
            })
            // Check for what sales used, frozen when they were posted
            ->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('bom_consumptions as bc')
                    ->where('bc.source_type', BomConsumptions::SALE)
                    ->whereNull('bc.superseded_at')
                    ->whereColumn('bc.item_code', 'sap_masterfiles.ItemCode')
                    ->where('bc.store_branch_id', $branchId)
                    ->whereBetween('bc.business_date', [$dateFrom, $dateTo]);
            })
            // Check for what wasted Sub-Preps and finished goods used, frozen at approval, by their Wastage Date
            ->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('bom_consumptions as bc')
                    ->join('wastages as fw', 'bc.wastage_id', '=', 'fw.id')
                    ->where('bc.source_type', BomConsumptions::WASTAGE)
                    ->whereNull('bc.superseded_at')
                    ->whereColumn('bc.item_code', 'sap_masterfiles.ItemCode')
                    ->where('bc.store_branch_id', $branchId)
                    ->whereBetween(InventoryMovementService::wastageDate('fw'), [$dateFrom, $dateTo]);
            })
            // Check for sales not frozen yet via today's BOM, by the POS sales date (order_date), not the import timestamp
            ->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('store_transaction_items as sti')
                    ->join('store_transactions as st', 'sti.store_transaction_id', '=', 'st.id')
                    ->where('st.store_branch_id', $branchId)
                    ->whereBetween('st.order_date', [$dateFrom, $dateTo])
                    ->whereNull('st.bom_frozen_at')
                    ->whereExists(function($inner) {
                        $inner->select(DB::raw(1))
                            ->from('pos_masterfiles_bom as b')
                            ->whereColumn('b.ItemCode', 'sap_masterfiles.ItemCode')
                            ->join('pos_masterfiles as pm', 'b.POSCode', '=', 'pm.POSCode')
                            ->whereColumn('pm.id', 'sti.product_id');
                    });
            })
            // Check for wastage
            ->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('wastages')
                    ->join('sap_masterfiles as sap2', 'wastages.sap_masterfile_id', '=', 'sap2.id')
                    ->whereColumn('sap2.ItemCode', 'sap_masterfiles.ItemCode')
                    ->where('store_branch_id', $branchId)
                    ->where('wastage_status', \App\Enums\WastageStatus::APPROVED_LVL2->value)
                    ->whereBetween(InventoryMovementService::wastageDate('wastages'), [$dateFrom, $dateTo]);
            })
            // Check for a wasted Sub-Prep not frozen yet whose BOM of today uses the item
            ->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('wastages')
                    ->join('pos_masterfiles as pm2', 'wastages.pos_masterfile_id', '=', 'pm2.id')
                    ->join('pos_masterfiles_bom as b2', 'b2.POSCode', '=', 'pm2.POSCode')
                    ->whereColumn('b2.ItemCode', 'sap_masterfiles.ItemCode')
                    ->whereColumn('b2.entity_id', 'pm2.entity_id')
                    ->whereNull('wastages.sap_masterfile_id')
                    ->whereNull('wastages.bom_frozen_at')
                    ->where('wastages.store_branch_id', $branchId)
                    ->where('wastages.wastage_status', \App\Enums\WastageStatus::APPROVED_LVL2->value)
                    ->whereBetween(InventoryMovementService::wastageDate('wastages'), [$dateFrom, $dateTo]);
            })
            // Check for Interco Outbound (as sending store)
            ->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $sub->select(DB::raw(1))
                    ->from('store_order_items as soi')
                    ->join('store_orders as so', 'soi.store_order_id', '=', 'so.id')
                    ->whereColumn('soi.item_code', 'sap_masterfiles.ItemCode')
                    ->where('so.sending_store_branch_id', $branchId)
                    ->whereNotNull('so.interco_number')
                    ->whereBetween('so.order_date', [$dateFrom, $dateTo]);
            });

            // Check for MEC Balances (Beginning or Actual)
            $q->when($withCounts, fn ($counts) => $counts->orWhereExists(function($sub) use ($branchId, $dateFrom, $dateTo) {
                $prevMonth = Carbon::parse($dateFrom)->subMonth();
                $currMonth = Carbon::parse($dateTo);
                
                $sub->select(DB::raw(1))
                    ->from('month_end_count_items as meci')
                    ->join('month_end_schedules as mes', 'meci.month_end_schedule_id', '=', 'mes.id')
                    ->join('sap_masterfiles as sap2', 'meci.sap_masterfile_id', '=', 'sap2.id')
                    ->whereColumn('sap2.ItemCode', 'sap_masterfiles.ItemCode')
                    ->where('meci.branch_id', $branchId)
                    ->where(function($inner) use ($prevMonth, $currMonth) {
                        $inner->where(function($p) use ($prevMonth) {
                            $p->where('mes.year', $prevMonth->year)
                              ->where('mes.month', $prevMonth->month);
                        })->orWhere(function($c) use ($currMonth) {
                            $c->where('mes.year', $currMonth->year)
                              ->where('mes.month', $currMonth->month);
                        });
                    });
            }));

            // The raw materials of a Sub-Prep that moved: their movement is the mix's.
            if ($alsoItems !== []) {
                $q->orWhereIn('sap_masterfiles.ItemCode', $alsoItems);
            }
        });
    }


    /**
     * The per-item movement rows, from the service the Month End Count template shares,
     * with the report's own Adjustment, Final Variance and Item Type added to each.
     */
    private function getMovementData($sapItems, $filters)
    {
        $itemTypes = app(SapItemTypeService::class)->byItemCode();

        return array_map(
            fn (array $row) => $row + ['item_type' => $itemTypes->get(SapItemTypeService::normalize($row['sap_code']))?->name],
            app(InventoryMovementAdjustmentService::class)->apply(
                app(InventoryMovementService::class)->movementData($sapItems, $filters),
                $filters['branch_id'] ?? null,
                $filters
            )
        );
    }

    /** The SAP rows of the Inventory Class and Item Type asked for, before anything is worked out for them. */
    private function withinItemTypeFilters($sapItems, array $filters)
    {
        $itemTypes = app(SapItemTypeService::class)->byItemCode();

        return $sapItems->filter(fn ($row) => SapItemTypeService::inReport($itemTypes, $row->ItemCode, $filters))->values();
    }
}
