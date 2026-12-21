<?php

namespace App\Http\Services;

use App\Models\MonthEndSchedule;
use App\Models\Supplier;
use App\Models\SupplierItems;
use App\Support\SubPrepBreakdown;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Inventory Movement Report's per-item quantities, Theoretical SOH included.
 *
 * The Month End Count template's Current SOH is the same Theoretical SOH, so both
 * read it from here and can never drift apart.
 */
class InventoryMovementService
{
    /** SAP Item Types whose stock is used up in operations rather than sold through a recipe. */
    public const SUPPLIES_ITEM_TYPES = ['OPERATING SUPPLIES', 'CLEANING SUPPLIES'];

    /** The Supplier Items category that tags an item as supplies. */
    public const SUPPLIES_CATEGORY = 'SUPPLIES';

    /** Interco transfers that will move stock once received: approved, with or without a commit. */
    public const PENDING_INTERCO_STATUSES = ['approved', 'committed', 'in_transit'];

    /** Above this many item codes the list is left out of the queries - see movementDataForBranches(). */
    private const ITEM_FILTER_LIMIT = 200;

    /**
     * One row per ItemCode, every quantity converted into the item's SAP BaseUOM (36 Gm sold = 0.036 Bag).
     *
     * An item carries several sap_masterfiles rows (one per AltUOM, and since SAP restates
     * packs in a second base, possibly two BaseUOM=AltUOM rows). Orders are in the ordered
     * unit, sales in the BOM unit, wastage in the chosen row's AltUOM and counts in their own
     * uom, so each source is summed per (ItemCode, unit) and converted here. Joining back to
     * sap_masterfiles by ItemCode would count every line once per matching row.
     */
    public function movementData($sapItems, array $filters): array
    {
        if (empty($filters['branch_id'])) {
            return [];
        }

        return $this->movementDataForBranches($sapItems, [$filters['branch_id']], $filters)[(int) $filters['branch_id']] ?? [];
    }

    /**
     * movementData() for several branches in one pass. The Qty Variance / Cost Variance
     * report reads a whole count across stores from here, so its figures are the report's
     * own and one set of queries serves every store.
     *
     * @param  array<int, int>  $branchIds
     * @return array<int, array<int, array<string, mixed>>> branch id => rows, as movementData() returns them
     */
    public function movementDataForBranches($sapItems, array $branchIds, array $filters): array
    {
        $branchIds = array_values(array_unique(array_map('intval', $branchIds)));
        $movementData = array_fill_keys($branchIds, []);

        if (empty($branchIds) || empty($sapItems)) {
            return $movementData;
        }

        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];
        $itemsByCode = collect($sapItems)->filter(fn ($sapItem) => filled($sapItem->ItemCode))->groupBy('ItemCode');
        // As strings: a numeric code ("213") turns into an integer array key, and SQL Server
        // then casts the whole ItemCode column to int and fails on the first lettered code.
        $sapItemCodes = $itemsByCode->keys()->map(fn ($itemCode) => (string) $itemCode)->all();

        // A Sub-Prep (a prep mix) holds no stock: whatever is filed under its code is charged to
        // the raw materials on its BOM below, so its rows are read even when it is not listed.
        $entityOf = self::entitiesOf($branchIds);
        $subPreps = SubPrepBreakdown::forEntities(array_values($entityOf));

        // A long item list is not sent to SQL Server: binding it costs about half a
        // millisecond per code in every query of every request (a month's items took seconds),
        // and it can exceed the 2100 parameter limit. Each query is already narrowed to the
        // branches and the period, and rows of other items are never looked up below.
        $itemFilter = count($sapItemCodes) > self::ITEM_FILTER_LIMIT
            ? null
            : array_values(array_unique(array_merge($sapItemCodes, $subPreps->codes())));
        $onlyItems = fn (string $column) => fn ($query) => $itemFilter === null ? $query : $query->whereIn($column, $itemFilter);
        $selectedSupplier = !empty($filters['supplier_code']) && $filters['supplier_code'] !== 'all'
            ? Supplier::where('supplier_code', $filters['supplier_code'])->first()
            : null;

        $supplierItemQuery = SupplierItems::with('supplier')
            ->where('is_active', true)
            ->tap($onlyItems('ItemCode'));

        if (!empty($filters['supplier_code']) && $filters['supplier_code'] !== 'all') {
            $supplierItemQuery->where('SupplierCode', $filters['supplier_code']);
        }

