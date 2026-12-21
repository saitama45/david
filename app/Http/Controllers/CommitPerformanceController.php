<?php

namespace App\Http\Controllers;

use App\Exports\CommitPerformanceExport;
use App\Http\Services\AutoCommitService;
use App\Http\Services\CommitPerformanceService;
use App\Models\StoreBranch;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Reports > Commit Performance: how many of the stores' orders CS committed before the commit
 * cutoff, and how many the system had to auto-commit. Limited to the user's assigned stores.
 */
class CommitPerformanceController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private CommitPerformanceService $performance, private AutoCommitService $autoCommit) {}

    public function index(Request $request)
    {
        // An order just past its cutoff is shown with its result, not as still open.
        $this->autoCommit->runDueForList();

        $filters = $this->filters($request);
        $report = $this->performance->report($filters);
        $result = $filters['result'];
        $orders = $result === '' ? $report['orders'] : $report['orders']->where('result', $result)->values();
        $page = min(max(1, $request->integer('page', 1)), max(1, (int) ceil($orders->count() / self::PER_PAGE)));

        return Inertia::render('Reports/CommitPerformance/Index', [
            'summary' => $report['summary'],
            'weeks' => $report['weeks'],
            'templates' => $report['templates'],
            'stores' => $report['stores'],
            'teams' => $report['teams'],
            'orders' => new LengthAwarePaginator(
                $orders->forPage($page, self::PER_PAGE)->values(),
                $orders->count(),
                self::PER_PAGE,
                $page,
                ['path' => $request->url(), 'query' => $request->query()],
            ),
            'resultLabels' => CommitPerformanceService::RESULTS,
            'target' => $this->performance->target(),
            'trackedFrom' => CommitPerformanceService::trackedFrom()?->timezone('Asia/Manila')->format('M j, Y g:i A'),
            'filters' => [
                ...$filters,
                // Every assigned store is the same as no store filter.
                'store_ids' => $request->has('store_ids') ? $filters['store_ids'] : [],
            ],
            'storeOptions' => $this->assignedStores()->map(fn (StoreBranch $store) => [
                'value' => $store->id,
                'label' => trim("{$store->name} ({$store->brand_code})"),
            ])->values(),
            'templateOptions' => $this->templates()->map(fn (Supplier $supplier) => [
                'value' => $supplier->id,
                'label' => "{$supplier->supplier_code} - {$supplier->name}",
            ])->values(),
        ]);
    }

    public function export(Request $request)
    {
        $this->autoCommit->runDueForList();

        $filters = $this->filters($request);
        $report = $this->performance->report($filters);

        if ($filters['result'] !== '') {
            $report['orders'] = $report['orders']->where('result', $filters['result'])->values();
        }

        return Excel::download(
            new CommitPerformanceExport($report, $filters, $this->performance->target()),
            "commit-performance-{$filters['date_from']}-to-{$filters['date_to']}.xlsx",
        );
    }

    /** @return array{date_from: string, date_to: string, store_ids: list<int>, supplier_ids: list<int>, result: string} */
    private function filters(Request $request): array
    {
        $today = Carbon::today('Asia/Manila');
        $from = $this->day($request->input('date_from')) ?? $today->copy()->startOfMonth()->toDateString();
        $to = $this->day($request->input('date_to')) ?? $today->copy()->endOfMonth()->toDateString();
        $assigned = $this->assignedStores()->pluck('id')->map(fn ($id) => (int) $id);
        $chosen = array_map('intval', (array) $request->input('store_ids', []));
        $result = (string) $request->input('result');

        return [
            'date_from' => min($from, $to),
            'date_to' => max($from, $to),
            'store_ids' => ($chosen === [] ? $assigned : $assigned->intersect($chosen))->values()->all(),
            'supplier_ids' => array_values(array_map('intval', (array) $request->input('supplier_ids', []))),
            'result' => array_key_exists($result, CommitPerformanceService::RESULTS) ? $result : '',
        ];
    }

    private function day($value): ?string
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function assignedStores()
    {
        return once(fn () => auth()->user()->store_branches()->orderBy('name')->get(['store_branches.id', 'name', 'brand_code']));
    }

    private function templates()
    {
        return Supplier::where('is_active', true)->orderBy('supplier_code')->get()
            ->filter(fn (Supplier $supplier) => Supplier::hasCsCommit($supplier->supplier_code));
    }
}
