<?php

namespace App\Exports;

use App\Models\User;
use App\Models\Wastage;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The Wastage Record list as Excel, one row per item of each record. The two cost columns are
 * left out for a user who may not see costs on the page (`view cost wastage record`).
 *
 * Widths are fixed, not auto-sized: measuring every cell is what makes a full export slow.
 */
class WastageExport implements FromCollection, WithColumnWidths, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    private const COST_COLUMNS = ['Cost per Unit', 'Total Cost'];

    /** Column heading => width, in the order of the sheet. */
    private array $columns = [
        'Wastage No' => 20,
        'Store Branch' => 28,
        'Item Code' => 15,
        'Item Description' => 40,
        'Wastage Quantity' => 18,
        'UoM' => 12,
        'Cost per Unit' => 15,
        'Total Cost' => 15,
        'Wastage Reason' => 25,
        'Remarks' => 30,
        'Status' => 18,
        'Wastage Date' => 14,
        'Encoded Date' => 22,
        'Encoded By' => 24,
        'Approved Level 1 Date' => 24,
        'Approved Level 1 By' => 24,
        'Approved Level 2 Date' => 24,
        'Approved Level 2 By' => 24,
        'Cancelled Date' => 22,
        'Cancelled By' => 24,
    ];

    /** @param  Collection<int, Wastage>  $data */
    public function __construct(private Collection $data, bool $canViewCost)
    {
        if (! $canViewCost) {
            $this->columns = array_diff_key($this->columns, array_flip(self::COST_COLUMNS));
        }
    }

    public function collection()
    {
        return $this->data;
    }

    public function headings(): array
    {
        return array_keys($this->columns);
    }

    /** @param  Wastage  $wastage */
    public function map($wastage): array
    {
        // The SAP item, or - a Sub-Prep or finished good line - the POS item under the same keys.
        $item = $wastage->lineItem();
        $date = fn (?CarbonInterface $date) => $date?->format('m/d/Y h:i A') ?? '';
        $name = fn (?User $user) => trim((string) $user?->full_name);

        $values = [
            'Wastage No' => $wastage->wastage_no,
            'Store Branch' => $wastage->storeBranch?->name ?? 'Unknown Store',
            'Item Code' => $item['ItemCode'] ?? '',
            'Item Description' => $item['ItemDescription'] ?? '',
            'Wastage Quantity' => (float) $wastage->wastage_qty,
            // The unit the quantity is in, as on the record: 2 PACK(100), never 2 PC.
            'UoM' => $item['AltUOM'] ?? $item['BaseUOM'] ?? '',
            'Cost per Unit' => (float) $wastage->cost,
            'Total Cost' => (float) $wastage->total_cost,
            'Wastage Reason' => $wastage->reason ?? '',
            'Remarks' => $wastage->remarks ?? '',
            'Status' => $wastage->status_label,
            'Wastage Date' => ($wastage->wastage_date ?? $wastage->created_at)?->format('m/d/Y') ?? '',
            'Encoded Date' => $date($wastage->created_at),
            'Encoded By' => $name($wastage->encoder),
            'Approved Level 1 Date' => $date($wastage->approved_level1_date),
            'Approved Level 1 By' => $name($wastage->approver1),
            'Approved Level 2 Date' => $date($wastage->approved_level2_date),
            'Approved Level 2 By' => $name($wastage->approver2),
            'Cancelled Date' => $date($wastage->cancelled_date),
            'Cancelled By' => $name($wastage->canceller),
        ];

        return array_map(fn (string $heading) => $values[$heading], $this->headings());
    }

    public function columnWidths(): array
    {
        $widths = [];
        foreach ($this->columns as $heading => $width) {
            $widths[$this->letter($heading)] = $width;
        }

        return $widths;
    }

    public function styles(Worksheet $sheet)
    {
        $last = Coordinate::stringFromColumnIndex(count($this->columns));

        $sheet->getStyle("A1:{$last}1")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFB6C1']],
            'font' => ['bold' => true, 'size' => 12],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->freezePane('A2');

        // As the page prints them: quantities with three decimals, costs with two.
        $formats = ['Wastage Quantity' => '#,##0.000'] + array_fill_keys(self::COST_COLUMNS, '#,##0.00');
        $lastRow = max(2, $sheet->getHighestRow());
        foreach (array_intersect_key($formats, $this->columns) as $heading => $format) {
            $column = $this->letter($heading);
            $sheet->getStyle("{$column}2:{$column}{$lastRow}")->getNumberFormat()->setFormatCode($format);
        }
        foreach (['Wastage Reason', 'Remarks'] as $heading) {
            $column = $this->letter($heading);
            $sheet->getStyle("{$column}2:{$column}{$lastRow}")->getAlignment()->setWrapText(true);
        }
    }

    private function letter(string $heading): string
    {
        return Coordinate::stringFromColumnIndex(array_search($heading, $this->headings(), true) + 1);
    }
}