        $supplierItems = $supplierItemQuery->get(['ItemCode', 'uom', 'SupplierCode']);

        $supplierLookup = $supplierItems
            ->groupBy('ItemCode')
            ->map(fn ($items) => $items
                ->map(fn ($supplierItem) => $supplierItem->supplier?->name ?? $supplierItem->SupplierCode)
                ->filter()
                ->unique()
                ->sort()
                ->implode(', ')
            );

        $suppliesTags = $this->suppliesTags($sapItems, $onlyItems);

        $metrics = ['ordered', 'committed', 'received', 'sales', 'wastage', 'interco_in', 'interco_out', 'interco_pending', 'beg_bal', 'actual_mec'];
        $totals = array_fill_keys($metrics, collect());
        // The wastage rows that came from a wasted Sub-Prep or finished good, kept apart so the report can name it.
        $subPrepWastage = collect();

        $prevMonth = Carbon::parse($dateFrom)->subMonth();
        $begMecSchedule = MonthEndSchedule::where('year', $prevMonth->year)
            ->where('month', $prevMonth->month)
            ->first();

        $currMonth = Carbon::parse($dateTo);
        $currMecSchedule = MonthEndSchedule::where('year', $currMonth->year)
            ->where('month', $currMonth->month)
            ->first();

        $unitKey = fn (string $unitColumn) => "UPPER(LTRIM(RTRIM(COALESCE({$unitColumn}, ''))))";
        $unitSum = fn (string $branchColumn, string $itemColumn, string $unitColumn, string $qtyExpression) => [
            "{$branchColumn} as branch_id",
            "{$itemColumn} as item_code",
            DB::raw($unitKey($unitColumn) . ' as unit'),
            DB::raw("SUM({$qtyExpression}) as qty"),
        ];

