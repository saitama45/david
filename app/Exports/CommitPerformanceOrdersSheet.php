<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// WithStrictNullComparison: a count of zero is written as 0, not left as an empty cell.
class CommitPerformanceOrdersSheet implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(private Collection $orders) {}

    public function title(): string
    {
        return 'Orders';
    }

    public function collection(): Collection
    {
        return $this->orders;
    }

    public function headings(): array
    {
        return [
            'Delivery Date', 'Order #', 'Store', 'Ordering Template', 'Reached CS', 'Commit Cutoff', 'Last CS Commit',
            'Items', 'Committed by CS', 'Auto-Committed', 'Result', 'Not on Time: Team',
        ];
    }

    public function map($order): array
    {
        return [
            $order['delivery_date'],
            $order['order_number'],
            $order['store'],
            $order['template'],
            $order['reached_cs'] ?? '',
            $order['cutoff'],
            $order['last_cs_commit'] ?? '',
            $order['lines'],
            $order['cs'],
            $order['auto'],
            $order['result_label'].($order['overdue_approval'] ? ' (past the cutoff)' : ''),
            implode(', ', $order['missed_by']),
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => [
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E5E7EB']],
        ]];
    }
}
