<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** The Commit Performance report: its Summary (totals and breakdowns) and the Orders behind it. */
class CommitPerformanceExport implements WithMultipleSheets
{
    use Exportable;

    public function __construct(private array $report, private array $filters, private ?float $target) {}

    public function sheets(): array
    {
        return [
            new CommitPerformanceSummarySheet($this->report, $this->filters, $this->target),
            new CommitPerformanceOrdersSheet($this->report['orders']),
        ];
    }
}