        // SQL Server limitation: max 2100 parameters. Chunking branches into 1000 to be safe.
        foreach (array_chunk($branchIds, 1000) as $branchChunk) {
            $procurement = fn (string $branchColumn = 'so.store_branch_id') => DB::table('store_order_items as soi')
                ->join('store_orders as so', 'soi.store_order_id', '=', 'so.id')
                ->tap($onlyItems('soi.item_code'))
                ->whereIn($branchColumn, $branchChunk)
                ->whereBetween('so.order_date', [$dateFrom, $dateTo])
                ->groupBy($branchColumn, 'soi.item_code', DB::raw($unitKey('soi.uom')));

            // 1. Ordered (Regular Procurement)
            $totals['ordered'] = $totals['ordered']->merge($procurement()
                ->whereNull('so.interco_number')
                ->select($unitSum('so.store_branch_id', 'soi.item_code', 'soi.uom', 'COALESCE(soi.quantity_approved, 0)'))
                ->get());

            // 1.5 Committed (Regular Procurement)
            $totals['committed'] = $totals['committed']->merge($procurement()
                ->whereNull('so.interco_number')
                // Auto-committed orders can have no committer. Use the same
                // eligible statuses as receiving, while retaining explicit line commitments.
                ->where(function ($query) {
                    $query->whereNotNull('soi.committed_by')
                        ->orWhereIn('so.order_status', \App\Http\Services\OrderReceivingService::RECEIVING_STATUSES);
                })
                ->select($unitSum('so.store_branch_id', 'soi.item_code', 'soi.uom', 'COALESCE(soi.quantity_commited, 0)'))
                ->get());

            // 1.6 Received (Regular Procurement) and 4. Interco Inbound (received by this store)
            foreach (['received' => 'whereNull', 'interco_in' => 'whereNotNull'] as $metric => $intercoClause) {
                $totals[$metric] = $totals[$metric]->merge($procurement()
                    ->join('ordered_item_receive_dates as oird', 'oird.store_order_item_id', '=', 'soi.id')
                    ->{$intercoClause}('so.interco_number')
                    ->where('oird.status', 'approved')
                    ->select($unitSum('so.store_branch_id', 'soi.item_code', 'soi.uom', 'COALESCE(oird.quantity_received, 0)'))
                    ->get());
            }

            // 5. Interco Outbound: what left this store, which is what the receiving store
            // posted (received as sent, or confirmed by this store), never the quantity asked for.
            $totals['interco_out'] = $totals['interco_out']->merge($procurement('so.sending_store_branch_id')
                ->join('ordered_item_receive_dates as oird', 'oird.store_order_item_id', '=', 'soi.id')
                ->whereNotNull('so.interco_number')
                ->where('oird.status', 'approved')
                ->select($unitSum('so.sending_store_branch_id', 'soi.item_code', 'soi.uom', 'COALESCE(oird.quantity_received, 0)'))
                ->get());

            // 5.5 Pending Interco: lines of approved transfers not in stock yet (a line is posted
            // whole), + coming in at what this store recorded (the quantity sent until it records
            // one), - going out at the quantity sent. It is in no balance: it explains a Variance.
            $pendingLine = fn ($query) => $query
                ->whereNotNull('so.interco_number')
                ->whereIn('so.interco_status', self::PENDING_INTERCO_STATUSES)
                ->whereNotExists(fn ($posted) => $posted->select(DB::raw(1))
                    ->from('ordered_item_receive_dates as posted')
                    ->whereColumn('posted.store_order_item_id', 'soi.id')
                    ->where('posted.status', 'approved'));

            $totals['interco_pending'] = $totals['interco_pending']
                ->merge($procurement()
                    ->tap($pendingLine)
                    ->join('ordered_item_receive_dates as oird', 'oird.store_order_item_id', '=', 'soi.id')
                    ->select($unitSum('so.store_branch_id', 'soi.item_code', 'soi.uom', 'COALESCE(oird.quantity_received, 0)'))
                    ->get())
                ->merge($procurement()
                    ->tap($pendingLine)
                    ->whereNotExists(fn ($rows) => $rows->select(DB::raw(1))
                        ->from('ordered_item_receive_dates as opened')
                        ->whereColumn('opened.store_order_item_id', 'soi.id'))
                    ->select($unitSum('so.store_branch_id', 'soi.item_code', 'soi.uom', 'COALESCE(soi.quantity_commited, 0)'))
                    ->get())
                ->merge($procurement('so.sending_store_branch_id')
                    ->tap($pendingLine)
                    ->select($unitSum('so.sending_store_branch_id', 'soi.item_code', 'soi.uom', '-COALESCE(soi.quantity_commited, 0)'))
                    ->get());

            // 2. Sales (dated by the POS sales date, not the import timestamp): what each sale
            // used, frozen when it was posted, so a BOM changed later moves no past figure.
            // A line that came through a Sub-Prep keeps its name, for the part the report marks.
            $totals['sales'] = $totals['sales']->merge(self::frozenConsumption(\App\Support\BomConsumptions::SALE)
                ->whereIn('bc.store_branch_id', $branchChunk)
                ->whereBetween('bc.business_date', [$dateFrom, $dateTo])
                ->tap($onlyItems('bc.item_code'))
                ->select(array_merge($unitSum('bc.store_branch_id', 'bc.item_code', 'bc.bom_uom', 'bc.qty'), ['bc.sub_prep_code', 'bc.sub_prep_description']))
                ->groupBy('bc.store_branch_id', 'bc.item_code', DB::raw($unitKey('bc.bom_uom')), 'bc.sub_prep_code', 'bc.sub_prep_description')
                ->get());

            // A sale with no frozen lines (posted before they were kept, not yet frozen by
            // bom:freeze-history) still reads today's BOM, matched within the product's entity.
            $totals['sales'] = $totals['sales']->merge(DB::table('store_transaction_items as sti')
                ->join('store_transactions as st', 'sti.store_transaction_id', '=', 'st.id')
                ->join('pos_masterfiles as pm', 'sti.product_id', '=', 'pm.id')
                ->join('pos_masterfiles_bom as bom', function ($join) {
                    $join->on('pm.POSCode', '=', 'bom.POSCode')
                        ->where(function ($entity) {
                            $entity->whereColumn('pm.entity_id', 'bom.entity_id')
                                ->orWhere(fn ($legacy) => $legacy->whereNull('pm.entity_id')->whereNull('bom.entity_id'));
                        });
                })
                ->whereIn('st.store_branch_id', $branchChunk)
                ->whereBetween('st.order_date', [$dateFrom, $dateTo])
                ->tap(self::notFrozen('st'))
                ->tap($onlyItems('bom.ItemCode'))
                ->select($unitSum('st.store_branch_id', 'bom.ItemCode', 'bom.BOMUOM', 'COALESCE(sti.quantity, 0) * COALESCE(bom.BOMQty, 0)'))
                ->groupBy('st.store_branch_id', 'bom.ItemCode', DB::raw($unitKey('bom.BOMUOM')))
                ->get());

            // 3. Wastage by its Wastage Date, in the unit of the masterfile row it was filed against
            $totals['wastage'] = $totals['wastage']->merge(DB::table('wastages')
                ->join('sap_masterfiles as sap', 'wastages.sap_masterfile_id', '=', 'sap.id')
                ->whereIn('wastages.store_branch_id', $branchChunk)
                ->where('wastages.wastage_status', \App\Enums\WastageStatus::APPROVED_LVL2->value)
                ->tap($onlyItems('sap.ItemCode'))
                ->whereBetween(self::wastageDate('wastages'), [$dateFrom, $dateTo])
                ->select($unitSum('wastages.store_branch_id', 'sap.ItemCode', 'sap.AltUOM', 'COALESCE(wastages.approverlvl2_qty, 0)'))
                ->groupBy('wastages.store_branch_id', 'sap.ItemCode', DB::raw($unitKey('sap.AltUOM')))
                ->get());

            // 3.5 A wasted Sub-Prep or finished good is a POS item with no stock of its own: it is
            // charged to the raw materials on its BOM, the BOM Qty of each per unit wasted, as a
            // sale is. What was wasted is summed per POS item first, so each row can say which one it is.
            $subPrepWasted = DB::table('wastages')
                ->whereNull('sap_masterfile_id')
                ->whereNotNull('pos_masterfile_id')
                ->whereIn('store_branch_id', $branchChunk)
                ->where('wastage_status', \App\Enums\WastageStatus::APPROVED_LVL2->value)
                ->whereBetween(self::wastageDate('wastages'), [$dateFrom, $dateTo])
                ->groupBy('store_branch_id', 'pos_masterfile_id')
                ->select('store_branch_id', 'pos_masterfile_id', DB::raw('SUM(COALESCE(approverlvl2_qty, 0)) as wasted'));

            // What each wasted POS item used: frozen at its approval, or - for a wastage approved
            // before the lines were kept and not yet frozen - its BOM of today.
            $used = self::frozenConsumption(\App\Support\BomConsumptions::WASTAGE)
                ->join('wastages as fw', 'bc.wastage_id', '=', 'fw.id')
                ->whereIn('bc.store_branch_id', $branchChunk)
                ->whereBetween(self::wastageDate('fw'), [$dateFrom, $dateTo])
                ->tap($onlyItems('bc.item_code'))
                ->select(['bc.store_branch_id as branch_id', 'bc.pos_masterfile_id', 'bc.item_code', DB::raw($unitKey('bc.bom_uom') . ' as unit'), 'bc.qty'])
                ->unionAll(DB::table('wastages as uw')
                    ->join('pos_masterfiles as upm', 'uw.pos_masterfile_id', '=', 'upm.id')
                    ->join('pos_masterfiles_bom as bom', function ($join) {
                        $join->on('upm.POSCode', '=', 'bom.POSCode')
                            ->where(function ($entity) {
                                $entity->whereColumn('upm.entity_id', 'bom.entity_id')
                                    ->orWhere(fn ($legacy) => $legacy->whereNull('upm.entity_id')->whereNull('bom.entity_id'));
                            });
                    })
                    ->whereNull('uw.sap_masterfile_id')
                    ->whereIn('uw.store_branch_id', $branchChunk)
                    ->where('uw.wastage_status', \App\Enums\WastageStatus::APPROVED_LVL2->value)
                    ->whereBetween(self::wastageDate('uw'), [$dateFrom, $dateTo])
                    ->tap(self::notFrozen('uw'))
                    ->tap($onlyItems('bom.ItemCode'))
                    ->select(['uw.store_branch_id as branch_id', 'uw.pos_masterfile_id', 'bom.ItemCode as item_code', DB::raw($unitKey('bom.BOMUOM') . ' as unit'),
                        DB::raw('COALESCE(uw.approverlvl2_qty, 0) * COALESCE(bom.BOMQty, 0) as qty')]));

            $subPrepRows = DB::query()->fromSub($used, 'c')
                ->joinSub($subPrepWasted, 'w', fn ($join) => $join->on('w.store_branch_id', '=', 'c.branch_id')->on('w.pos_masterfile_id', '=', 'c.pos_masterfile_id'))
                ->join('pos_masterfiles as pm', 'c.pos_masterfile_id', '=', 'pm.id')
                ->select(['c.branch_id', 'c.item_code', 'c.unit', DB::raw('SUM(c.qty) as qty'),
                    'pm.POSCode as pos_code', 'pm.POSDescription as pos_description', 'pm.UOM as pos_uom', 'pm.Category as pos_category', 'w.wasted'])
                ->groupBy('c.branch_id', 'c.item_code', 'c.unit', 'pm.POSCode', 'pm.POSDescription', 'pm.UOM', 'pm.Category', 'w.wasted')
                ->get();

            $totals['wastage'] = $totals['wastage']->merge($subPrepRows);
            $subPrepWastage = $subPrepWastage->merge($subPrepRows);

            // 6. MEC Beginning Balance and 7. Actual MEC, in the count's own uom
            foreach (['beg_bal' => $begMecSchedule, 'actual_mec' => $currMecSchedule] as $metric => $schedule) {
                if (!$schedule) {
                    continue;
                }

                $countUnit = "NULLIF(meci.uom, ''), sap.AltUOM";
                $totals[$metric] = $totals[$metric]->merge(DB::table('month_end_count_items as meci')
                    ->join('sap_masterfiles as sap', 'meci.sap_masterfile_id', '=', 'sap.id')
                    ->where('meci.month_end_schedule_id', $schedule->id)
                    ->whereIn('meci.branch_id', $branchChunk)
                    // A rejected count was sent back to the store; it is not a count.
                    ->where('meci.status', '!=', 'rejected')
                    ->tap($onlyItems('sap.ItemCode'))
                    ->select($unitSum('meci.branch_id', 'sap.ItemCode', $countUnit, 'COALESCE(meci.total_qty, 0)'))
                    ->groupBy('meci.branch_id', 'sap.ItemCode', DB::raw($unitKey($countUnit)))
                    ->get());
            }
        }

