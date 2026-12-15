<?php

namespace App\Exports;

use App\Models\Sales\Delivery;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DeliveryNoteExport implements FromCollection, WithHeadings, WithMapping, WithStyles, WithTitle
{
    protected Delivery $delivery;
    protected int $rowNumber = 0;

    public function __construct(Delivery $delivery)
    {
        $this->delivery = $delivery;
    }

    public function collection()
    {
        return $this->delivery->items;
    }

    public function headings(): array
    {
        return [
            'SN',
            'Name',
            'Qty',
            'Amount',
        ];
    }

    public function map($item): array
    {
        $this->rowNumber++;

        return [
            $this->rowNumber,
            $item->item_name,
            number_format($item->quantity, 2, '.', '') . ($item->unit_of_measure ? ' ' . $item->unit_of_measure : ''),
            number_format($item->line_total, 2, '.', ''),
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public function title(): string
    {
        return 'Delivery Items';
    }
}
