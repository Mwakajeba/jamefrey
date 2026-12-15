<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Carbon\Carbon;

class CustomerStatementExport implements FromCollection, WithHeadings, WithMapping, WithStyles, WithTitle
{
    protected $customer;
    protected $transactions;
    protected $dateFrom;
    protected $dateTo;
    protected $company;

    public function __construct($customer, $transactions, $dateFrom, $dateTo, $company = null)
    {
        $this->customer = $customer;
        $this->transactions = $transactions;
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->company = $company;
    }

    public function collection()
    {
        return $this->transactions;
    }

    public function headings(): array
    {
        return [
            'Date',
            'Type',
            'Reference',
            'Reference No.',
            'Description',
            'Currency',
            'Invoiced',
            'Paid',
            'Balance'
        ];
    }

    public function map($transaction): array
    {
        $invoiced = '';
        $paid = '';
        $currency = $transaction->currency ?? 'TZS';

        if ($transaction->type === 'invoice') {
            $invoiced = number_format((float) $transaction->amount, 2);
        } elseif ($transaction->type === 'payment' || $transaction->type === 'credit_note') {
            $paid = number_format((float) $transaction->amount, 2);
        }

        return [
            $transaction->date->format('Y-m-d'),
            $transaction->type,
            $transaction->reference ?? '',
            $transaction->reference_no ?? '',
            $transaction->description ?? '',
            $currency,
            $invoiced,
            $paid,
            number_format((float) ($transaction->running_balance ?? 0), 2),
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
        return 'Customer Statement - ' . $this->customer->name;
    }
}