        // Everything filed under a Sub-Prep's own code - a count of the mix, a sale whose BOM
        // named it, wastage against its SAP row - becomes the raw materials it is made of.
        $subPrepParts = collect();
        foreach ($totals as $metric => $rows) {
            $totals[$metric] = $this->breakDownSubPreps($rows, $subPreps, $entityOf, $metric, $subPrepParts);
        }

        $totals = array_map(fn ($rows) => $rows->groupBy(['branch_id', 'item_code']), $totals);
        $subPrepWastage = $subPrepWastage->groupBy(['branch_id', 'item_code']);
        $subPrepParts = $subPrepParts->groupBy(['branch_id', 'item_code', 'metric']);

        // The units belong to the item, whichever branch holds it.
        $units = $itemsByCode->map(fn ($rows) => $this->itemUnits($rows));

        foreach ($branchIds as $branchId) {
            $branchTotals = array_map(fn ($byBranch) => $byBranch->get($branchId, collect()), $totals);

            foreach ($itemsByCode as $itemCode => $rows) {
                // A Sub-Prep is never a row: its quantities are its raw materials'.
                if ($subPreps->isSubPrep($entityOf[$branchId] ?? null, (string) $itemCode)) {
                    continue;
                }

                [$displayUnit, $unitSizes, $blankUnit] = $units[$itemCode];
                $unconverted = [];
                $values = [];
                $procurementSources = [];

                foreach ($metrics as $metric) {
                    $values[$metric] = 0.0;

                    foreach ($branchTotals[$metric]->get($itemCode, []) as $row) {
                        $size = $unitSizes[$row->unit === '' ? $blankUnit : $row->unit] ?? null;

                        if ($size === null) {
                            $unconverted[] = $row->unit === '' ? '(blank)' : $row->unit;
                            continue;
                        }

                        $values[$metric] += (float) $row->qty * $size;

                        if (in_array($metric, ['ordered', 'committed', 'received'], true)) {
                            $sourceKey = $row->unit === '' ? $blankUnit : $row->unit;
                            $sourceLabel = $rows->flatMap(fn ($sapRow) => [$sapRow->AltUOM, $sapRow->BaseUOM])
                                ->first(fn ($label) => strtoupper(trim((string) $label)) === $sourceKey) ?? $sourceKey;
                            $procurementSources[$metric][] = [
                                'quantity' => (float) $row->qty,
                                'uom' => trim((string) $sourceLabel),
                                'conversion_factor' => $size,
                            ];
                        }
                    }

                    $values[$metric] = round($values[$metric], 6);
                }

                // The part of the wastage that came from wasted Sub-Preps and finished goods, per
                // POS item, in the display unit. A unit that does not convert is already under unconverted_units.
                $wastedSubPreps = [];
                foreach ($subPrepWastage->get($branchId, collect())->get($itemCode, []) as $row) {
                    $size = $unitSizes[$row->unit === '' ? $blankUnit : $row->unit] ?? null;

                    if ($size === null) {
                        continue;
                    }

                    $wastedSubPreps[$row->pos_code] ??= [
                        'code' => $row->pos_code,
                        'description' => $row->pos_description,
                        // A finished good with no UOM is wasted by the Order.
                        'uom' => \App\Models\POSMasterfile::wastageUnitOf($row->pos_category, $row->pos_uom),
                        'wasted_qty' => (float) $row->wasted,
                        'quantity' => 0.0,
                        // Sub-Prep or Finished Good: what the report marks the line as.
                        'type' => \App\Models\POSMasterfile::wastageTypeOf($row->pos_category),
                    ];
                    $wastedSubPreps[$row->pos_code]['quantity'] = round($wastedSubPreps[$row->pos_code]['quantity'] + (float) $row->qty * $size, 6);
                }

                // The part of each figure that came through a Sub-Prep's own code (a count of
                // the mix, a sale whose BOM used it), per Sub-Prep, in the display unit.
                $parts = [];
                foreach ($subPrepParts->get($branchId, collect())->get($itemCode, collect()) as $metric => $partRows) {
                    foreach ($partRows as $part) {
                        $size = $unitSizes[$part->unit === '' ? $blankUnit : $part->unit] ?? null;

                        if ($size === null) {
                            continue;
                        }

                        $parts[$metric][$part->code] ??= ['code' => $part->code, 'description' => $part->description, 'quantity' => 0.0];
                        $parts[$metric][$part->code]['quantity'] = round($parts[$metric][$part->code]['quantity'] + (float) $part->qty * $size, 6);
                    }
                }

                $theoretical = $values['beg_bal'] + $values['received'] + $values['interco_in']
                    - $values['sales'] - $values['wastage'] - $values['interco_out'];

                // Supplies are used up without a transaction (gloves, cleaners, tissue), so only
                // the month end count shows how much went: whatever the other movements leave
                // unexplained. Recipe items (cups, lids) are already in Sales, so only the rest
                // counts. A count above the books is a gain, not usage, and stays as a variance.
                $suppliesType = $suppliesTags[$itemCode] ?? null;
                $suppliesCounted = $suppliesType !== null && $branchTotals['actual_mec']->has($itemCode);
                $supplies = $suppliesCounted ? max(0.0, round($theoretical - $values['actual_mec'], 6)) : 0.0;
                $theoretical -= $supplies;

                $movementData[$branchId][] = [
                    'supplier' => ($filters['supplier_code'] ?? null) === 'CPO'
                        ? ($selectedSupplier?->name ?? 'CPO')
                        : $supplierLookup->get($itemCode, ''),
                    'sap_code' => $itemCode,
                    'item_description' => $rows->first()->ItemDescription,
                    'uom' => $displayUnit,
                    'ordered_qty' => $values['ordered'],
                    'committed_qty' => $values['committed'],
                    'received_qty' => $values['received'],
                    'beg_bal_qty' => $values['beg_bal'],
                    'sales_qty' => $values['sales'],
                    'wastage_qty' => $values['wastage'],
                    // Which wasted Sub-Preps and finished goods are in that figure, and how much of it each is.
                    'wastage_sub_preps' => array_values($wastedSubPreps),
                    // The part of a figure that is a Sub-Prep's own quantity broken down: metric
                    // (beg_bal, sales, wastage, actual_mec, ...) => [code, description, quantity].
                    'sub_prep_parts' => array_map('array_values', $parts),
                    'supplies_qty' => $supplies,
                    'supplies_type' => $suppliesType,
                    'supplies_counted' => $suppliesCounted,
                    'interco_in_qty' => $values['interco_in'],
                    'interco_out_qty' => $values['interco_out'],
                    'theoretical_qty' => round($theoretical, 6),
                    'actual_mec' => $values['actual_mec'],
                    // Actual MEC - Theoretical SOH. The + 0.0 turns a rounded -0.0 into 0.
                    'variance_qty' => round($values['actual_mec'] - $theoretical, 6) + 0.0,
                    // Shown beside the Variance it may explain; never part of a balance.
                    'interco_pending_qty' => $values['interco_pending'] + 0.0,
                    'procurement_sources' => $procurementSources,
                    // Quantities in a unit with no conversion to the display unit are left out.
                    'unconverted_units' => array_values(array_unique($unconverted)),
                ];
            }
        }

