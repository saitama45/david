<?php

namespace App\Http\Controllers;

use App\Exports\AdoptionRateTrackingExport;
use App\Http\Services\AdoptionRateTrackingService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class AdoptionRateTrackingController extends Controller
{
    public function __construct(private AdoptionRateTrackingService $service)
    {
    }

    public function index(Request $request)
    {
        $filters = $request->only([
            'date_from',
            'date_to',
            'store_ids',
            'ordering_templates',
            'search',
            'per_page',
            'tab',
        ]);

        $data = $this->service->getReportData($filters, $request->user());
        $options = $this->service->getFilterOptions($request->user());
        $guidance = app(\App\Http\Services\WorkflowGuidanceService::class);
        $pageRows = $data['rows']->getCollection();
        $metrics = $data['workflow_metrics'] ?? [];
        $data['rows']->setCollection($pageRows->map(fn ($row) => $row + [
            'next_actions' => $guidance->reportActions($request->user(), $data['filters']['tab'], $row),
        ]));


        return Inertia::render('Reports/AdoptionRateTracking/Index', [
            'workflowMetrics' => $metrics,
            'rows' => $data['rows'],
            'totals' => $data['totals'],
            'filters' => $data['filters'],
            'stores' => $options['stores'],
            'assignedStoreIds' => $options['assignedStoreIds'],
            'orderingTemplates' => $options['orderingTemplates'],
            'tabs' => $this->tabs(),
            'canEditRemarks' => $request->user()->can('edit adoption rate tracking remarks'),
        ]);
    }

    public function export(Request $request)
    {
        // Every cell of the sheet is held in memory, and writing the file needs a
        // 16MB buffer on top; production's default limit is 128MB.
        ini_set('memory_limit', '1024M');

        $filters = $request->only([
            'date_from',
            'date_to',
            'store_ids',
            'ordering_templates',
            'search',
            'per_page',
            'tab',
        ]);

        $tab = $this->service->resolveTab($filters);
        $data = $this->service->getReportData($filters, $request->user(), false);
        // Named after the tab's label, not its key: the keys keep the tabs' old names.
        $label = collect($this->tabs())->firstWhere('key', $tab)['label'] ?? $tab;

        return Excel::download(
            new AdoptionRateTrackingExport($data['rows'], $tab),
            'adoption-rate-tracking-' . Str::slug($label) . '-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    public function updateRemark(Request $request)
    {
        $validated = $request->validate([
            'tab_key' => ['required', 'string', 'in:ordering_timeliness,commit_order_timeliness,delivery_logging_timeliness,sales_upload_timeliness,wastage_upload_timeliness,overall_adoption_rate'],
            'ordering_template' => ['required', 'string', 'max:255'],
            'store_branch_id' => ['required', 'integer', 'exists:store_branches,id'],
            'delivery_date' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $remark = $this->service->saveRemark($validated, $request->user());

        return response()->json([
            'remarks' => $remark->remarks,
        ]);
    }

    private function tabs(): array
    {
        return [
            ['key' => 'ordering_timeliness', 'label' => 'Order Placement', 'enabled' => true],
            ['key' => 'commit_order_timeliness', 'label' => 'Order Commitment', 'enabled' => true],
            ['key' => 'delivery_logging_timeliness', 'label' => 'Order Receiving', 'enabled' => true],
            ['key' => 'sales_upload_timeliness', 'label' => 'Sales Uploading', 'enabled' => true],
            ['key' => 'wastage_upload_timeliness', 'label' => 'Wastage Uploading', 'enabled' => true],
            ['key' => 'overall_adoption_rate', 'label' => 'Overall Adoption Rate', 'enabled' => true],
        ];
    }
}
