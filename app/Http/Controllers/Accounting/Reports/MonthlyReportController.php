<?php

namespace App\Http\Controllers\Accounting\Reports;

use App\Http\Controllers\Accounting\Reports\Concerns\BoostsReportQueries;
use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class MonthlyReportController extends Controller
{
    use BoostsReportQueries;

    public function index(Request $request)
    {
        $this->boostReportQueries();

        if (!auth()->user()->can('view monthly report')) {
            abort(403, 'Unauthorized access to this report.');
        }

        $user = Auth::user();
        $company = $user->company;

        $month = (int) $request->get('month', now()->month);
        $year = (int) $request->get('year', now()->year);
        $branchId = $request->get('branch_id', 'all');

        if ($month < 1 || $month > 12) {
            $month = (int) now()->month;
        }
        if ($year < 2000 || $year > 2100) {
            $year = (int) now()->year;
        }

        $branches = $user->branches()
            ->where('branches.company_id', $company->id)
            ->select('branches.id', 'branches.name')
            ->get();

        if ($branches->count() === 1) {
            $branchId = $branches->first()->id;
        } elseif ($branchId === 'all' && $branches->count() <= 1) {
            $branchId = optional($branches->first())->id;
        }

        [$startDate, $endDate] = $this->resolveMonthRange($month, $year);
        $reportData = $this->shouldGenerateReport($request)
            ? $this->getMonthlyReportData($startDate, $endDate, $branchId)
            : [
                'revenues' => [],
                'expenses' => [],
                'bank_balances' => [],
                'summary' => [
                    'total_revenue' => 0,
                    'total_expenses' => 0,
                    'net' => 0,
                    'total_bank_balance' => 0,
                ],
                'start_date' => $startDate,
                'end_date' => $endDate,
                'branch_id' => $branchId,
            ];

        return view('accounting.reports.monthly-report.index', compact(
            'reportData',
            'month',
            'year',
            'branchId',
            'startDate',
            'endDate',
            'branches',
            'user',
            'company'
        ));
    }

    public function export(Request $request)
    {
        $this->boostReportQueries();

        if (!auth()->user()->can('view monthly report')) {
            abort(403, 'Unauthorized access to this report.');
        }

        $user = Auth::user();
        $company = $user->company;

        $month = (int) $request->get('month', now()->month);
        $year = (int) $request->get('year', now()->year);
        $branchId = $request->get('branch_id', 'all');
        $exportType = $request->get('export_type', 'pdf');

        if ($month < 1 || $month > 12) {
            $month = (int) now()->month;
        }
        if ($year < 2000 || $year > 2100) {
            $year = (int) now()->year;
        }

        $branches = $user->branches()
            ->where('branches.company_id', $company->id)
            ->get();

        if ($branches->count() === 1) {
            $branchId = $branches->first()->id;
        }

        [$startDate, $endDate] = $this->resolveMonthRange($month, $year);
        $reportData = $this->getMonthlyReportData($startDate, $endDate, $branchId);
        $periodLabel = Carbon::createFromDate($year, $month, 1)->format('F Y');

        if ($exportType === 'excel') {
            return $this->exportExcel($reportData, $company, $periodLabel, $startDate, $endDate);
        }

        return $this->exportPdf($reportData, $company, $periodLabel, $startDate, $endDate);
    }

    private function resolveMonthRange(int $month, int $year): array
    {
        $start = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    private function getMonthlyReportData(string $startDate, string $endDate, $branchId): array
    {
        $revenues = $this->getAccountTotals($startDate, $endDate, $branchId, ['income', 'revenue'], 'credit');
        $expenses = $this->getAccountTotals($startDate, $endDate, $branchId, ['expenses', 'expense'], 'debit');
        $bankBalances = $this->getBankBalancesAsOf($endDate, $branchId);

        $totalRevenue = $revenues->sum('total');
        $totalExpenses = $expenses->sum('total');
        $totalBankBalance = collect($bankBalances)->sum('balance');

        return [
            'revenues' => $revenues->values()->all(),
            'expenses' => $expenses->values()->all(),
            'bank_balances' => $bankBalances,
            'summary' => [
                'total_revenue' => $totalRevenue,
                'total_expenses' => $totalExpenses,
                'net' => $totalRevenue - $totalExpenses,
                'total_bank_balance' => $totalBankBalance,
            ],
            'start_date' => $startDate,
            'end_date' => $endDate,
            'branch_id' => $branchId,
        ];
    }

    /**
     * Fetch period totals per GL account for the given account classes.
     * Amount sign: increaseNature 'credit' => credits - debits; 'debit' => debits - credits.
     */
    private function getAccountTotals(string $startDate, string $endDate, $branchId, array $classNames, string $increaseNature)
    {
        $user = Auth::user();
        $company = $user->company;

        $assignedBranchIds = $user->branches()
            ->where('branches.company_id', $company->id)
            ->pluck('branches.id')
            ->toArray();

        if (empty($assignedBranchIds)) {
            return collect();
        }

        $query = DB::table('gl_transactions')
            ->join('chart_accounts', 'gl_transactions.chart_account_id', '=', 'chart_accounts.id')
            ->join('account_class_groups', 'chart_accounts.account_class_group_id', '=', 'account_class_groups.id')
            ->join('account_class', 'account_class_groups.class_id', '=', 'account_class.id')
            ->leftJoin('journals', function ($join) {
                $join->on('gl_transactions.transaction_id', '=', 'journals.id')
                    ->where('gl_transactions.transaction_type', '=', 'journal');
            })
            ->where('account_class_groups.company_id', $company->id)
            ->whereBetween('gl_transactions.date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->whereIn('account_class.name', $classNames)
            ->where(function ($q) {
                $q->whereNull('journals.reference_type')
                    ->orWhere('journals.reference_type', '!=', 'Year-End Close');
            });

        if ($branchId === 'all') {
            $query->whereIn('gl_transactions.branch_id', $assignedBranchIds);
        } else {
            $query->where('gl_transactions.branch_id', $branchId)
                ->whereIn('gl_transactions.branch_id', $assignedBranchIds);
        }

        $amountExpr = $increaseNature === 'credit'
            ? "SUM(CASE WHEN gl_transactions.nature = 'credit' THEN gl_transactions.amount ELSE -gl_transactions.amount END)"
            : "SUM(CASE WHEN gl_transactions.nature = 'debit' THEN gl_transactions.amount ELSE -gl_transactions.amount END)";

        return $query->select(
            'chart_accounts.id as account_id',
            'chart_accounts.account_code',
            'chart_accounts.account_name',
            DB::raw("{$amountExpr} as total")
        )
            ->groupBy(
                'chart_accounts.id',
                'chart_accounts.account_code',
                'chart_accounts.account_name'
            )
            ->orderBy('chart_accounts.account_code')
            ->get()
            ->map(function ($row) {
                $row->total = (float) $row->total;
                return $row;
            });
    }

    private function getBankBalancesAsOf(string $asOfDate, $branchId): array
    {
        $user = Auth::user();
        $company = $user->company;

        $assignedBranchIds = $user->branches()
            ->where('branches.company_id', $company->id)
            ->pluck('branches.id')
            ->toArray();

        $banksQuery = DB::table('bank_accounts')
            ->join('chart_accounts', 'bank_accounts.chart_account_id', '=', 'chart_accounts.id')
            ->join('account_class_groups', 'chart_accounts.account_class_group_id', '=', 'account_class_groups.id')
            ->where('account_class_groups.company_id', $company->id)
            ->when(!empty($assignedBranchIds), function ($query) use ($assignedBranchIds) {
                $query->where(function ($q) use ($assignedBranchIds) {
                    $q->where('bank_accounts.is_all_branches', true)
                        ->orWhereIn('bank_accounts.branch_id', $assignedBranchIds);
                });
            })
            ->select(
                'bank_accounts.id',
                'bank_accounts.name as bank_name',
                'bank_accounts.account_number',
                'bank_accounts.chart_account_id',
                'chart_accounts.account_code',
                'chart_accounts.account_name'
            )
            ->orderBy('bank_accounts.name');

        $banks = $banksQuery->get();
        $results = [];

        foreach ($banks as $bank) {
            $balanceQuery = DB::table('gl_transactions')
                ->where('chart_account_id', $bank->chart_account_id)
                ->where('date', '<=', $asOfDate . ' 23:59:59');

            if ($branchId === 'all') {
                if (!empty($assignedBranchIds)) {
                    $balanceQuery->whereIn('branch_id', $assignedBranchIds);
                }
            } elseif ($branchId) {
                $balanceQuery->where('branch_id', $branchId);
            }

            $balance = (float) ($balanceQuery->selectRaw('
                COALESCE(SUM(CASE WHEN nature = "debit" THEN amount ELSE 0 END), 0) -
                COALESCE(SUM(CASE WHEN nature = "credit" THEN amount ELSE 0 END), 0) as balance
            ')->value('balance') ?? 0);

            if (abs($balance) < 0.00001) {
                continue;
            }

            $results[] = [
                'id' => $bank->id,
                'bank_name' => $bank->bank_name,
                'account_number' => $bank->account_number,
                'account_code' => $bank->account_code,
                'account_name' => $bank->account_name,
                'balance' => $balance,
            ];
        }

        return $results;
    }

    private function exportPdf(array $reportData, $company, string $periodLabel, string $startDate, string $endDate)
    {
        $pdf = Pdf::loadView('accounting.reports.monthly-report.pdf', compact(
            'reportData',
            'company',
            'periodLabel',
            'startDate',
            'endDate'
        ))->setPaper('a4', 'landscape');

        $filename = 'monthly_report_' . str_replace(' ', '_', strtolower($periodLabel)) . '.pdf';

        return $pdf->download($filename);
    }

    private function exportExcel(array $reportData, $company, string $periodLabel, string $startDate, string $endDate)
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Monthly Report');

        $sheet->setCellValue('A1', 'MONTHLY ACCOUNTING REPORT');
        $sheet->mergeCells('A1:D1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);

        $sheet->setCellValue('A2', 'Company: ' . ($company->name ?? ''));
        $sheet->setCellValue('A3', 'Period: ' . $periodLabel);
        $sheet->setCellValue('A4', 'From: ' . $startDate . '  To: ' . $endDate);

        $summary = $reportData['summary'];
        $row = 6;
        $sheet->fromArray(['Section', 'Account Code', 'Account Name', 'Amount'], null, 'A' . $row);
        $sheet->getStyle('A' . $row . ':D' . $row)->getFont()->setBold(true);
        $row++;

        $sheet->setCellValue('A' . $row, 'REVENUE');
        $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        $row++;

        foreach ($reportData['revenues'] as $account) {
            $sheet->setCellValue('A' . $row, 'Revenue');
            $sheet->setCellValue('B' . $row, $account->account_code);
            $sheet->setCellValue('C' . $row, $account->account_name);
            $sheet->setCellValue('D' . $row, $account->total);
            $row++;
        }
        $sheet->setCellValue('C' . $row, 'Total Revenue');
        $sheet->setCellValue('D' . $row, $summary['total_revenue']);
        $sheet->getStyle('C' . $row . ':D' . $row)->getFont()->setBold(true);
        $row += 2;

        $sheet->setCellValue('A' . $row, 'EXPENSES');
        $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        $row++;

        foreach ($reportData['expenses'] as $account) {
            $sheet->setCellValue('A' . $row, 'Expense');
            $sheet->setCellValue('B' . $row, $account->account_code);
            $sheet->setCellValue('C' . $row, $account->account_name);
            $sheet->setCellValue('D' . $row, $account->total);
            $row++;
        }
        $sheet->setCellValue('C' . $row, 'Total Expenses');
        $sheet->setCellValue('D' . $row, $summary['total_expenses']);
        $sheet->getStyle('C' . $row . ':D' . $row)->getFont()->setBold(true);
        $row++;
        $sheet->setCellValue('C' . $row, 'Net (Revenue − Expenses)');
        $sheet->setCellValue('D' . $row, $summary['net']);
        $sheet->getStyle('C' . $row . ':D' . $row)->getFont()->setBold(true);
        $row += 2;

        $sheet->setCellValue('A' . $row, 'BANK BALANCES AS AT ' . $endDate);
        $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        $row++;
        $sheet->fromArray(['Bank Name', 'Account Number', 'GL Code', 'GL Account', 'Balance'], null, 'A' . $row);
        $sheet->getStyle('A' . $row . ':E' . $row)->getFont()->setBold(true);
        $row++;

        foreach ($reportData['bank_balances'] as $bank) {
            $sheet->setCellValue('A' . $row, $bank['bank_name']);
            $sheet->setCellValue('B' . $row, $bank['account_number']);
            $sheet->setCellValue('C' . $row, $bank['account_code']);
            $sheet->setCellValue('D' . $row, $bank['account_name']);
            $sheet->setCellValue('E' . $row, $bank['balance']);
            $row++;
        }
        $sheet->setCellValue('D' . $row, 'Total Bank Balance');
        $sheet->setCellValue('E' . $row, $summary['total_bank_balance']);
        $sheet->getStyle('D' . $row . ':E' . $row)->getFont()->setBold(true);

        foreach (range('A', 'E') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $filename = 'monthly_report_' . str_replace(' ', '_', strtolower($periodLabel)) . '.xlsx';
        $tempFile = tempnam(sys_get_temp_dir(), 'monthly_report_');
        $writer->save($tempFile);

        return response()->download($tempFile, $filename)->deleteFileAfterSend(true);
    }
}