        return $movementData;
    }

    /**
     * Replaces each row filed under a Sub-Prep's code with the raw materials it is made of
     * (SubPrepBreakdown), and notes every such part, and every frozen sale line that came
     * through a Sub-Prep, in $parts for the report to mark. A unit the Sub-Prep's SAP rows do
     * not convert is left on its raw materials as a unit that does not convert, so it shows
     * under unconverted_units instead of disappearing with the Sub-Prep's row.
     *
     * @param  array<int, int>  $entityOf  branch id => entity id
     */
    private function breakDownSubPreps(\Illuminate\Support\Collection $rows, SubPrepBreakdown $subPreps, array $entityOf, string $metric, \Illuminate\Support\Collection $parts): \Illuminate\Support\Collection
    {
        if ($subPreps->isEmpty()) {
            return $rows;
        }

        $key = fn ($branchId, $itemCode) => (int) $branchId.'|'.strtoupper(trim((string) $itemCode));
        // A count of a mix adds to a raw material only when it was counted itself, as Level 2
        // approval posts it (SubPrepCountStock): an uncounted one's book still holds the mix.
        $counted = in_array($metric, ['beg_bal', 'actual_mec'], true)
            ? $rows->reject(fn ($row) => $subPreps->isSubPrep($entityOf[(int) $row->branch_id] ?? null, (string) $row->item_code))
                ->mapWithKeys(fn ($row) => [$key($row->branch_id, $row->item_code) => true])->all()
            : null;
        $keeps = fn ($row, $itemCode) => $counted === null || isset($counted[$key($row->branch_id, $itemCode)]);

        return $rows->flatMap(function ($row) use ($subPreps, $entityOf, $metric, $parts, $keeps) {
            $entityId = $entityOf[(int) $row->branch_id] ?? null;

            if (! empty($row->sub_prep_code)) {
                $parts->push((object) ['metric' => $metric, 'branch_id' => $row->branch_id, 'item_code' => $row->item_code,
                    'unit' => $row->unit, 'qty' => $row->qty, 'code' => $row->sub_prep_code, 'description' => $row->sub_prep_description]);
            }

            if (! $subPreps->isSubPrep($entityId, (string) $row->item_code)) {
                return [$row];
            }

            $lines = $subPreps->breakDown($entityId, (string) $row->item_code, $row->unit, (float) $row->qty);

            if ($lines === null) {
                $unit = ($row->unit === '' ? '(blank)' : $row->unit) . ' of ' . $row->item_code;

                return array_map(fn ($code) => (object) ['branch_id' => $row->branch_id, 'item_code' => $code, 'unit' => $unit, 'qty' => 0.0],
                    array_values(array_filter($subPreps->ingredientCodes($entityId, [(string) $row->item_code]), fn ($code) => $keeps($row, $code))));
            }

            $lines = array_values(array_filter($lines, fn (array $line) => $keeps($row, $line['item_code'])));

            return array_map(function (array $line) use ($row, $metric, $parts) {
                $broken = (object) ['branch_id' => $row->branch_id, 'item_code' => $line['item_code'],
                    'unit' => strtoupper(trim((string) $line['unit'])), 'qty' => $line['qty']];
                $parts->push((object) ['metric' => $metric, 'branch_id' => $row->branch_id, 'item_code' => $line['item_code'],
                    'unit' => $broken->unit, 'qty' => $line['qty'], 'code' => $line['sub_prep_code'], 'description' => $line['sub_prep_description']]);

                return $broken;
            }, $lines);
        })->values();
    }

    /**
     * The entity of each branch: a Sub-Prep and its BOM belong to one.
     *
     * @param  array<int, int>  $branchIds
     * @return array<int, int> branch id => entity id
     */
    public static function entitiesOf(array $branchIds): array
    {
        $entityOf = [];

        foreach (array_chunk(array_values(array_unique(array_map('intval', $branchIds))), 1000) as $chunk) {
            foreach (DB::table('store_branches')->whereIn('id', $chunk)->whereNotNull('entity_id')->pluck('entity_id', 'id') as $branchId => $entityId) {
                $entityOf[(int) $branchId] = (int) $entityId;
            }
        }

        return $entityOf;
    }

    /**
     * The frozen ingredient lines of sales or POS item (Sub-Prep, finished good) wastage that still count: a sales
     * correction marks the lines it replaced superseded instead of removing them.
     * InventoryMovementDetailService reads the same lines, so the popup adds up to the figure.
     */
    public static function frozenConsumption(string $sourceType): \Illuminate\Database\Query\Builder
    {
        return DB::table('bom_consumptions as bc')
            ->where('bc.source_type', $sourceType)
            ->whereNull('bc.superseded_at');
    }

    /**
     * The date a wastage counts under: its Wastage Date, the day it happened as the store entered it. A
     * record from before that date was asked for (2026-09-15) has none and keeps the day it was encoded.
     * Never date one by created_at (stores encode late: a November wastage encoded in December was in no
     * November report until 2026-12-21), nor by its frozen lines' business_date, which older lines took
     * from created_at.
     */
    public static function wastageDate(string $table): \Illuminate\Contracts\Database\Query\Expression
    {
        return DB::raw("COALESCE({$table}.wastage_date, CONVERT(date, {$table}.created_at))");
    }

    /**
     * Narrows a query of sales (store_transactions) or POS item wastages to those not frozen yet,
     * which still read today's BOM. A frozen one is read from its lines alone, even with none.
     */
    public static function notFrozen(string $table): \Closure
    {
        return fn ($query) => $query->whereNull("{$table}.bom_frozen_at");
    }

    /**
     * Supplies items and the tag that makes them so: an OPERATING / CLEANING SUPPLIES
     * SAP Item Type, else a "Supplies" Supplier Items category.
     *
     * @param  \Closure  $onlyItems  column => the query narrowing to the report's items, as movementDataForBranches() builds it
     * @return array<string, string> ItemCode => tag label
     */
    private function suppliesTags($sapItems, \Closure $onlyItems): array
    {
        $entityIds = collect($sapItems)->pluck('entity_id')->filter()->unique()->values()->all();
        $tags = [];

        $byCategory = SupplierItems::query()
            ->tap($onlyItems('ItemCode'))
            ->whereRaw('UPPER(LTRIM(RTRIM(category))) = ?', [self::SUPPLIES_CATEGORY])
            ->distinct()
            ->pluck('ItemCode');

        foreach ($byCategory as $itemCode) {
            $tags[$itemCode] = 'Supplies';
        }

        // The Item Type belongs to the ItemCode per entity (sap_item_type_assignments).
        $byType = DB::table('sap_item_type_assignments as sita')
            ->join('sap_item_types as sit', 'sit.id', '=', 'sita.sap_item_type_id')
            ->tap($onlyItems('sita.item_code'))
            ->when($entityIds, fn ($q) => $q->whereIn('sita.entity_id', $entityIds))
            ->whereIn(DB::raw('UPPER(LTRIM(RTRIM(sit.name)))'), self::SUPPLIES_ITEM_TYPES)
            ->get(['sita.item_code', 'sit.name']);

        foreach ($byType as $row) {
            $tags[$row->item_code] = ucwords(strtolower(trim($row->name)));
        }

        return $tags;
    }

    /**
     * How one item's quantities are converted for the report: the unit shown, how many of it
     * each of its units holds, and the unit a line with no unit is taken to be in (the stock
     * unit, when the item has only one). InventoryMovementDetailService converts with the same.
     *
     * @param  \Illuminate\Support\Collection  $rows  the item's sap_masterfiles rows
     * @return array{0: string, 1: array<string, float>, 2: string}
     */
    public function itemUnits($rows): array
    {
        [$displayUnit, $unitSizes] = $this->resolveUnits($rows);
        $stockUnits = collect($rows)->filter(fn ($row) => strcasecmp(trim((string) $row->AltUOM), trim((string) $row->BaseUOM)) === 0)
            ->map(fn ($row) => strtoupper(trim((string) $row->BaseUOM)))
            ->unique();

        return [$displayUnit, $unitSizes, $stockUnits->count() === 1 ? $stockUnits->first() : ''];
    }

    /**
     * The item's SAP base unit - the unit its conversion rows point at - and how many of it
     * each unit of its stock holds. Usually the unit stock is kept in, but TC states a pack
     * only as a conversion (100 Pc = 1 Pack beside Pc/Pc), and the report shows Pack.
     *
     * @return array{0: string, 1: array<string, float>} display unit, and size per UPPER unit
     */
    private function resolveUnits($rows): array
    {
        $stockUnit = \App\Support\ItemStockUnit::fromRows(collect($rows));

        return [$stockUnit->sapBaseUnit(), $stockUnit->sapBaseFactors()];
    }
}
