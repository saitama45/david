<?php

namespace App\Http\Services;

use App\Models\AdoptionRateTrackingRemark;
use App\Models\DTSDeliverySchedule;
use App\Models\OrdersCutoff;
use App\Models\StoreBranch;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Models\StoreTransaction;
use App\Models\Supplier;
use App\Models\SupplierItems;
use App\Models\User;
use App\Models\Wastage;
use App\Support\CommitOrderLine;
use App\Support\EntityContext;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdoptionRateTrackingService
{
    /**
     * How many parents one eager-load statement may cover.
     *
     * Eloquent eager-loads a relation with a single `where in (...)` over every
     * parent key, and SQL Server caps how many expressions one statement may
     * carry. A whole-range, all-stores report pull reaches tens of thousands of
     * order items, which fails the query outright with "An expression services
     * limit has been reached", so relations on those pulls are loaded in
     * bounded batches instead. Kept under the 2,100 bound parameters SQL Server
     * accepts for a statement, which is the tighter of the two ceilings and the
     * one that applies to string keys.
     */
    private const EAGER_LOAD_CHUNK = 1000;

    /** Orders per order-line query in attachOrderItems(). */
    private const ORDER_LINE_CHUNK = 200;

    /**
     * The only store_order_items columns these reports read.
     *
     * Naming them keeps the wide ones - uom_change_history, remarks, the cost
     * and quantity columns - off the wire. At roughly 63 items per order this
     * pull is the largest single transfer behind the Adoption and Success Rate
     * tabs. `id`, `store_order_id` and `entity_id` are structural: the relation
     * and the entity scope need them.
     */
    private const ORDER_ITEM_COLUMNS = [
        'id',
        'store_order_id',
        'entity_id',
        'item_code',
        'uom',
        'committed_date',
        'sap_masterfile_id',
    ];

    /**
     * The only wastages columns the wastage dataset reads. A whole model per
     * wastage line was the largest single peak behind the Overall tab.
     */
    private const WASTAGE_COLUMNS = [
        'id',
        'entity_id',
        'store_branch_id',
        'wastage_no',
        'wastage_status',
        'wastage_date',
        'created_at',
        'approved_level1_date',
        'approved_level2_date',
    ];

    /**
     * What the memoised indicator datasets keep of each row: its store, its date
     * and its Yes/No verdicts. The Overall tab and the Success Rate tab
     * (SuccessRateService::TRANSACTION_SOURCES) read nothing else, and the five
     * full row sets held together are what filled production's 128MB limit.
     */
    private const INDICATOR_ROW_FIELDS = [
        'order' => ['store_branch_id', 'david_delivery_date', 'plotted'],
        'commit' => ['store_branch_id', 'delivery_date', 'fg_on_time', 'traded_on_time'],
        'receiving' => ['store_branch_id', 'sap_dr_date', 'on_time'],
        'sales_upload' => ['store_branch_id', 'date_of_sales', 'sales_report_uploaded_on_time'],
        'wastage' => ['store_branch_id', 'date_of_wastage', 'wastage_report_uploaded'],
    ];

    private array $guidanceCutoffs = [];

    /**
     * The ordering cutoffs, memoised by template. There are only a handful of
     * rows but they are consulted once per order and once per guidance
     * deadline, which over a full report range is hundreds of identical
     * round-trips - by far the largest cost in building the ordering dataset.
     */
    private array $orderingCutoffs = [];

    /** Per-request memo of the five indicator datasets, keyed by range + stores. */
    private array $indicatorDatasets = [];

    /** Per-request memo of liveFromByStore(), keyed by the store set. */
    private array $liveFromByStores = [];

    /**
     * The day each store counts as live from: the Monday of its go-live week,
     * exactly as the Go-Live Stores tab counts it. A store with no entry has
     * not gone live.
     *
     * @return array<int, string> store id => Y-m-d
     */
    private function liveFromByStore(array $storeIds): array
    {
        return $this->liveFromByStores[md5(json_encode($storeIds))] ??= array_map(
            fn (string $date) => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString(),
            app(GoLiveStoresService::class)->goLiveDates($storeIds)
        );
    }

    /**
     * Adoption is only measured for stores that have gone live. A row for a
     * store that was not live yet on the row's date is left out of the dataset,
     * so it neither counts toward any rate nor as a Success Rate transaction.
     *
     * My Actions passes `include_not_live` to keep every row: a store that is
     * not live still has work it must be reminded of.
     */
    private function liveRows(Collection $rows, string $dateField, array $storeIds, array $filters): Collection
    {
        if (!empty($filters['include_not_live'])) {
            return $rows;
        }

        return $this->rowsLiveOn($rows, $dateField, $this->liveFromByStore($storeIds));
    }

    /** @param  array<int, string>  $liveFrom  store id => Y-m-d */
    private function rowsLiveOn(Collection $rows, string $dateField, array $liveFrom): Collection
    {
        return $rows
            ->filter(function (array $row) use ($dateField, $liveFrom) {
                $from = $liveFrom[(int) ($row['store_branch_id'] ?? 0)] ?? null;

                return $from !== null && ($row[$dateField] ?? '') >= $from;
            })
            ->values();
    }

    public function pendingCommitKeys(Collection $orders): array
    {
        $this->chunkedLoad($orders, [
            'store_order_items' => fn ($query) => $query->select(self::ORDER_ITEM_COLUMNS),
        ], true);
        $map = $this->categoryMapForOrders($orders, true);
        $fallback = $map->values()->keyBy(fn ($item) => strtoupper(trim($item->SupplierCode)) . '|' . strtoupper(trim($item->ItemCode)));
        // Load the SAP masterfile only for the lines that actually consult it.
        // Only uncommitted lines the supplier-item maps cannot categorise reach
        // that fallback, so eager-loading a masterfile per order line - the
        // whole pull, committed lines included - spends most of the request's
        // memory on models nothing reads.
        $sapCategories = $this->sapCategoriesForItems($this->itemsNeedingSapCategory($orders, $map, $fallback));
        $result = [];
        foreach ($orders as $order) {
            $template = $this->templateForOrder($order);
            if ($this->isAutomatedCommitOrder($order, $template)) continue;
            foreach ($order->store_order_items as $item) {
                if (!empty($item->committed_date)) continue;
                $category = $this->supplierItemCategory($map, $fallback, $order, $item);
                $category = $category ?: ($sapCategories[(int) $item->id] ?? null);
                $type = $this->categoryType($category);
                if ($type === 'fg' && $this->displayTemplate($template) !== 'PUL-O') $result[$order->id][] = 'fg_commit';
                if ($type !== 'fg') $result[$order->id][] = 'other_commit';
            }
        }
        return array_map(fn ($keys) => array_values(array_unique($keys)), $result);
    }

    /**
     * An order line's category from the supplier-item maps, before the SAP
     * masterfile fallback. An empty result means the maps could not place it.
     */
    private function supplierItemCategory(Collection $map, Collection $fallback, StoreOrder $order, $item): ?string
    {
        $supplierCode = $order->supplier?->supplier_code;
        $category = $map->get($this->categoryKey($item->item_code, $item->uom, $supplierCode))?->category;

        return $category ?: $fallback->get(strtoupper(trim((string) $supplierCode)) . '|' . strtoupper(trim((string) $item->item_code)))?->category;
    }

    /**
     * SAP masterfile category per order line, for the lines that need it.
     *
     * Resolving it goes through the model's accessor, which picks between
     * duplicate masterfile rows, so these lines are hydrated as models. That is
     * affordable precisely because the set is small - the whole point of
     * `itemsNeedingSapCategory()` is that most lines never reach this fallback.
     *
     * @return array<int, string|null> store_order_item_id => category
     */
    private function sapCategoriesForItems(Collection $items): array
    {
        $categories = [];

        $items->pluck('id')
            ->chunk(self::EAGER_LOAD_CHUNK)
            ->each(function (Collection $chunk) use (&$categories) {
                $models = StoreOrderItem::whereIn('id', $chunk->all())->get();
                $this->chunkedLoad($models, ['sapMasterfile'], true);

                $models->each(function (StoreOrderItem $item) use (&$categories) {
                    $categories[(int) $item->id] = $item->sapMasterfile?->Category;
                });
            });

        return $categories;
    }

    /** The uncommitted lines the supplier-item maps could not categorise. */
    private function itemsNeedingSapCategory(Collection $orders, Collection $map, Collection $fallback): Collection
    {
        $items = collect();

        foreach ($orders as $order) {
            if ($this->isAutomatedCommitOrder($order, $this->templateForOrder($order))) continue;
            foreach ($order->store_order_items as $item) {
                if (!empty($item->committed_date)) continue;
                // Falsy, not null: the caller falls back with `?:`, so an empty
                // category has to count as unplaced here too or the line would
                // reach an unloaded relation and lazy-load one row at a time.
                if (!$this->supplierItemCategory($map, $fallback, $order, $item)) $items->push($item);
            }
        }

        return $items;
    }

    private function guidanceOrderingDeadline(string $template, Carbon $deliveryDate): ?string
    {
        $key = $template . ':' . $deliveryDate->toDateString();
        if (array_key_exists($key, $this->guidanceCutoffs)) return $this->guidanceCutoffs[$key];
        $cutoff = $this->cutoffForTemplate($template);
        $deadlines = collect();
        if ($cutoff) {
            for ($week = 0; $week < 5; $week++) {
                $base = $deliveryDate->copy()->subWeeks($week);
                foreach ([1, 2] as $number) {
                    $candidate = $this->cutoffDate($base, $cutoff->{'cutoff_' . $number . '_day'}, $cutoff->{'cutoff_' . $number . '_time'});
                    if ($candidate && in_array($deliveryDate->toDateString(), $this->availableDatesAt($cutoff, $template, $candidate->copy()->subSecond()), true)) $deadlines->push($candidate);
                }
            }
        }
        return $this->guidanceCutoffs[$key] = $deadlines->sort()->last()?->format('Y-m-d H:i:s');
    }

    private function guidanceSalesDeadline(Carbon $salesDate): string
    {
        $deadline = $salesDate->copy();
        if ($deadline->isWeekend()) {
            while ($deadline->isWeekend()) $deadline->addDay();
        } else {
            do { $deadline->addDay(); } while ($deadline->isWeekend());
        }
        return $deadline->endOfDay()->format('Y-m-d H:i:s');
    }
    public const TAB_ORDERING_TIMELINESS = 'ordering_timeliness';
    public const TAB_COMMIT_ORDER_TIMELINESS = 'commit_order_timeliness';
    public const TAB_DELIVERY_LOGGING_TIMELINESS = 'delivery_logging_timeliness';
    public const TAB_SALES_UPLOAD_TIMELINESS = 'sales_upload_timeliness';
    public const TAB_WASTAGE_UPLOAD_TIMELINESS = 'wastage_upload_timeliness';
    public const TAB_OVERALL_ADOPTION_RATE = 'overall_adoption_rate';

    private const SPECIAL_WEEK_OFFSET_TEMPLATES = ['PUL-O', 'CPO', 'FRUITS AND VEGETABLES'];
    private const CPO_ORDER_TEMPLATE = 'CPO';
    private const AUTOMATED_COMMIT_SUPPLIER = 'DROPS';
    private const FRUITS_AND_VEGETABLES_TEMPLATE = 'FRUITS AND VEGETABLES';

    /**
     * DROPS is the umbrella supplier/parent category for the dropshipped
     * templates. Ice Cream and Salmon carry their own delivery-schedule
     * variants, so a schedule still filed under the bare "DROPS" variant is
     * really the store's F&V schedule. Reporting it as its own template both
     * duplicated F&V data and hid every DROPS-scheduled store from the F&V
     * filter (only the handful of stores with an explicit F&V variant showed
     * up), so the report folds DROPS into F&V everywhere.
     */
    private const DROPS_UMBRELLA_TEMPLATE = 'DROPS';

    /**
     * Templates that require an order on every applicable delivery date. A
     * missing order on one of their scheduled dates is a missed order ("No"),
     * not an unscheduled date ("No order"). Anything outside this list (Ice
     * Cream, CPO) keeps "No order", which correctly reads as "no delivery was
     * expected". GSI templates are matched by prefix.
     */
    private const ORDER_REQUIRED_TEMPLATES = ['PUL-O', self::FRUITS_AND_VEGETABLES_TEMPLATE];
    private const ORDER_REQUIRED_TEMPLATE_PREFIX = 'GSI';
    private const SALES_UPLOAD_REMARK_TEMPLATE = 'SALES_UPLOAD';

    /**
     * Status shown for a late item whose business-rule excuse was approved.
     * Not Yes and not No, so every Yes/No adoption denominator skips it.
     */
    public const EXCUSED = 'Excused';
    private const WASTAGE_UPLOAD_REMARK_PREFIX = 'WASTAGE_UPLOAD:';
    private const ENABLED_TABS = [
        self::TAB_ORDERING_TIMELINESS,
        self::TAB_COMMIT_ORDER_TIMELINESS,
        self::TAB_DELIVERY_LOGGING_TIMELINESS,
        self::TAB_SALES_UPLOAD_TIMELINESS,
        self::TAB_WASTAGE_UPLOAD_TIMELINESS,
        self::TAB_OVERALL_ADOPTION_RATE,
    ];

    public function getReportData(array $filters, User $user, bool $paginate = true): array
    {
        $tab = $this->resolveTab($filters);

        return match ($tab) {
            self::TAB_COMMIT_ORDER_TIMELINESS => $this->getCommitOrderTimelinessData($filters, $user, $paginate),
            self::TAB_DELIVERY_LOGGING_TIMELINESS => $this->getDeliveryLoggingTimelinessData($filters, $user, $paginate),
            self::TAB_SALES_UPLOAD_TIMELINESS => $this->getSalesUploadTimelinessData($filters, $user, $paginate),
            self::TAB_WASTAGE_UPLOAD_TIMELINESS => $this->getWastageUploadTimelinessData($filters, $user, $paginate),
            self::TAB_OVERALL_ADOPTION_RATE => $this->getOverallAdoptionRateData($filters, $user, $paginate),
            default => $this->getOrderingTimelinessData($filters, $user, $paginate),
        };
    }

    public function getOrderingTimelinessData(array $filters, User $user, bool $paginate = true): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);
        $templates = $this->resolveTemplates($filters);

        $schedules = $this->getSchedules($dateFrom, $dateTo, $storeIds, $templates);
        $orders = $this->getOrders($dateFrom, $dateTo, $storeIds, $templates);
        $remarks = $this->getRemarks(self::TAB_ORDERING_TIMELINESS, $dateFrom, $dateTo, $storeIds, $templates);

        $rows = $this->buildRows($schedules, $orders, $remarks, $dateFrom, $dateTo);
        $rows = $this->liveRows($rows, 'david_delivery_date', $storeIds, $filters);
        $rows = $this->filterRows($rows, $filters['search'] ?? null);

        $totals = [
            'scheduled' => $rows->count(),
            'yes' => $rows->where('plotted', 'Yes')->count(),
            'no' => $rows->where('plotted', 'No')->count(),
            'no_order' => $rows->where('plotted', 'No order')->count(),
        ];
        $orderDenominator = $totals['yes'] + $totals['no'];
        $totals['adoption_rate'] = $orderDenominator > 0
            ? round(($totals['yes'] / $orderDenominator) * 100, 2)
            : null;

        return [
            'workflow_metrics' => app(WorkflowGuidanceService::class)->reportMetrics(self::TAB_ORDERING_TIMELINESS, $rows),
            'rows' => $paginate ? $this->paginateRows($rows, (int) ($filters['per_page'] ?? 50)) : $rows->values(),
            'totals' => $totals,
            'filters' => $this->responseFilters($dateFrom, $dateTo, $storeIds, $templates, $filters, self::TAB_ORDERING_TIMELINESS),
        ];
    }

    /**
     * @param  bool  $withLines  false leaves the order lines unread, for a caller
     *                           that only wants the statuses: those depend on the
     *                           template alone (commitStatus()). The commit dates
     *                           and pending keys of such rows are not real.
     */
    public function getCommitOrderTimelinessData(array $filters, User $user, bool $paginate = true, bool $withLines = true): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);
        $templates = $this->resolveTemplates($filters);

        $orders = $this->getCommitOrders($dateFrom, $dateTo, $storeIds, $templates, $withLines);
        $remarks = $this->getRemarks(self::TAB_COMMIT_ORDER_TIMELINESS, $dateFrom, $dateTo, $storeIds, $templates);

        $rows = $this->buildCommitRows($orders, $remarks);
        $rows = $this->liveRows($rows, 'delivery_date', $storeIds, $filters);
        $rows = $this->filterCommitRows($rows, $filters['search'] ?? null);

        $fgYes = $rows->where('fg_on_time', 'Yes')->count();
        $tradedYes = $rows->where('traded_on_time', 'Yes')->count();
        $fgNo = $rows->where('fg_on_time', 'No')->count();
        $tradedNo = $rows->where('traded_on_time', 'No')->count();

        $totals = [
            'orders' => $rows->count(),
            'fg_yes' => $fgYes,
            'fg_no' => $fgNo,
            'fg_na' => $rows->where('fg_on_time', 'NA')->count(),
            'fg_adoption_rate' => $this->statusAdoptionRateByStore($rows, 'fg_on_time'),
            'traded_yes' => $tradedYes,
            'traded_no' => $tradedNo,
            'traded_na' => $rows->where('traded_on_time', 'NA')->count(),
            'traded_adoption_rate' => $this->statusAdoptionRateByStore($rows, 'traded_on_time'),
            'combined_yes' => $fgYes + $tradedYes,
            'combined_no' => $fgNo + $tradedNo,
            'combined_adoption_rate' => $this->commitAdoptionRateByStore($rows),
        ];

        return [
            'workflow_metrics' => app(WorkflowGuidanceService::class)->reportMetrics(self::TAB_COMMIT_ORDER_TIMELINESS, $rows),
            'rows' => $paginate ? $this->paginateRows($rows, (int) ($filters['per_page'] ?? 50)) : $rows->values(),
            'totals' => $totals,
            'filters' => $this->responseFilters($dateFrom, $dateTo, $storeIds, $templates, $filters, self::TAB_COMMIT_ORDER_TIMELINESS),
        ];
    }

    public function getDeliveryLoggingTimelinessData(array $filters, User $user, bool $paginate = true): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);
        $templates = $this->resolveTemplates($filters);

        $orders = $this->getDeliveryLoggingOrders($dateFrom, $dateTo, $storeIds, $templates);
        $remarks = $this->getRemarks(self::TAB_DELIVERY_LOGGING_TIMELINESS, $dateFrom, $dateTo, $storeIds, $templates);

        $loggingDates = $this->approvedLoggingDatesByOrder($orders);

        $rows = $this->buildDeliveryLoggingRows($orders, $remarks, $loggingDates);
        $rows = $this->liveRows($rows, 'sap_dr_date', $storeIds, $filters);
        $rows = $this->applyExcuses($rows, 'receiving.late_logging', 'on_time');
        $rows = $this->filterDeliveryLoggingRows($rows, $filters['search'] ?? null);

        $totals = [
            'deliveries' => $rows->count(),
            'yes' => $rows->where('on_time', 'Yes')->count(),
            'no' => $rows->where('on_time', 'No')->count(),
            'na' => $rows->where('on_time', 'NA')->count(),
            'excused' => $rows->where('on_time', self::EXCUSED)->count(),
        ];
        $totals['adoption_rate'] = $this->deliveryLoggingAdoptionRate($rows);

        return [
            'workflow_metrics' => app(WorkflowGuidanceService::class)->reportMetrics(self::TAB_DELIVERY_LOGGING_TIMELINESS, $rows),
            'rows' => $paginate ? $this->paginateRows($rows, (int) ($filters['per_page'] ?? 50)) : $rows->values(),
            'totals' => $totals,
            'filters' => $this->responseFilters($dateFrom, $dateTo, $storeIds, $templates, $filters, self::TAB_DELIVERY_LOGGING_TIMELINESS),
        ];
    }

    public function getSalesUploadTimelinessData(array $filters, User $user, bool $paginate = true): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);

        $stores = StoreBranch::whereIn('id', $storeIds)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $uploads = $this->getSalesUploads($dateFrom, $dateTo, $storeIds);
        $remarks = $this->getRemarks(
            self::TAB_SALES_UPLOAD_TIMELINESS,
            $dateFrom,
            $dateTo,
            $storeIds,
            [self::SALES_UPLOAD_REMARK_TEMPLATE]
        );

        $rows = $this->buildSalesUploadRows($stores, $uploads, $remarks, $dateFrom, $dateTo, $this->liveFromByStore($storeIds));
        $rows = $this->liveRows($rows, 'date_of_sales', $storeIds, $filters);
        $rows = $this->applyExcuses($rows, 'sales.late_upload', 'sales_report_uploaded_on_time');
        $rows = $this->filterSalesUploadRows($rows, $filters['search'] ?? null);

        $totals = [
            'days' => $rows->count(),
            'yes' => $rows->where('sales_report_uploaded_on_time', 'Yes')->count(),
            'no' => $rows->where('sales_report_uploaded_on_time', 'No')->count(),
            'excused' => $rows->where('sales_report_uploaded_on_time', self::EXCUSED)->count(),
        ];
        // Excused days leave the denominator, like NA elsewhere.
        $totals['adoption_rate'] = ($totals['yes'] + $totals['no']) > 0
            ? round(($totals['yes'] / ($totals['yes'] + $totals['no'])) * 100, 2)
            : null;

        return [
            'workflow_metrics' => app(WorkflowGuidanceService::class)->reportMetrics(self::TAB_SALES_UPLOAD_TIMELINESS, $rows),
            'rows' => $paginate ? $this->paginateRows($rows, (int) ($filters['per_page'] ?? 50)) : $rows->values(),
            'totals' => $totals,
            'filters' => $this->responseFilters($dateFrom, $dateTo, $storeIds, [], $filters, self::TAB_SALES_UPLOAD_TIMELINESS),
        ];
    }

    public function getWastageUploadTimelinessData(array $filters, User $user, bool $paginate = true): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);

        $wastages = $this->getWastageUploads($dateFrom, $dateTo, $storeIds);
        $remarks = $this->getWastageUploadRemarks($dateFrom, $dateTo, $storeIds);

        $rows = $this->buildWastageUploadRows($wastages, $remarks);
        $rows = $this->liveRows($rows, 'date_of_wastage', $storeIds, $filters);
        $rows = $this->applyExcuses($rows, 'wastage.late_upload', 'wastage_report_uploaded');
        $rows = $this->filterWastageUploadRows($rows, $filters['search'] ?? null);

        $totals = [
            'rows' => $rows->count(),
            'upload_yes' => $rows->where('wastage_report_uploaded', 'Yes')->count(),
            'upload_no' => $rows->where('wastage_report_uploaded', 'No')->count(),
            'upload_excused' => $rows->where('wastage_report_uploaded', self::EXCUSED)->count(),
            'approval_yes' => $rows->where('wastage_report_approved', 'Yes')->count(),
            'approval_no' => $rows->where('wastage_report_approved', 'No')->count(),
        ];
        // Excused uploads leave the denominator, like NA elsewhere.
        $totals['upload_adoption_rate'] = ($totals['upload_yes'] + $totals['upload_no']) > 0
            ? round(($totals['upload_yes'] / ($totals['upload_yes'] + $totals['upload_no'])) * 100, 2)
            : null;
        $totals['approval_adoption_rate'] = $totals['rows'] > 0
            ? round(($totals['approval_yes'] / $totals['rows']) * 100, 2)
            : null;

        return [
            'workflow_metrics' => app(WorkflowGuidanceService::class)->reportMetrics(self::TAB_WASTAGE_UPLOAD_TIMELINESS, $rows),
            'rows' => $paginate ? $this->paginateRows($rows, (int) ($filters['per_page'] ?? 50)) : $rows->values(),
            'totals' => $totals,
            'filters' => $this->responseFilters($dateFrom, $dateTo, $storeIds, [], $filters, self::TAB_WASTAGE_UPLOAD_TIMELINESS),
        ];
    }

    /**
     * The five indicator datasets the Overall tab is built from, unpaginated and
     * unfiltered by template or search.
     *
     * Memoised for the lifetime of this instance because building them fans out
     * across every order, sales upload and wastage row in the range - the most
     * expensive work in this service. The Success Rate tab reads the same five
     * datasets for its transaction volume, so without this a single request
     * would build all of them twice and run long enough to be killed.
     *
     * Each dataset keeps its totals, but its rows carry only
     * INDICATOR_ROW_FIELDS. A reader needing another field adds it there.
     *
     * @return array<string, array> keyed by indicator: order, commit, receiving,
     *                              sales_upload, wastage
     */
    public function getIndicatorDatasets(array $filters, User $user): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);

        // Only the range and the stores change what these datasets contain;
        // pagination, tab and search never reach them.
        $key = md5(json_encode([$dateFrom->toDateString(), $dateTo->toDateString(), $storeIds]));

        if (isset($this->indicatorDatasets[$key])) {
            return $this->indicatorDatasets[$key];
        }

        $baseFilters = array_merge($filters, [
            'store_ids' => $storeIds,
            'ordering_templates' => [],
            'search' => null,
        ]);

        // Slimmed one by one, so a dataset's full rows are gone before the next
        // one is built.
        return $this->indicatorDatasets[$key] = [
            'order' => $this->indicatorDataset('order', $this->getOrderingTimelinessData($baseFilters, $user, false)),
            'commit' => $this->indicatorDataset('commit', $this->getCommitOrderTimelinessData($baseFilters, $user, false, false)),
            'receiving' => $this->indicatorDataset('receiving', $this->getDeliveryLoggingTimelinessData($baseFilters, $user, false)),
            'sales_upload' => $this->indicatorDataset('sales_upload', $this->getSalesUploadTimelinessData($baseFilters, $user, false)),
            'wastage' => $this->indicatorDataset('wastage', $this->getWastageUploadTimelinessData($baseFilters, $user, false)),
        ];
    }

    /** One indicator's dataset with its rows cut down to INDICATOR_ROW_FIELDS. */
    private function indicatorDataset(string $indicator, array $data): array
    {
        $fields = array_flip(self::INDICATOR_ROW_FIELDS[$indicator]);

        return [
            'rows' => $data['rows']->map(fn (array $row) => array_intersect_key($row, $fields)),
            'totals' => $data['totals'],
        ];
    }

    public function getOverallAdoptionRateData(array $filters, User $user, bool $paginate = true): array
    {
        [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
        $storeIds = $this->resolveStoreIds($filters, $user);

        $weeks = $this->buildWeekBuckets($dateFrom, $dateTo);
        // Only stores that had gone live by the end of the range get a section;
        // a store that is not live has no rows in any indicator dataset.
        $liveFrom = $this->liveFromByStore($storeIds);
        $stores = StoreBranch::whereIn('id', $storeIds)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (StoreBranch $store) => ($liveFrom[(int) $store->id] ?? '9999-12-31') <= $dateTo->toDateString())
            ->values();

        $datasets = $this->getIndicatorDatasets($filters, $user);

        $orderingData = $datasets['order'];
        $commitData = $datasets['commit'];
        $deliveryData = $datasets['receiving'];
        $salesData = $datasets['sales_upload'];
        $wastageData = $datasets['wastage'];

        $orderingRows = $orderingData['rows'];
        $commitRows = $commitData['rows'];
        $deliveryRows = $deliveryData['rows'];
        $salesRows = $salesData['rows'];
        $wastageRows = $wastageData['rows'];
        $indicatorRates = collect([
            ['no' => 1, 'indicator' => 'Order Placement', 'rate' => $orderingData['totals']['adoption_rate']],
            ['no' => 2, 'indicator' => 'Order Commitment', 'rate' => $commitData['totals']['combined_adoption_rate']],
            ['no' => 3, 'indicator' => 'Order Receiving', 'rate' => $deliveryData['totals']['adoption_rate']],
            ['no' => 4, 'indicator' => 'Sales Uploading', 'rate' => $salesData['totals']['adoption_rate']],
            ['no' => 5, 'indicator' => 'Wastage Uploading', 'rate' => $wastageData['totals']['upload_adoption_rate']],
        ]);

        $sections = $stores->map(function (StoreBranch $store) use ($weeks, $orderingRows, $commitRows, $deliveryRows, $salesRows, $wastageRows) {
            $storeId = (int) $store->id;
            $indicators = [
                [
                    'no' => 1,
                    'indicator' => 'Order Placement',
                    'responsible' => 'DSP / Store',
                    'rates' => $this->weeklyRates($weeks, $orderingRows, $storeId, 'david_delivery_date', fn (Collection $rows) => $this->statusRate($rows, 'plotted', ['Yes'], ['Yes', 'No'])),
                    'overall_rate' => $this->statusRate($this->storeRows($orderingRows, $storeId), 'plotted', ['Yes'], ['Yes', 'No']),
                ],
                [
                    'no' => 2,
                    'indicator' => 'Order Commitment',
                    'responsible' => "Customer Service\n(GSI & Pulilan)",
                    'rates' => $this->weeklyRates($weeks, $commitRows, $storeId, 'delivery_date', fn (Collection $rows) => $this->commitOverallRate($rows)),
                    'overall_rate' => $this->commitOverallRate($this->storeRows($commitRows, $storeId)),
                ],
                [
                    'no' => 3,
                    'indicator' => 'Order Receiving',
                    'responsible' => 'Operations',
                    'rates' => $this->weeklyRates($weeks, $deliveryRows, $storeId, 'sap_dr_date', fn (Collection $rows) => $this->statusRate($rows, 'on_time', ['Yes'], ['Yes', 'No'])),
                    'overall_rate' => $this->statusRate($this->storeRows($deliveryRows, $storeId), 'on_time', ['Yes'], ['Yes', 'No']),
                ],
                [
                    'no' => 4,
                    'indicator' => 'Sales Uploading',
                    'responsible' => 'Sales Audit',
                    'rates' => $this->weeklyRates($weeks, $salesRows, $storeId, 'date_of_sales', fn (Collection $rows) => $this->statusRate($rows, 'sales_report_uploaded_on_time', ['Yes'], ['Yes', 'No'])),
                    'overall_rate' => $this->statusRate($this->storeRows($salesRows, $storeId), 'sales_report_uploaded_on_time', ['Yes'], ['Yes', 'No']),
                ],
                [
                    'no' => 5,
                    'indicator' => 'Wastage Uploading',
                    'responsible' => 'Operations',
                    'rates' => $this->weeklyRates($weeks, $wastageRows, $storeId, 'date_of_wastage', fn (Collection $rows) => $this->statusRate($rows, 'wastage_report_uploaded', ['Yes'], ['Yes', 'No'])),
                    'overall_rate' => $this->statusRate($this->storeRows($wastageRows, $storeId), 'wastage_report_uploaded', ['Yes'], ['Yes', 'No']),
                ],
            ];

            $weeklyAverages = collect($weeks)->mapWithKeys(function (array $week) use ($indicators) {
                return [$week['key'] => $this->simpleAverage(collect($indicators)->pluck("rates.{$week['key']}")->all())];
            })->all();

            return [
                'row_key' => 'overall|' . $store->id,
                'store' => $store->name ?: $this->displayStore($store),
                'store_code' => $this->displayStore($store),
                'store_branch_id' => (int) $store->id,
                'weeks' => $weeks,
                'indicators' => $indicators,
                'weekly_averages' => $weeklyAverages,
                'overall_rate' => $this->simpleAverage(collect($indicators)->pluck('overall_rate')->all()),
            ];
        })->values();

        $sections = $this->filterOverallSections($sections, $filters['search'] ?? null);
        if (!empty($filters['search'])) {
            $indicatorRates = $indicatorRates->map(function (array $indicator, int $index) use ($sections) {
                $rates = $sections
                    ->map(fn (array $section) => $section['indicators'][$index]['overall_rate'] ?? null)
                    ->filter(fn ($rate) => $rate !== null)
                    ->values()
                    ->all();

                $indicator['rate'] = $this->simpleAverage($rates);

                return $indicator;
            });
        }
        $visibleOverallRates = $sections
            ->pluck('overall_rate')
            ->filter(fn ($rate) => $rate !== null)
            ->values()
            ->all();

        return [
            'rows' => $paginate ? $this->paginateRows($sections, (int) ($filters['per_page'] ?? 50)) : $sections,
            'totals' => [
                'stores' => $sections->count(),
                'weeks' => count($weeks),
                'overall_rate' => $this->simpleAverage($visibleOverallRates),
                'indicator_rates' => $indicatorRates->values()->all(),
            ],
            'filters' => $this->responseFilters($dateFrom, $dateTo, $storeIds, [], $filters, self::TAB_OVERALL_ADOPTION_RATE),
        ];
    }

    /**
     * Chart-friendly adoption-rate data for the dashboard tab.
     *
     * Reuses the Overall Adoption Rate computation and reshapes it into:
     *  - weeks:     [{ key, label }, ...]
     *  - combined:  one report-tallied selected-range point per indicator + an "Overall" point
     *  - per_store: one series per store (its weekly overall average)
     */
    public function getWeeklyAdoptionTrend(array $filters, User $user): array
    {
        $overall = $this->getOverallAdoptionRateData($filters, $user, false);
        $sections = $overall['rows'];

        if ($sections->isEmpty()) {
            [$dateFrom, $dateTo] = $this->resolveDateRange($filters);
            $weeks = $this->buildWeekBuckets($dateFrom, $dateTo);
        } else {
            $weeks = $sections->first()['weeks'];
        }

        $weekKeys = collect($weeks)->pluck('key');
        $combinedPointCount = max(2, $weekKeys->count());
        $combined = collect($overall['totals']['indicator_rates'])->map(function (array $indicator) use ($combinedPointCount) {
            return [
                'label' => $indicator['indicator'],
                'data' => array_fill(0, $combinedPointCount, $indicator['rate']),
            ];
        })->values();

        $combined->push([
            'label' => 'Overall',
            'data' => array_fill(0, $combinedPointCount, $overall['totals']['overall_rate']),
        ]);

        // Per-indicator weekly movement (averaged across the selected stores) so the
        // Combined view can plot how each indicator actually rose/fell week to week,
        // in addition to the flat selected-range reference line above. Each section's
        // indicators carry per-week rates in the same order as $indicator_rates.
        // Keep the weekly point count aligned with the reference line (which uses
        // max(2, weeks) points) so both series and the chart labels line up even in
        // the degenerate single-week case.
        $padWeekly = function (array $data) use ($combinedPointCount) {
            if (count($data) >= $combinedPointCount) {
                return $data;
            }

            $fill = count($data) > 0 ? end($data) : null;

            return array_pad($data, $combinedPointCount, $fill);
        };

        $combinedWeekly = collect($overall['totals']['indicator_rates'])
            ->map(function (array $indicator, int $index) use ($sections, $weekKeys, $padWeekly) {
                return [
                    'label' => $indicator['indicator'],
                    'data' => $padWeekly($weekKeys->map(function ($weekKey) use ($sections, $index) {
                        $weekRates = $sections
                            ->map(fn (array $section) => $section['indicators'][$index]['rates'][$weekKey] ?? null)
                            ->all();

                        return $this->simpleAverage($weekRates);
                    })->all()),
                ];
            })
            ->values();

        $combinedWeekly->push([
            'label' => 'Overall',
            'data' => $padWeekly($weekKeys->map(function ($weekKey) use ($sections) {
                $weekRates = $sections
                    ->map(fn (array $section) => $section['weekly_averages'][$weekKey] ?? null)
                    ->all();

                return $this->simpleAverage($weekRates);
            })->all()),
        ]);

        $perStore = $sections->map(function (array $section) use ($weekKeys) {
            return [
                'label' => $section['store_code'] ?: $section['store'],
                'data' => $weekKeys->map(fn ($weekKey) => $section['weekly_averages'][$weekKey] ?? null)->all(),
            ];
        })->values();

        return [
            'weeks' => collect($weeks)->map(fn (array $week) => [
                'key' => $week['key'],
                'label' => $week['label'],
            ])->values(),
            'combined' => $combined->values(),
            'combined_weekly' => $combinedWeekly->values(),
            'per_store' => $perStore,
            'meta' => [
                'date_from' => $overall['filters']['date_from'],
                'date_to' => $overall['filters']['date_to'],
                'store_ids' => $overall['filters']['store_ids'],
                'store_count' => $overall['totals']['stores'],
                'overall_rate' => $overall['totals']['overall_rate'],
                'indicator_rates' => $overall['totals']['indicator_rates'],
            ],
        ];
    }

    public function getFilterOptions(User $user): array
    {
        $storeIds = $this->getAccessibleStoreIds($user);

        $stores = StoreBranch::whereIn('id', $storeIds)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'branch_code', 'brand_code']);

        $templates = DTSDeliverySchedule::query()
            ->select('variant')
            ->whereIn('store_branch_id', $storeIds)
            ->distinct()
            ->orderBy('variant')
            ->pluck('variant')
            ->map(fn ($variant) => $this->normalizeTemplate($variant))
            ->unique()
            ->sort()
            ->map(fn ($variant) => ['label' => $this->displayTemplate($variant), 'value' => $variant])
            ->values();

        return [
            'stores' => $stores,
            'assignedStoreIds' => $storeIds,
            'orderingTemplates' => $templates,
        ];
    }

    public function saveRemark(array $data, User $user): AdoptionRateTrackingRemark
    {
        $tabKey = $this->resolveTab(['tab' => $data['tab_key'] ?? self::TAB_ORDERING_TIMELINESS]);

        return AdoptionRateTrackingRemark::updateOrCreate(
            [
                'tab_key' => $tabKey,
                'ordering_template' => $data['ordering_template'],
                'store_branch_id' => $data['store_branch_id'],
                'delivery_date' => Carbon::parse($data['delivery_date'])->toDateString(),
            ],
            [
                'remarks' => $data['remarks'] ?? null,
                'updated_by' => $user->id,
            ]
        );
    }

    public function resolveTab(array $filters): string
    {
        $tab = (string) ($filters['tab'] ?? self::TAB_ORDERING_TIMELINESS);

        return in_array($tab, self::ENABLED_TABS, true) ? $tab : self::TAB_ORDERING_TIMELINESS;
    }

    private function responseFilters(Carbon $dateFrom, Carbon $dateTo, array $storeIds, array $templates, array $filters, string $tab): array
    {
        return [
            'date_from' => $dateFrom->toDateString(),
            'date_to' => $dateTo->toDateString(),
            'store_ids' => $storeIds,
            'ordering_templates' => $templates,
            'search' => $filters['search'] ?? null,
            'per_page' => (int) ($filters['per_page'] ?? 50),
            'tab' => $tab,
        ];
    }

    private function resolveDateRange(array $filters): array
    {
        $dateFrom = !empty($filters['date_from'])
            ? Carbon::parse($filters['date_from'])->startOfDay()
            : Carbon::today()->startOfMonth();
        $dateTo = !empty($filters['date_to'])
            ? Carbon::parse($filters['date_to'])->startOfDay()
            : Carbon::today()->endOfMonth()->startOfDay();

        if ($dateTo->lt($dateFrom)) {
            $dateTo = $dateFrom->copy();
        }

        return [$dateFrom, $dateTo];
    }

    private function resolveStoreIds(array $filters, User $user): array
    {
        $accessible = $this->getAccessibleStoreIds($user);
        $requested = array_values(array_filter((array) ($filters['store_ids'] ?? []), fn ($id) => $id !== 'all'));

        if (empty($requested)) {
            return $accessible;
        }

        return array_values(array_intersect(array_map('intval', $requested), $accessible));
    }

    /**
     * Stores the user may report on. Callers that cache report output must key
     * on this, or a store-assignment change keeps serving the old store set.
     */
    public function accessibleStoreIds(User $user): array
    {
        return $this->getAccessibleStoreIds($user);
    }

    private function getAccessibleStoreIds(User $user): array
    {
        $user->loadMissing(['roles', 'store_branches']);

        if ($user->roles->contains('name', 'admin') && $user->store_branches->isEmpty()) {
            return StoreBranch::where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return StoreBranch::query()
            ->where('is_active', true)
            ->whereIn('id', $user->store_branches->pluck('id'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function resolveTemplates(array $filters): array
    {
        return collect((array) ($filters['ordering_templates'] ?? []))
            ->filter()
            ->map(fn ($template) => $this->normalizeTemplate((string) $template))
            ->unique()
            ->values()
            ->all();
    }

    private function getSchedules(Carbon $dateFrom, Carbon $dateTo, array $storeIds, array $templates): EloquentCollection
    {
        $variants = $this->scheduleVariantsForTemplates($templates);

        return DTSDeliverySchedule::with(['store_branch', 'deliverySchedule'])
            ->whereIn('store_branch_id', $storeIds)
            ->when(!empty($variants), fn ($query) => $query->whereIn('variant', $variants))
            ->get();
    }

    /**
     * Schedule variants that back the requested report templates. F&V also has
     * to pull the umbrella "DROPS" variant, which is how most stores' F&V
     * delivery days are actually filed.
     */
    private function scheduleVariantsForTemplates(array $templates): array
    {
        return collect($templates)
            ->flatMap(fn ($template) => $this->normalizeTemplate((string) $template) === self::FRUITS_AND_VEGETABLES_TEMPLATE
                ? [self::FRUITS_AND_VEGETABLES_TEMPLATE, self::DROPS_UMBRELLA_TEMPLATE]
                : [$template])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Orders for the ordering and commit datasets.
     *
     * Items are loaded only when asked for: the ordering report reads nothing
     * off them (it only needs the order to exist, which `whereHas` already
     * decides), while the commit report needs each line's category and commit
     * date. Hydrating a model per order line for both is the largest single
     * allocation on the page and pushes the request past its memory limit.
     */
    private function getOrders(Carbon $dateFrom, Carbon $dateTo, array $storeIds, array $templates, bool $withItems = false): Collection
    {
        $supplierCodes = $this->supplierCodesForTemplates($templates);

        $orders = StoreOrder::with(['supplier'])
            ->whereIn('store_branch_id', $storeIds)
            ->whereBetween('order_date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->whereHas('store_order_items')
            ->where(function ($query) use ($templates, $supplierCodes) {
                if (!empty($supplierCodes)) {
                    $supplierIds = Supplier::whereIn('supplier_code', $supplierCodes)->pluck('id');
                    $query->whereIn('supplier_id', $supplierIds);
                }

                if (!empty($templates)) {
                    $query->orWhereIn('variant', $templates)
                        ->orWhere(function ($q) use ($templates) {
                            $q->where('variant', 'mass dts');
                            foreach ($templates as $template) {
                                $q->orWhere('remarks', 'like', "Mass DTS Order - {$template}");
                            }
                        });
                }
            })
            ->get();

        if ($withItems) {
            $this->attachOrderItems($orders);
        }

        return $orders->groupBy(fn (StoreOrder $order) => $this->orderRowKey($order));
    }

    /**
     * Attach each order's lines as plain rows rather than Eloquent models.
     *
     * The commit report reads three fields off a line and never writes one, but
     * a hydrated model carries its attributes twice over plus relation and
     * casting machinery - roughly 1.5KB against 0.3KB for a plain row. At tens
     * of thousands of lines that difference is most of the request's memory
     * limit. `setRelation` keeps `$order->store_order_items` reading the same
     * way for every consumer.
     *
     * Raw query, so `EntityScope` is reapplied by hand - the item model carries
     * it and dropping it here would read across entities.
     *
     * Even plain rows were too heavy at dashboard ranges (57k lines = 40MB), so
     * each line is kept as a compact CommitOrderLine and its repeated strings
     * (item codes, UOMs, commit dates) share one copy through a pool.
     */
    private function attachOrderItems(Collection $orders): void
    {
        $entity = app(EntityContext::class);
        $itemsByOrder = [];
        $pool = [];
        $intern = function ($value) use (&$pool): ?string {
            if ($value === null) {
                return null;
            }

            $value = (string) $value;

            return $pool[$value] ??= $value;
        };

        $orders->pluck('id')
            // Small batches: one buffered result of 1000 orders' lines is itself
            // tens of MB, and a streamed cursor is several times slower on sqlsrv.
            ->chunk(self::ORDER_LINE_CHUNK)
            ->each(function (Collection $chunk) use (&$itemsByOrder, $entity, $intern) {
                DB::table('store_order_items')
                    ->whereIn('store_order_id', $chunk->all())
                    ->when($entity->has(), fn ($query) => $query->where('entity_id', $entity->id()))
                    ->get(['id', 'store_order_id', 'item_code', 'uom', 'committed_date'])
                    ->each(function ($item) use (&$itemsByOrder, $intern) {
                        $itemsByOrder[(int) $item->store_order_id][] = new CommitOrderLine(
                            (int) $item->id,
                            $intern($item->item_code),
                            $intern($item->uom),
                            $intern($item->committed_date),
                        );
                    });
            });

        foreach ($orders as $order) {
            $order->setRelation('store_order_items', collect($itemsByOrder[(int) $order->id] ?? []));
        }
    }

    private function getCommitOrders(Carbon $dateFrom, Carbon $dateTo, array $storeIds, array $templates, bool $withLines = true): Collection
    {
        $orders = $this->getOrders($dateFrom, $dateTo, $storeIds, $templates, $withLines);

        if (!$withLines) {
            // Empty rather than unset, or building the rows would lazy-load every
            // order's lines one query at a time.
            $orders->flatten(1)->each(fn (StoreOrder $order) => $order->setRelation('store_order_items', collect()));
        }

        return $orders;
    }

    private function getDeliveryLoggingOrders(Carbon $dateFrom, Carbon $dateTo, array $storeIds, array $templates): Collection
    {
        $supplierCodes = $this->supplierCodesForTemplates($templates);

        $orders = StoreOrder::with(['supplier', 'store_branch', 'delivery_receipts'])
            ->withCount(['ordered_item_receive_dates as pending_receipt' => fn ($q) => $q->where('status', 'pending')])
            ->whereIn('store_branch_id', $storeIds)
            ->whereBetween('order_date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->whereHas('store_order_items')
            ->where(function ($query) use ($templates, $supplierCodes) {
                if (!empty($supplierCodes)) {
                    $supplierIds = Supplier::whereIn('supplier_code', $supplierCodes)->pluck('id');
                    $query->whereIn('supplier_id', $supplierIds);
                }

                if (!empty($templates)) {
                    $query->orWhereIn('variant', $templates)
                        ->orWhere(function ($q) use ($templates) {
                            $q->where('variant', 'mass dts');
                            foreach ($templates as $template) {
                                $q->orWhere('remarks', 'like', "Mass DTS Order - {$template}");
                            }
                        });
                }
            })
            ->get();

        return $orders->groupBy(fn (StoreOrder $order) => $this->orderRowKey($order));
    }

    /**
     * The latest approved receive date per order.
     *
     * One grouped query per batch of orders, rather than hydrating every order
     * item and every receive date to reduce them in PHP. The report needs a
     * single date per order and nothing else off those rows, and the full pull
     * runs to six figures on a wide range - the allocation that exhausted the
     * request's memory limit.
     *
     * Raw query, so `EntityScope` does not apply itself to either table - it is
     * reapplied by hand below, because both models carry it and dropping it
     * here would read across entities.
     *
     * @return array<int, string> store_order_id => received_date
     */
    private function approvedLoggingDatesByOrder(Collection $orders): array
    {
        $entity = app(EntityContext::class);
        $dates = [];

        $orders->flatten(1)
            ->pluck('id')
            ->unique()
            ->values()
            ->chunk(self::EAGER_LOAD_CHUNK)
            ->each(function (Collection $chunk) use (&$dates, $entity) {
                DB::table('ordered_item_receive_dates as receive_dates')
                    ->join('store_order_items as items', 'items.id', '=', 'receive_dates.store_order_item_id')
                    ->where('receive_dates.status', 'approved')
                    ->whereNotNull('receive_dates.received_date')
                    ->whereIn('items.store_order_id', $chunk->all())
                    ->when($entity->has(), fn ($query) => $query
                        ->where('receive_dates.entity_id', $entity->id())
                        ->where('items.entity_id', $entity->id()))
                    ->groupBy('items.store_order_id')
                    ->selectRaw('items.store_order_id, max(receive_dates.received_date) as received_date')
                    ->get()
                    ->each(function ($row) use (&$dates) {
                        $dates[(int) $row->store_order_id] = $row->received_date;
                    });
            });

        return $dates;
    }

    /**
     * Eager-load relations onto an already fetched set in batches small enough
     * that no single statement trips SQL Server's expression limit. The models
     * are the same instances the caller holds, so the relations land where the
     * report builders expect them.
     */
    private function chunkedLoad(Collection $models, array $relations, bool $missingOnly = false): void
    {
        $models->chunk(self::EAGER_LOAD_CHUNK)->each(function (Collection $chunk) use ($relations, $missingOnly) {
            $chunk = new EloquentCollection($chunk->all());

            $missingOnly ? $chunk->loadMissing($relations) : $chunk->load($relations);
        });
    }

    private function getSalesUploads(Carbon $dateFrom, Carbon $dateTo, array $storeIds): Collection
    {
        return StoreTransaction::query()
            ->whereIn('store_branch_id', $storeIds)
            ->whereBetween('order_date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->selectRaw('store_branch_id, order_date, MIN(created_at) as uploaded_at')
            ->groupBy('store_branch_id', 'order_date')
            ->get()
            ->keyBy(fn (StoreTransaction $transaction) => $this->scheduledRowKey(
                self::SALES_UPLOAD_REMARK_TEMPLATE,
                (int) $transaction->store_branch_id,
                Carbon::parse($transaction->order_date)->toDateString()
            ));
    }

    private function getWastageUploads(Carbon $dateFrom, Carbon $dateTo, array $storeIds): Collection
    {
        return Wastage::with(['storeBranch'])
            ->whereIn('store_branch_id', $storeIds)
            // Bucketed by the day the wastage happened; older records have no
            // wastage_date and fall back to the day they were recorded.
            ->whereRaw('COALESCE(wastage_date, CAST(created_at AS date)) BETWEEN ? AND ?', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->orderBy('created_at')
            ->orderBy('wastage_no')
            ->orderBy('id')
            ->get(self::WASTAGE_COLUMNS);
    }

    private function getWastageUploadRemarks(Carbon $dateFrom, Carbon $dateTo, array $storeIds): Collection
    {
        return AdoptionRateTrackingRemark::where('tab_key', self::TAB_WASTAGE_UPLOAD_TIMELINESS)
            ->whereIn('store_branch_id', $storeIds)
            ->whereBetween('delivery_date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->where('ordering_template', 'like', self::WASTAGE_UPLOAD_REMARK_PREFIX . '%')
            ->get()
            ->keyBy(fn ($remark) => $this->scheduledRowKey(
                $remark->ordering_template,
                (int) $remark->store_branch_id,
                Carbon::parse($remark->delivery_date)->toDateString()
            ));
    }

    private function getRemarks(string $tabKey, Carbon $dateFrom, Carbon $dateTo, array $storeIds, array $templates): Collection
    {
        return AdoptionRateTrackingRemark::where('tab_key', $tabKey)
            ->whereIn('store_branch_id', $storeIds)
            ->whereBetween('delivery_date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->when(!empty($templates), fn ($query) => $query->whereIn('ordering_template', $templates))
            ->get()
            ->keyBy(fn ($remark) => $this->scheduledRowKey(
                $remark->ordering_template,
                (int) $remark->store_branch_id,
                Carbon::parse($remark->delivery_date)->toDateString()
            ));
    }

    private function buildRows(EloquentCollection $schedules, Collection $orders, Collection $remarks, Carbon $dateFrom, Carbon $dateTo): Collection
    {
        $guidanceSuppliers = Supplier::pluck('id', 'supplier_code');

        $rows = collect();
        $dates = collect();

        for ($date = $dateFrom->copy(); $date->lte($dateTo); $date->addDay()) {
            $dates->push($date->copy());
        }

        foreach ($schedules as $schedule) {
            if (!$schedule->store_branch || !$schedule->deliverySchedule) {
                continue;
            }

            foreach ($dates as $date) {
                if ((int) $date->dayOfWeekIso !== (int) $schedule->delivery_schedule_id) {
                    continue;
                }

                $template = $this->normalizeTemplate($schedule->variant);
                $key = $this->scheduledRowKey($template, (int) $schedule->store_branch_id, $date->toDateString());

                // A store can carry both an explicit F&V variant and the
                // umbrella DROPS variant for the same delivery day; both
                // normalise to the same row, so keep only the first.
                if ($rows->has($key)) {
                    continue;
                }

                $matchingOrders = $orders->get($key, collect());
                $hasOrder = $matchingOrders->isNotEmpty();
                $isOnTime = $hasOrder && $matchingOrders->contains(fn (StoreOrder $order) => $this->isOrderOnTime($order, $template, $date));
                $plotted = $isOnTime
                    ? 'Yes'
                    : ($hasOrder || $this->requiresOrderEveryDeliveryDate($template) ? 'No' : 'No order');
                $remark = $remarks->get($key);

                $rows->put($key, [
                    'row_key' => $key,
                    'week_no' => (int) $date->isoWeek(),
                    'date_range' => $this->formatDateRange($date),
                    'supplier_code' => $this->displayTemplate($template),
                    'ordering_template' => $template,
                    'store' => $this->displayStore($schedule->store_branch),
                    'store_branch_id' => (int) $schedule->store_branch_id,
                    'david_delivery_date' => $date->toDateString(),
                    'david_delivery_date_display' => $date->format('M j, Y'),
                    'supplier_id' => $guidanceSuppliers->get(in_array($template, ['FRUITS AND VEGETABLES', 'ICE CREAM', 'SALMON']) ? 'DROPS' : $template),
                    'order_exists' => $hasOrder,
                    'action_deadline' => $this->guidanceOrderingDeadline($template, $date),
                    'plotted' => $plotted,
                    'plotted_num' => $plotted === 'Yes' ? 1 : 0,
                    'remarks' => $remark?->remarks,
                ]);
            }
        }

        return $rows
            ->sortBy([
                ['david_delivery_date', 'asc'],
                ['supplier_code', 'asc'],
                ['store', 'asc'],
            ])
            ->values();
    }

    private function buildCommitRows(Collection $orders, Collection $remarks): Collection
    {
        $categoryMap = $this->categoryMapForOrders($orders->flatten(1));
        $pendingKeys = $this->pendingCommitKeys($orders->flatten(1));
        $rows = collect();

        foreach ($orders as $key => $matchingOrders) {
            $firstOrder = $matchingOrders->sortBy('id')->first();

            if (!$firstOrder || !$firstOrder->store_branch) {
                continue;
            }

            $deliveryDate = Carbon::parse($firstOrder->order_date)->startOfDay();
            $template = $this->templateForOrder($firstOrder);
            $fgCommitDate = $this->latestCategoryCommitDate($matchingOrders, $categoryMap, 'fg');
            $tradedCommitDate = $this->latestCategoryCommitDate($matchingOrders, $categoryMap, 'traded');
            $isPulO = $this->displayTemplate($template) === 'PUL-O';
            $isAutomatedCommit = $this->isAutomatedCommitOrder($firstOrder, $template);
            $fgStatus = $this->commitStatus($isAutomatedCommit || $isPulO);
            $tradedStatus = $this->commitStatus($isAutomatedCommit);
            $remark = $remarks->get($key);

            $rows->push([
                'row_key' => $key,
                'pending_commit_keys' => $matchingOrders->flatMap(fn ($order) => $pendingKeys[$order->id] ?? [])->unique()->values()->all(),
                'order_id' => $firstOrder->id,
                'order_status' => $firstOrder->order_status,
                'week_no' => (int) $deliveryDate->isoWeek(),
                'date_range' => $this->formatDateRange($deliveryDate),
                'store' => $this->displayStore($firstOrder->store_branch),
                'store_branch_id' => (int) $firstOrder->store_branch_id,
                'supplier_id' => $firstOrder->supplier_id,
                'supplier_code' => $this->displayTemplate($template),
                'ordering_template' => $template,
                'delivery_date' => $deliveryDate->toDateString(),
                'delivery_date_display' => $deliveryDate->format('M j, Y'),
                'fg_commit_date_display' => $isPulO ? 'NA' : ($fgCommitDate ? $fgCommitDate->format('M j, Y') : 'No Commit'),
                'action_deadline' => AutoCommitService::deadlineFor($firstOrder->supplier, $deliveryDate)->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
                'fg_on_time' => $fgStatus,
                'fg_on_time_num' => $fgStatus === 'NA' ? null : ($fgStatus === 'Yes' ? 1 : 0),
                'traded_commit_date_display' => $tradedCommitDate ? $tradedCommitDate->format('M j, Y') : 'No Commit',
                'traded_on_time' => $tradedStatus,
                'traded_on_time_num' => $tradedStatus === 'NA' ? null : ($tradedStatus === 'Yes' ? 1 : 0),
                'remarks' => $remark?->remarks,
            ]);
        }

        return $rows
            ->sortBy([
                ['delivery_date', 'asc'],
                ['supplier_code', 'asc'],
                ['store', 'asc'],
            ])
            ->values();
    }

    private function buildDeliveryLoggingRows(Collection $orders, Collection $remarks, array $loggingDates): Collection
    {
        $rows = collect();

        foreach ($orders as $key => $matchingOrders) {
            $firstOrder = $matchingOrders->sortBy('id')->first();

            if (!$firstOrder || !$firstOrder->store_branch) {
                continue;
            }

            $deliveryDate = Carbon::parse($firstOrder->order_date)->startOfDay();
            $template = $this->templateForOrder($firstOrder);
            $loggingDate = $this->latestApprovedLoggingDate($matchingOrders, $loggingDates);
            $onTime = $this->deliveryLoggingStatus($template, $loggingDate, $deliveryDate);
            $remark = $remarks->get($key);

            $rows->push([
                'row_key' => $key,
                'order_id' => $firstOrder->id,
                'order_status' => $firstOrder->order_status,
                'pending_receipt' => $matchingOrders->contains(fn ($order) => $order->pending_receipt > 0),
                'supplier_id' => $firstOrder->supplier_id,
                'week_no' => (int) $deliveryDate->isoWeek(),
                'date_range' => $this->formatDateRange($deliveryDate),
                'supplier_code' => $this->displayTemplate($template),
                'ordering_template' => $template,
                'store' => $this->displayStore($firstOrder->store_branch),
                'store_branch_id' => (int) $firstOrder->store_branch_id,
                'dr_number' => $this->joinReceiptValues($matchingOrders, 'delivery_receipt_number'),
                'so_po_number' => $this->joinReceiptValues($matchingOrders, 'sap_so_number'),
                'sap_dr_date' => $deliveryDate->toDateString(),
                'sap_dr_date_display' => $deliveryDate->format('M j, Y'),
                'action_deadline' => $deliveryDate->copy()->endOfDay()->format('Y-m-d H:i:s'),
                'david_logging_date' => $loggingDate?->toDateString(),
                'david_logging_date_display' => $loggingDate ? $loggingDate->format('M j, Y') : '',
                'on_time' => $onTime,
                'on_time_num' => $onTime === 'NA' ? null : ($onTime === 'Yes' ? 1 : 0),
                'remarks' => $remark?->remarks,
            ]);
        }

        return $rows
            ->sortBy([
                ['sap_dr_date', 'asc'],
                ['supplier_code', 'asc'],
                ['store', 'asc'],
            ])
            ->values();
    }

    /**
     * @param  array<int, string>  $liveFrom  store id => Y-m-d the store counts as live from
     *                                        (liveFromByStore())
     */
    private function buildSalesUploadRows(Collection $stores, Collection $uploads, Collection $remarks, Carbon $dateFrom, Carbon $dateTo, array $liveFrom = []): Collection
    {
        $rows = collect();

        // Never generate sales-upload rows for days that have not happened yet:
        // sales cannot be uploaded for a future date, so counting those days as
        // "No" wrongly deflates the rate and makes a report run with a future "To"
        // disagree with the dashboard (whose default "To" is today). Cap the day
        // loop at today so any range extending past today stops at today.
        $today = Carbon::today()->startOfDay();
        $effectiveEnd = $dateTo->gt($today) ? $today : $dateTo->copy();

        foreach ($stores as $store) {
            $storeLiveFrom = $liveFrom[(int) $store->id] ?? null;

            for ($date = $dateFrom->copy(); $date->lte($effectiveEnd); $date->addDay()) {
                $salesDate = $date->copy()->startOfDay();
                $key = $this->scheduledRowKey(self::SALES_UPLOAD_REMARK_TEMPLATE, (int) $store->id, $salesDate->toDateString());
                $upload = $uploads->get($key);
                $uploadDate = $upload?->uploaded_at ? Carbon::parse($upload->uploaded_at)->timezone('Asia/Manila')->startOfDay() : null;
                $acceptanceCriteria = $salesDate->isWeekend() ? 0 : 1;
                $networkDays = $uploadDate ? $this->salesUploadNetworkDays($salesDate, $uploadDate) : null;
                // A go-live store's sales post automatically from the POS, so its
                // sales day is no longer something it can upload late: every day
                // from its go-live week counts as on time, and the upload date and
                // network days are for reference only. A store that is not live
                // yet is scored on its actual upload; liveRows() then leaves it
                // out of the report, so that verdict only reaches My Actions.
                $isLive = $storeLiveFrom !== null && $salesDate->toDateString() >= $storeLiveFrom;
                $uploadedOnTime = $isLive || ($networkDays !== null && $networkDays <= $acceptanceCriteria) ? 'Yes' : 'No';
                // Uploaded at all, regardless of timing: driven purely by whether an
                // upload exists for the sales date, so it never depends on the
                // acceptance criteria used by the on-time column.
                $uploaded = $uploadDate ? 'Yes' : 'No';
                $remark = $remarks->get($key);

                $rows->push([
                    'row_key' => $key,
                    'week_no' => (int) $salesDate->isoWeek(),
                    'date_range' => $this->formatDateRange($salesDate),
                    'ordering_template' => self::SALES_UPLOAD_REMARK_TEMPLATE,
                    'store' => $this->displayStore($store),
                    'store_branch_id' => (int) $store->id,
                    'date_of_sales' => $salesDate->toDateString(),
                    'date_of_sales_display' => $salesDate->format('M j, Y'),
                    'actual_sales_upload_date' => $uploadDate?->toDateString(),
                    'action_deadline' => $this->guidanceSalesDeadline($salesDate),
                    'actual_sales_upload_date_display' => $uploadDate ? $uploadDate->format('M j, Y') : '',
                    'networkdays' => $networkDays,
                    'day_of_sales' => $salesDate->format('D'),
                    'acceptance_criteria' => $acceptanceCriteria,
                    'sales_report_uploaded_on_time' => $uploadedOnTime,
                    'sales_report_uploaded' => $uploaded,
                    'remarks' => $remark?->remarks,
                ]);
            }
        }

        return $rows
            ->sortBy([
                ['date_of_sales', 'asc'],
                ['store', 'asc'],
            ])
            ->values();
    }

    private function buildWastageUploadRows(Collection $wastages, Collection $remarks): Collection
    {
        return $wastages->map(function (Wastage $wastage) use ($remarks) {
            $wastageDate = $wastage->wastage_date
                ? Carbon::parse($wastage->wastage_date->format('Y-m-d'), 'Asia/Manila')
                : Carbon::parse($wastage->created_at)->timezone('Asia/Manila');
            $uploadDate = Carbon::parse($wastage->created_at)->timezone('Asia/Manila');
            $wastageDay = $wastageDate->copy()->startOfDay();
            $uploadDay = $uploadDate->copy()->startOfDay();
            $acceptanceCriteria = $wastageDay->isWeekend() ? 0 : 1;
            $networkDays = $this->salesUploadNetworkDays($wastageDay, $uploadDay);
            $uploaded = $networkDays <= $acceptanceCriteria ? 'Yes' : 'No';
            $approved = $this->isWastageFinalApproved($wastage) ? 'Yes' : 'No';
            $template = self::WASTAGE_UPLOAD_REMARK_PREFIX . $wastage->id;
            $key = $this->scheduledRowKey($template, (int) $wastage->store_branch_id, $wastageDay->toDateString());
            $remark = $remarks->get($key);

            return [
                'row_key' => $key,
                'week_no' => (int) $wastageDay->isoWeek(),
                'date_range' => $this->formatDateRange($wastageDay),
                'ordering_template' => $template,
                'wastage_id' => (int) $wastage->id,
                'wastage_no' => $wastage->wastage_no,
                'status' => $wastage->status_label,
                'workflow_status' => $wastage->wastage_status?->value,
                'date_of_wastage' => $wastageDay->toDateString(),
                'date_of_wastage_display' => $wastageDate->format('M j, Y'),
                'date_of_wastage_upload' => $uploadDay->toDateString(),
                'date_of_wastage_upload_display' => $uploadDate->format('M j, Y'),
                'level_1_approval' => $wastage->approved_level1_date ? 'Y' : 'N',
                'level_2_approval' => $wastage->approved_level2_date ? 'Y' : 'N',
                'store' => $wastage->storeBranch ? $this->displayStore($wastage->storeBranch) : 'N/A',
                'store_branch_id' => (int) $wastage->store_branch_id,
                'networkdays' => $networkDays,
                'day_of_sales' => $wastageDay->format('D'),
                'acceptance_criteria' => $acceptanceCriteria,
                'wastage_report_uploaded' => $uploaded,
                'wastage_report_approved' => $approved,
                'remarks' => $remark?->remarks,
            ];
        })->values();
    }

    private function isWastageFinalApproved(Wastage $wastage): bool
    {
        return !empty($wastage->approved_level2_date)
            || (string) ($wastage->wastage_status?->value ?? $wastage->wastage_status) === 'approved_lvl2';
    }

    private function salesUploadNetworkDays(Carbon $salesDate, Carbon $uploadDate): int
    {
        $baseDate = $salesDate->copy();

        while ($baseDate->isWeekend()) {
            $baseDate->addDay();
        }

        if ($uploadDate->lte($baseDate)) {
            return 0;
        }

        $days = 0;
        for ($date = $baseDate->copy()->addDay(); $date->lte($uploadDate); $date->addDay()) {
            if ($date->isWeekday()) {
                $days++;
            }
        }

        return $days;
    }

    private function buildWeekBuckets(Carbon $dateFrom, Carbon $dateTo): array
    {
        $weeks = [];

        for ($weekStart = $dateFrom->copy()->startOfWeek(Carbon::MONDAY); $weekStart->lte($dateTo); $weekStart->addWeek()) {
            $start = $weekStart->copy()->max($dateFrom);
            $end = $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->min($dateTo);

            if ($end->lt($start)) {
                continue;
            }

            $weeks[] = [
                'key' => $start->toDateString() . '|' . $end->toDateString(),
                'label' => $start->format('M') . $start->format('j') . '-' . $end->format('M') . $end->format('j'),
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ];
        }

        return $weeks;
    }

    private function weeklyRates(array $weeks, Collection $rows, int $storeBranchId, string $dateKey, callable $rateResolver): array
    {
        // Reduce to this store's rows and parse each row's date exactly once. The
        // previous implementation re-scanned the full (all-store) row set and
        // re-parsed every row date once per week, making the cost
        // O(stores x weeks x allRows) with a Carbon::parse in the innermost loop —
        // fine at small volumes but multiplicatively explosive over long ranges,
        // which is what timed out the dashboard request. Here it is O(allRows)
        // once plus a cheap timestamp compare per (week x storeRow).
        $storeRows = $rows
            ->filter(function (array $row) use ($storeBranchId, $dateKey) {
                return (int) ($row['store_branch_id'] ?? 0) === $storeBranchId && !empty($row[$dateKey]);
            })
            ->map(function (array $row) use ($dateKey) {
                $row['__week_ts'] = Carbon::parse($row[$dateKey])->startOfDay()->getTimestamp();

                return $row;
            })
            ->values();

        return collect($weeks)->mapWithKeys(function (array $week) use ($storeRows, $rateResolver) {
            $weekStartTs = Carbon::parse($week['start_date'])->startOfDay()->getTimestamp();
            $weekEndTs = Carbon::parse($week['end_date'])->startOfDay()->getTimestamp();

            $weekRows = $storeRows->filter(function (array $row) use ($weekStartTs, $weekEndTs) {
                return $row['__week_ts'] >= $weekStartTs && $row['__week_ts'] <= $weekEndTs;
            });

            return [$week['key'] => $rateResolver($weekRows)];
        })->all();
    }

    private function storeRows(Collection $rows, int $storeBranchId): Collection
    {
        return $rows
            ->filter(fn (array $row) => (int) ($row['store_branch_id'] ?? 0) === $storeBranchId)
            ->values();
    }

    private function statusRate(Collection $rows, string $field, array $yesValues, array $denominatorValues): ?float
    {
        $denominator = $rows->filter(fn (array $row) => in_array($row[$field] ?? null, $denominatorValues, true))->count();

        if ($denominator === 0) {
            return null;
        }

        $yes = $rows->filter(fn (array $row) => in_array($row[$field] ?? null, $yesValues, true))->count();

        return round(($yes / $denominator) * 100, 2);
    }

    private function deliveryLoggingAdoptionRate(Collection $rows): ?float
    {
        return $this->statusAdoptionRateByStore($rows, 'on_time');
    }

    private function statusAdoptionRateByStore(Collection $rows, string $field): ?float
    {
        $storeRates = $rows
            ->groupBy(fn (array $row) => (int) ($row['store_branch_id'] ?? 0))
            ->map(fn (Collection $storeRows) => $this->statusRate($storeRows, $field, ['Yes'], ['Yes', 'No']))
            ->filter(fn ($rate) => $rate !== null)
            ->values()
            ->all();

        return $this->simpleAverage($storeRates);
    }

    private function deliveryLoggingStatus(string $template, ?Carbon $loggingDate, Carbon $deliveryDate): string
    {
        if (strtoupper(trim($template)) === self::CPO_ORDER_TEMPLATE) {
            return 'NA';
        }

        return $loggingDate && $loggingDate->isSameDay($deliveryDate) ? 'Yes' : 'No';
    }

    private function commitAdoptionRateByStore(Collection $rows): ?float
    {
        $storeRates = $rows
            ->groupBy(fn (array $row) => (int) ($row['store_branch_id'] ?? 0))
            ->map(fn (Collection $storeRows) => $this->commitOverallRate($storeRows))
            ->filter(fn ($rate) => $rate !== null)
            ->values()
            ->all();

        return $this->simpleAverage($storeRates);
    }

    private function commitOverallRate(Collection $rows): ?float
    {
        $statuses = $rows->flatMap(fn (array $row) => [
            $row['fg_on_time'] ?? null,
            $row['traded_on_time'] ?? null,
        ])->filter(fn ($status) => in_array($status, ['Yes', 'No'], true));

        $denominator = $statuses->count();

        if ($denominator === 0) {
            return null;
        }

        return round(($statuses->filter(fn ($status) => $status === 'Yes')->count() / $denominator) * 100, 2);
    }

    private function simpleAverage(array $rates): ?float
    {
        $numericRates = collect($rates)
            ->filter(fn ($rate) => $rate !== null && is_numeric($rate))
            ->values();

        if ($numericRates->isEmpty()) {
            return null;
        }

        return round($numericRates->avg(), 2);
    }

    private function latestApprovedLoggingDate(Collection $orders, array $loggingDates): ?Carbon
    {
        return $orders
            ->map(fn (StoreOrder $order) => $loggingDates[(int) $order->id] ?? null)
            ->filter()
            ->map(fn ($receivedDate) => Carbon::parse($receivedDate)->startOfDay())
            ->sort()
            ->last();
    }

    private function joinReceiptValues(Collection $orders, string $field): string
    {
        $values = $orders
            ->flatMap(fn (StoreOrder $order) => $order->delivery_receipts)
            ->pluck($field)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        return $values->isEmpty() ? 'N/A' : $values->implode(', ');
    }

    private function categoryMapForOrders(Collection $orders, bool $includeOtherUoms = false): Collection
    {
        // Distinct codes gathered in one pass: mapping every line to an array
        // first cost more memory than the lines themselves on a wide range.
        $itemCodes = [];
        $supplierCodes = [];
        $uoms = [];

        foreach ($orders as $order) {
            $supplierCode = $order->supplier?->supplier_code;

            if (!$supplierCode) {
                continue;
            }

            foreach ($order->store_order_items as $item) {
                if (!$item->item_code) {
                    continue;
                }

                $itemCodes[$item->item_code] = true;
                $supplierCodes[$supplierCode] = true;

                if ($item->uom) {
                    $uoms[$item->uom] = true;
                }
            }
        }

        if ($itemCodes === []) {
            return collect();
        }

        $uoms = array_map('strval', array_keys($uoms));

        return SupplierItems::query()
            ->whereIn('ItemCode', array_map('strval', array_keys($itemCodes)))
            ->whereIn('SupplierCode', array_map('strval', array_keys($supplierCodes)))
            ->when(!$includeOtherUoms && !empty($uoms), fn ($query) => $query->whereIn('uom', $uoms))
            ->get(['ItemCode', 'uom', 'SupplierCode', 'category'])
            ->keyBy(fn (SupplierItems $item) => $this->categoryKey($item->ItemCode, $item->uom, $item->SupplierCode));
    }

    private function latestCategoryCommitDate(Collection $orders, Collection $categoryMap, string $categoryType): ?Carbon
    {
        $items = $orders->flatMap(function (StoreOrder $order) use ($categoryMap, $categoryType) {
            return $order->store_order_items->filter(function ($item) use ($order, $categoryMap, $categoryType) {
                $category = $categoryMap->get($this->categoryKey($item->item_code, $item->uom, $order->supplier?->supplier_code))?->category;

                return $this->categoryType($category) === $categoryType;
            });
        });

        if ($items->isEmpty() || $items->contains(fn ($item) => empty($item->committed_date))) {
            return null;
        }

        return $items
            ->map(fn ($item) => Carbon::parse($item->committed_date)->startOfDay())
            ->sort()
            ->last();
    }

    private function categoryType(?string $category): ?string
    {
        $normalized = strtoupper(trim((string) $category));

        if (in_array($normalized, ['FINISHED GOODS', 'FINISHED GOOD', 'FG'], true)) {
            return 'fg';
        }

        return $normalized === 'TRADED' ? 'traded' : null;
    }

    /**
     * Committing is no longer a prerequisite of receiving - an approved order is
     * received straight from Inbound Receiving, which stamps the commit itself -
     * so a commit can no longer be late. Every order that would have needed one
     * counts as on time, including a template with CS Commit Required on (this
     * indicator was left as it is when that switch was added); the commit dates
     * stay on the row for reference only.
     * The row keeps a Yes (rather than NA) so it still counts as a transaction
     * on the Success Rate tab.
     *
     * If a status ever depends on the commit dates again, getIndicatorDatasets()
     * must read the order lines again: it builds this dataset without them.
     */
    private function commitStatus(bool $excluded = false): string
    {
        return $excluded ? 'NA' : 'Yes';
    }

    private function isAutomatedCommitOrder(StoreOrder $order, string $template): bool
    {
        $supplierCode = strtoupper(trim((string) $order->supplier?->supplier_code));
        $normalizedTemplate = strtoupper(trim($template));

        // CPO, AO, EO and ALOC are committed by their approval, not by a CS commit.
        return $supplierCode === self::AUTOMATED_COMMIT_SUPPLIER
            || Supplier::isUnrestrictedTemplate($normalizedTemplate)
            || Supplier::isUnrestrictedTemplate($supplierCode);
    }

    private function paginateRows(Collection $rows, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, [25, 50, 100, 200], true) ? $perPage : 50;
        $page = Paginator::resolveCurrentPage();
        $items = $rows->forPage($page, $perPage)->values();

        return new Paginator($items, $rows->count(), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'query' => request()->query(),
        ]);
    }

    private function filterRows(Collection $rows, ?string $search): Collection
    {
        if (!$search) {
            return $rows;
        }

        $needle = mb_strtolower($search);

        return $rows->filter(function (array $row) use ($needle) {
            return str_contains(mb_strtolower($row['supplier_code']), $needle)
                || str_contains(mb_strtolower($row['ordering_template']), $needle)
                || str_contains(mb_strtolower($row['store']), $needle)
                || str_contains(mb_strtolower($row['plotted']), $needle)
                || str_contains(mb_strtolower((string) $row['remarks']), $needle);
        })->values();
    }

    private function filterCommitRows(Collection $rows, ?string $search): Collection
    {
        if (!$search) {
            return $rows;
        }

        $needle = mb_strtolower($search);

        return $rows->filter(function (array $row) use ($needle) {
            return str_contains(mb_strtolower($row['supplier_code']), $needle)
                || str_contains(mb_strtolower($row['ordering_template']), $needle)
                || str_contains(mb_strtolower($row['store']), $needle)
                || str_contains(mb_strtolower($row['fg_on_time']), $needle)
                || str_contains(mb_strtolower($row['traded_on_time']), $needle)
                || str_contains(mb_strtolower((string) $row['remarks']), $needle);
        })->values();
    }

    private function filterDeliveryLoggingRows(Collection $rows, ?string $search): Collection
    {
        if (!$search) {
            return $rows;
        }

        $needle = mb_strtolower($search);

        return $rows->filter(function (array $row) use ($needle) {
            return str_contains(mb_strtolower($row['supplier_code']), $needle)
                || str_contains(mb_strtolower($row['ordering_template']), $needle)
                || str_contains(mb_strtolower($row['store']), $needle)
                || str_contains(mb_strtolower($row['dr_number']), $needle)
                || str_contains(mb_strtolower($row['so_po_number']), $needle)
                || str_contains(mb_strtolower($row['on_time']), $needle)
                || str_contains(mb_strtolower((string) $row['remarks']), $needle);
        })->values();
    }

    private function filterSalesUploadRows(Collection $rows, ?string $search): Collection
    {
        if (!$search) {
            return $rows;
        }

        $needle = mb_strtolower($search);

        return $rows->filter(function (array $row) use ($needle) {
            return str_contains(mb_strtolower($row['store']), $needle)
                || str_contains(mb_strtolower($row['day_of_sales']), $needle)
                || str_contains(mb_strtolower($row['sales_report_uploaded_on_time']), $needle)
                || str_contains(mb_strtolower($row['sales_report_uploaded']), $needle)
                || str_contains(mb_strtolower((string) $row['remarks']), $needle);
        })->values();
    }

    private function filterWastageUploadRows(Collection $rows, ?string $search): Collection
    {
        if (!$search) {
            return $rows;
        }

        $needle = mb_strtolower($search);

        return $rows->filter(function (array $row) use ($needle) {
            return str_contains(mb_strtolower($row['wastage_no']), $needle)
                || str_contains(mb_strtolower($row['status']), $needle)
                || str_contains(mb_strtolower($row['store']), $needle)
                || str_contains(mb_strtolower($row['wastage_report_uploaded']), $needle)
                || str_contains(mb_strtolower($row['wastage_report_approved']), $needle)
                || str_contains(mb_strtolower((string) $row['remarks']), $needle);
        })->values();
    }

    private function filterOverallSections(Collection $sections, ?string $search): Collection
    {
        if (!$search) {
            return $sections;
        }

        $needle = mb_strtolower($search);

        return $sections->filter(function (array $section) use ($needle) {
            if (str_contains(mb_strtolower($section['store']), $needle)
                || str_contains(mb_strtolower($section['store_code']), $needle)) {
                return true;
            }

            return collect($section['indicators'])->contains(function (array $indicator) use ($needle) {
                return str_contains(mb_strtolower($indicator['indicator']), $needle)
                    || str_contains(mb_strtolower($indicator['responsible']), $needle);
            });
        })->values();
    }

    private function isOrderOnTime(StoreOrder $order, string $template, Carbon $deliveryDate): bool
    {
        $cutoff = $this->cutoffForTemplate($template);

        if (!$cutoff) {
            return true;
        }

        $plottedAt = Carbon::parse($order->created_at)->timezone('Asia/Manila');
        $availableDates = $this->availableDatesAt($cutoff, $template, $plottedAt);

        return in_array($deliveryDate->toDateString(), $availableDates, true);
    }

    private function cutoffForTemplate(string $template): ?OrdersCutoff
    {
        if (!array_key_exists($template, $this->orderingCutoffs)) {
            $this->orderingCutoffs[$template] = OrdersCutoff::where('ordering_template', $template)->first();
        }

        return $this->orderingCutoffs[$template];
    }

    private function availableDatesAt(OrdersCutoff $cutoff, string $template, Carbon $now): array
    {
        $cutoff1 = $this->cutoffDate($now, $cutoff->cutoff_1_day, $cutoff->cutoff_1_time);
        $cutoff2 = $this->cutoffDate($now, $cutoff->cutoff_2_day, $cutoff->cutoff_2_time);
        $isSpecial = $this->usesSpecialWeekOffset($template);

        if ($cutoff1 && $now->lt($cutoff1)) {
            $days = $cutoff->days_covered_1;
            $weekOffset = $isSpecial ? 1 : 0;
        } elseif ($cutoff2 && $now->lt($cutoff2)) {
            $days = $cutoff->days_covered_2;
            $weekOffset = $isSpecial ? 1 : 0;
        } else {
            $days = $cutoff->days_covered_1;
            $weekOffset = $isSpecial ? 2 : 1;
        }

        $startOfWeek = $now->copy()->startOfWeek(Carbon::SUNDAY)->addWeeks($weekOffset);
        $dayMap = ['Sun' => 0, 'Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6];

        return collect(explode(',', (string) $days))
            ->map(fn ($day) => trim($day))
            ->filter(fn ($day) => isset($dayMap[$day]))
            ->map(fn ($day) => $startOfWeek->copy()->addDays($dayMap[$day])->toDateString())
            ->values()
            ->all();
    }

    private function cutoffDate(Carbon $now, ?int $day, ?string $time): ?Carbon
    {
        if (!$day || !$time) {
            return null;
        }

        $dayIndex = $day === 7 ? 0 : $day;

        return $now->copy()->startOfWeek(Carbon::SUNDAY)->addDays($dayIndex)->setTimeFromTimeString($time);
    }

    private function usesSpecialWeekOffset(string $template): bool
    {
        return str_starts_with($template, 'GSI') || in_array($template, self::SPECIAL_WEEK_OFFSET_TEMPLATES, true);
    }

    private function orderRowKey(StoreOrder $order): string
    {
        return $this->scheduledRowKey(
            $this->templateForOrder($order),
            (int) $order->store_branch_id,
            Carbon::parse($order->order_date)->toDateString()
        );
    }

    /**
     * Mark late rows covered by an approved business-rule excuse as Excused and
     * carry the reason, so the report explains why they no longer count.
     */
    private function applyExcuses(Collection $rows, string $ruleKey, string $statusField): Collection
    {
        $lateKeys = $rows->where($statusField, 'No')->pluck('row_key')->filter()->unique()->values();

        if ($lateKeys->isEmpty()) {
            return $rows;
        }

        // SQL Server allows ~2100 parameters per statement.
        $excuses = $lateKeys->chunk(1000)->flatMap(fn ($keys) => \App\Models\RuleExceptionRequest::query()
            ->where('rule_key', $ruleKey)
            ->where('status', \App\Enums\RuleExceptionStatus::APPROVED->value)
            ->whereIn('subject_key', $keys->all())
            ->get(['id', 'subject_key', 'reason_code', 'justification'])
        )->keyBy('subject_key');

        if ($excuses->isEmpty()) {
            return $rows;
        }

        return $rows->map(function (array $row) use ($excuses, $statusField) {
            $excuse = ($row[$statusField] ?? null) === 'No' ? $excuses->get($row['row_key'] ?? '') : null;

            if (! $excuse) {
                return $row;
            }

            $row[$statusField] = self::EXCUSED;
            $row['excuse_request_id'] = $excuse->id;
            $row['excuse_reason'] = config("rule_exceptions.reasons.{$excuse->reason_code}", $excuse->reason_code).': '.$excuse->justification;

            return $row;
        })->values();
    }

    private function scheduledRowKey(string $template, int $storeBranchId, string $date): string
    {
        return implode('|', [$template, $storeBranchId, $date]);
    }

    private function categoryKey(?string $itemCode, ?string $uom, ?string $supplierCode): string
    {
        return strtoupper(trim((string) $itemCode)) . '|'
            . strtoupper(trim((string) $uom)) . '|'
            . strtoupper(trim((string) $supplierCode));
    }

    private function templateForOrder(StoreOrder $order): string
    {
        if ($order->variant === 'mass dts' && str_starts_with((string) $order->remarks, 'Mass DTS Order - ')) {
            return $this->normalizeTemplate(str_replace('Mass DTS Order - ', '', (string) $order->remarks));
        }

        if ($order->supplier?->supplier_code === self::AUTOMATED_COMMIT_SUPPLIER) {
            if ($order->variant === 'mass regular') {
                return self::FRUITS_AND_VEGETABLES_TEMPLATE;
            }

            return $this->normalizeTemplate($order->variant ?: self::FRUITS_AND_VEGETABLES_TEMPLATE);
        }

        return $this->normalizeTemplate($order->supplier?->supplier_code ?: (string) $order->variant);
    }

    /**
     * Fold the umbrella DROPS category into F&V, its only template without a
     * delivery-schedule variant of its own. See DROPS_UMBRELLA_TEMPLATE.
     */
    private function normalizeTemplate(?string $template): string
    {
        $template = (string) $template;

        return strtoupper(trim($template)) === self::DROPS_UMBRELLA_TEMPLATE
            ? self::FRUITS_AND_VEGETABLES_TEMPLATE
            : $template;
    }

    /**
     * Whether a scheduled delivery date without an order is a missed order
     * ("No") rather than an unscheduled date ("No order").
     */
    private function requiresOrderEveryDeliveryDate(string $template): bool
    {
        $normalized = strtoupper(trim($this->normalizeTemplate($template)));

        return str_starts_with($normalized, self::ORDER_REQUIRED_TEMPLATE_PREFIX)
            || in_array($normalized, self::ORDER_REQUIRED_TEMPLATES, true);
    }

    private function supplierCodesForTemplates(array $templates): array
    {
        if (empty($templates)) {
            return Supplier::where('is_active', true)->pluck('supplier_code')->all();
        }

        return collect($templates)
            ->map(fn ($template) => in_array($template, ['FRUITS AND VEGETABLES', 'ICE CREAM', 'SALMON'], true) ? 'DROPS' : $template)
            ->unique()
            ->values()
            ->all();
    }

    private function formatDateRange(Carbon $date): string
    {
        $start = $date->copy()->startOfWeek(Carbon::MONDAY);
        $end = $date->copy()->endOfWeek(Carbon::SUNDAY);

        return $start->format('M') . $start->format('d') . '-' . $end->format('M') . $end->format('d');
    }

    private function displayTemplate(string $template): string
    {
        return $template === 'FRUITS AND VEGETABLES' ? 'F&V' : $template;
    }

    private function displayStore(StoreBranch $branch): string
    {
        $code = $branch->brand_code ? $branch->brand_code . '-' : '';

        return $code . ($branch->branch_code ?: $branch->name);
    }
}
