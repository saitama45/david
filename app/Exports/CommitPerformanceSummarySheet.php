<?php

namespace App\Exports;

use App\Http\Services\CommitPerformanceService;
use App\Support\ReportNumber;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// WithStrictNullComparison: a count of zero is written as 0, not left as an empty cell.
class CommitPerformanceSummarySheet implements FromArray, ShouldAutoSize, WithColumnFormatting, WithStrictNullComparison, WithStyles, WithTitle
{
    /** @var list<int> rows holding column headings */
    private array $headingRows = [];

    public function __construct(private array $report, private array $filters, private ?float $target) {}

    public function title(): string
    {
        return 'Summary';
    }

    public function array(): array
    {
        $day = fn (string $date) => Carbon::parse($date)->format('M j, Y');
        $rows = [
            ['Commit Performance'],
            ['Delivery dates '.$day($this->filters['date_from']).' to '.$day($this->filters['date_to']).', generated '.now('Asia/Manila')->format('M j, Y g:i A')],
            ['Target: '.($this->target === null ? 'not set' : ReportNumber::format($this->target).'%')],
        ];

        foreach ([
            'Total' => [['name' => 'All orders'] + $this->report['summary']],
            'Week of Delivery' => $this->report['weeks'],
            'Ordering Template' => $this->report['templates'],
            'Store' => $this->report['stores'],
            'Team' => $this->report['teams'],
        ] as $heading => $lines) {
            $rows[] = ['']; // an empty array would be dropped, not written as a blank row
            $rows[] = [$heading, 'Commit Rate', 'Commits Due', ...array_values(CommitPerformanceService::RESULTS)];
            $this->headingRows[] = count($rows);

            foreach ($lines as $line) {
                $rows[] = [
                    $line['name'],
                    $line['rate'] ?? 'N/A',
                    $line['due'],
                    ...array_map(fn (string $result) => $line[$result], array_keys(CommitPerformanceService::RESULTS)),
                ];
            }
        }

        return $rows;
    }

    public function columnFormats(): array
    {
        return ['B' => ReportNumber::EXCEL_PERCENT];
    }

    public function styles(Worksheet $sheet): array
    {
        $styles = [1 => ['font' => ['bold' => true, 'size' => 14]]];

        foreach ($this->headingRows as $row) {
            $styles["A{$row}:J{$row}"] = [
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E5E7EB']],
            ];
        }

        return $styles;
    }
}
