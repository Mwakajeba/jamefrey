<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Sales\SalesInvoice;
use App\Models\Sales\SalesInvoiceItem;
use App\Models\Sales\CreditNote;
use App\Models\Sales\CreditNoteItem;
use App\Models\Sales\DeliveryNote;
use App\Models\Sales\DeliveryItem;
use App\Models\Sales\PosSale;
use App\Models\Sales\PosSaleItem;
use App\Models\Sales\CashSale;
use App\Models\Sales\CashSaleItem;
use App\Models\Customer;
use App\Models\Inventory\Item as InventoryItem;
use App\Models\Branch;
use App\Models\User;
use App\Models\ChartAccount;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\Receipt;
use App\Services\Sales\SalesReportAggregator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;

class SalesReportController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'require.branch', 'company.scope']);
        SalesReportAggregator::boost();
    }

    /**
     * Get user's accessible branches for filtering
     */
    private function getUserAccessibleBranches()
    {
        $user = auth()->user();
        
        // Get all branches for the user's company (like in ChangeBranchController)
        $branches = Branch::where('company_id', $user->company_id)->get();
        
        // If user has only one branch, return just that branch
        if ($branches->count() === 1) {
            return $branches;
        }
        
        // If user has multiple branches, add "All Branches" option
        $allBranchesOption = (object) [
            'id' => 'all',
            'name' => 'All Branches',
            'company_id' => $user->company_id
        ];
        
        return $branches->prepend($allBranchesOption);
    }

    /**
     * Apply branch filtering to a query
     */
    private function applyBranchFilter($query, $branchId)
    {
        // Handle "all" branches selection
        if ($branchId === 'all') {
            $user = auth()->user();
            $companyBranches = Branch::where('company_id', $user->company_id)->pluck('id')->toArray();
            $query->whereIn('branch_id', $companyBranches);
        } else {
            $query->where('branch_id', $branchId);
        }
        
        return $query;
    }

    /**
     * Default branch filter for customer statement (matches customerStatement()).
     */
    private function defaultCustomerStatementBranchId(): mixed
    {
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();

        return $userBranches->count() > 1 ? 'all' : ($sessionBranchId ?? $userBranchId);
    }

    private function customerStatementOpeningBalance(int $customerId, Carbon $dateFrom, $branchId): float
    {
        $invoicesQuery = SalesInvoice::where('customer_id', $customerId)
            ->where('invoice_date', '<', $dateFrom)
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($invoicesQuery, $branchId);

        $totalInvoiced = (float) (clone $invoicesQuery)->sum('total_amount');

        $invoiceNumbers = (clone $invoicesQuery)->pluck('invoice_number')->filter()->unique()->values()->all();
        $invoiceIdStrings = (clone $invoicesQuery)->pluck('id')->map(fn ($id) => (string) $id)->all();

        $totalPayments = $this->customerStatementPaymentsTotalForInvoices($invoiceNumbers, $invoiceIdStrings, $dateFrom);

        $creditNotesQuery = CreditNote::where('customer_id', $customerId)
            ->where('credit_note_date', '<', $dateFrom)
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($creditNotesQuery, $branchId);
        $totalCreditNotes = (float) $creditNotesQuery->sum('total_amount');

        return max(0, round($totalInvoiced - $totalPayments - $totalCreditNotes, 2));
    }

    /**
     * Sum receipts, payment vouchers, and cash-deposit journal payments for invoices before a cutoff date.
     */
    private function customerStatementPaymentsTotalForInvoices(array $invoiceNumbers, array $invoiceIdStrings, Carbon $beforeDate): float
    {
        if (empty($invoiceNumbers) && empty($invoiceIdStrings)) {
            return 0.0;
        }

        $receiptTotal = (float) Receipt::query()
            ->where('reference_type', 'sales_invoice')
            ->where('date', '<', $beforeDate)
            ->where(function ($query) use ($invoiceNumbers, $invoiceIdStrings) {
                $query->whereIn('reference_number', $invoiceNumbers)
                    ->orWhereIn('reference', $invoiceIdStrings)
                    ->orWhereIn('reference', $invoiceNumbers);
            })
            ->sum('amount');

        $paymentTotal = (float) Payment::query()
            ->where('reference_type', 'sales_invoice')
            ->where('date', '<', $beforeDate)
            ->whereIn('reference', $invoiceNumbers)
            ->sum('amount');

        $journalTotal = (float) Journal::query()
            ->where('reference_type', 'sales_invoice_payment')
            ->where('date', '<', $beforeDate)
            ->whereIn('reference', $invoiceNumbers)
            ->with('items')
            ->get()
            ->sum(fn (Journal $journal) => (float) $journal->items->where('nature', 'debit')->sum('amount'));

        return $receiptTotal + $paymentTotal + $journalTotal;
    }

    private function customerStatementCustomerInvoices(int $customerId, $branchId)
    {
        $query = SalesInvoice::where('customer_id', $customerId)
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($query, $branchId);

        return $query->get();
    }

    /**
     * Sum payments recorded in the statement period for all of the customer's invoices.
     */
    private function customerStatementPeriodPaymentsTotal(int $customerId, Carbon $dateFrom, Carbon $dateTo, $branchId): float
    {
        $invoices = $this->customerStatementCustomerInvoices($customerId, $branchId);
        $invoiceNumbers = $invoices->pluck('invoice_number')->filter()->unique()->values()->all();
        $invoiceIdStrings = $invoices->pluck('id')->map(fn ($id) => (string) $id)->all();

        if (empty($invoiceNumbers) && empty($invoiceIdStrings)) {
            return 0.0;
        }

        $receiptTotal = (float) Receipt::query()
            ->where('reference_type', 'sales_invoice')
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->where(function ($query) use ($invoiceNumbers, $invoiceIdStrings) {
                $query->whereIn('reference_number', $invoiceNumbers)
                    ->orWhereIn('reference', $invoiceIdStrings)
                    ->orWhereIn('reference', $invoiceNumbers);
            })
            ->sum('amount');

        $paymentTotal = (float) Payment::query()
            ->where('reference_type', 'sales_invoice')
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->whereIn('reference', $invoiceNumbers)
            ->sum('amount');

        $journalTotal = (float) Journal::query()
            ->where('reference_type', 'sales_invoice_payment')
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->whereIn('reference', $invoiceNumbers)
            ->with('items')
            ->get()
            ->sum(fn (Journal $journal) => (float) $journal->items->where('nature', 'debit')->sum('amount'));

        return $receiptTotal + $paymentTotal + $journalTotal;
    }

    private function customerStatementResolveInvoiceNumber($reference, $referenceNumber, $invoicesByNumber, $invoicesById): ?string
    {
        if ($referenceNumber && isset($invoicesByNumber[$referenceNumber])) {
            return $referenceNumber;
        }

        if ($referenceNumber) {
            return $referenceNumber;
        }

        if ($reference && isset($invoicesByNumber[$reference])) {
            return $reference;
        }

        if ($reference && isset($invoicesById[(int) $reference])) {
            return $invoicesById[(int) $reference]->invoice_number;
        }

        return is_string($reference) && str_starts_with($reference, 'INV') ? $reference : null;
    }

    /**
     * Compute cumulative outstanding (unpaid) balance per transaction row.
     */
    private function applyCustomerStatementRunningBalances($transactions, float $openingBalance)
    {
        $runningBalance = $openingBalance;

        return $transactions->map(function ($transaction) use (&$runningBalance) {
            if ($transaction->type === 'invoice') {
                $runningBalance += (float) $transaction->amount;
            } elseif ($transaction->type === 'payment' || $transaction->type === 'credit_note') {
                $runningBalance -= (float) $transaction->amount;
            }

            $transaction->running_balance = round($runningBalance, 2);

            return $transaction;
        });
    }

    private function customerStatementClosingBalance($transactions, float $openingBalance): float
    {
        if ($transactions->isEmpty()) {
            return $openingBalance;
        }

        $last = $transactions->last();

        return (float) ($last->running_balance ?? $openingBalance);
    }

    /**
     * Build statement transactions: period invoices, period payments, and credit notes.
     *
     * @return array{transactions: \Illuminate\Support\Collection, invoices: \Illuminate\Support\Collection, creditNotes: \Illuminate\Support\Collection}
     */
    private function buildCustomerStatementCore(int $customerId, Carbon $dateFrom, Carbon $dateTo, $branchId): array
    {
        $invoicesQuery = SalesInvoice::where('customer_id', $customerId)
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($invoicesQuery, $branchId);
        $invoices = $invoicesQuery->orderBy('invoice_date')->get();

        $allInvoices = $this->customerStatementCustomerInvoices($customerId, $branchId);
        $invoiceNumbers = $allInvoices->pluck('invoice_number')->filter()->unique()->values()->all();
        $invoiceIdStrings = $allInvoices->pluck('id')->map(fn ($id) => (string) $id)->all();
        $invoicesByNumber = $allInvoices->keyBy('invoice_number');
        $invoicesById = $allInvoices->keyBy('id');

        $creditNotesQuery = CreditNote::where('customer_id', $customerId)
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($creditNotesQuery, $branchId);
        $creditNotes = $creditNotesQuery->orderBy('credit_note_date')->get();

        $transactions = collect();

        foreach ($invoices as $invoice) {
            $invoiceCurrency = $invoice->currency ?? 'TZS';
            $transactions->push((object) [
                'date' => $invoice->invoice_date,
                'reference' => $invoice->invoice_number,
                'reference_id' => $invoice->id,
                'reference_no' => $invoice->reference_no ?? '',
                'description' => 'Invoice - ' . $invoice->invoice_number,
                'amount' => $invoice->total_amount,
                'currency' => $invoiceCurrency,
                'type' => 'invoice',
                'invoice_id' => $invoice->id,
            ]);
        }

        if (! empty($invoiceNumbers) || ! empty($invoiceIdStrings)) {
            $receipts = Receipt::query()
                ->where('reference_type', 'sales_invoice')
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->where(function ($query) use ($invoiceNumbers, $invoiceIdStrings) {
                    $query->whereIn('reference_number', $invoiceNumbers)
                        ->orWhereIn('reference', $invoiceIdStrings)
                        ->orWhereIn('reference', $invoiceNumbers);
                })
                ->orderBy('date')
                ->get();

            foreach ($receipts as $receipt) {
                $invoiceNumber = $this->customerStatementResolveInvoiceNumber(
                    $receipt->reference,
                    $receipt->reference_number,
                    $invoicesByNumber,
                    $invoicesById
                );
                $transactions->push((object) [
                    'date' => $receipt->date,
                    'reference' => $receipt->reference_number ?? 'RCP-' . $receipt->id,
                    'reference_id' => $receipt->id,
                    'reference_no' => $receipt->reference_number ?? '',
                    'description' => 'Payment - ' . ($receipt->description ?? 'Receipt for Invoice #' . ($invoiceNumber ?? 'N/A')),
                    'amount' => $receipt->amount,
                    'currency' => $receipt->currency ?? ($invoiceNumber && isset($invoicesByNumber[$invoiceNumber]) ? $invoicesByNumber[$invoiceNumber]->currency : 'TZS'),
                    'type' => 'payment',
                    'payment_source' => 'receipt',
                    'invoice_id' => $invoiceNumber ? ($invoicesByNumber[$invoiceNumber]->id ?? null) : null,
                ]);
            }

            $payments = Payment::query()
                ->where('reference_type', 'sales_invoice')
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->whereIn('reference', $invoiceNumbers)
                ->orderBy('date')
                ->get();

            foreach ($payments as $payment) {
                $invoiceNumber = $payment->reference;
                $transactions->push((object) [
                    'date' => $payment->date,
                    'reference' => $payment->reference_number ?? 'PAY-' . $payment->id,
                    'reference_id' => $payment->id,
                    'reference_no' => $payment->reference_number ?? '',
                    'description' => 'Payment - ' . ($payment->description ?? 'Payment for Invoice #' . ($invoiceNumber ?? 'N/A')),
                    'amount' => $payment->amount,
                    'currency' => $payment->currency ?? ($invoiceNumber && isset($invoicesByNumber[$invoiceNumber]) ? $invoicesByNumber[$invoiceNumber]->currency : 'TZS'),
                    'type' => 'payment',
                    'payment_source' => 'voucher',
                    'invoice_id' => $invoiceNumber ? ($invoicesByNumber[$invoiceNumber]->id ?? null) : null,
                ]);
            }

            $journals = Journal::query()
                ->where('reference_type', 'sales_invoice_payment')
                ->whereBetween('date', [$dateFrom, $dateTo])
                ->whereIn('reference', $invoiceNumbers)
                ->with('items')
                ->orderBy('date')
                ->get();

            foreach ($journals as $journal) {
                $amount = (float) $journal->items->where('nature', 'debit')->sum('amount');
                if ($amount <= 0) {
                    continue;
                }

                $invoiceNumber = $journal->reference;
                $invoice = $invoiceNumber ? ($invoicesByNumber[$invoiceNumber] ?? null) : null;
                if ($invoice && (int) $journal->branch_id !== (int) $invoice->branch_id) {
                    continue;
                }

                $transactions->push((object) [
                    'date' => $journal->date,
                    'reference' => 'JRN-' . $journal->id,
                    'reference_id' => $journal->id,
                    'reference_no' => '',
                    'description' => 'Payment - ' . ($journal->description ?? 'Cash deposit payment for Invoice #' . ($invoiceNumber ?? 'N/A')),
                    'amount' => $amount,
                    'currency' => $invoice->currency ?? 'TZS',
                    'type' => 'payment',
                    'payment_source' => 'journal_cash_deposit',
                    'invoice_id' => $invoice?->id,
                ]);
            }
        }

        foreach ($creditNotes as $creditNote) {
            $transactions->push((object) [
                'date' => $creditNote->credit_note_date,
                'reference' => $creditNote->credit_note_number,
                'reference_id' => $creditNote->id,
                'reference_no' => $creditNote->reference_no ?? '',
                'description' => 'Credit Note - ' . $creditNote->credit_note_number,
                'amount' => $creditNote->total_amount,
                'currency' => $creditNote->currency ?? 'TZS',
                'type' => 'credit_note',
            ]);
        }

        $typeOrder = ['invoice' => 0, 'payment' => 1, 'credit_note' => 2];
        $transactions = $transactions
            ->sortBy(fn ($transaction) => [
                Carbon::parse($transaction->date)->timestamp,
                $typeOrder[$transaction->type] ?? 9,
                $transaction->reference_id ?? 0,
            ])
            ->values();

        return [
            'transactions' => $transactions,
            'invoices' => $invoices,
            'creditNotes' => $creditNotes,
        ];
    }

    /**
     * Batch-load receipts for customer statement invoices (receipts() is not an Eloquent relation).
     */
    private function attachReceiptsToInvoices($invoices): void
    {
        if ($invoices->isEmpty()) {
            return;
        }

        $invoiceNumbers = $invoices->pluck('invoice_number')->filter()->unique()->values()->all();
        $invoiceIdStrings = $invoices->pluck('id')->map(fn ($id) => (string) $id)->all();
        $invoiceIdsByNumber = $invoices->keyBy('invoice_number')->map->id;
        $validInvoiceIds = $invoices->pluck('id')->flip();

        $allReceipts = Receipt::query()
            ->where('reference_type', 'sales_invoice')
            ->where(function ($query) use ($invoiceNumbers, $invoiceIdStrings) {
                $query->whereIn('reference_number', $invoiceNumbers)
                    ->orWhereIn('reference', $invoiceIdStrings)
                    ->orWhereIn('reference', $invoiceNumbers);
            })
            ->with('bankAccount')
            ->get();

        $receiptsByInvoiceId = [];

        foreach ($allReceipts as $receipt) {
            $invoiceId = null;

            if ($receipt->reference_number && isset($invoiceIdsByNumber[$receipt->reference_number])) {
                $invoiceId = $invoiceIdsByNumber[$receipt->reference_number];
            } elseif (isset($validInvoiceIds[(int) $receipt->reference])) {
                $invoiceId = (int) $receipt->reference;
            } elseif ($receipt->reference && isset($invoiceIdsByNumber[$receipt->reference])) {
                $invoiceId = $invoiceIdsByNumber[$receipt->reference];
            }

            if ($invoiceId) {
                $receiptsByInvoiceId[$invoiceId][] = $receipt;
            }
        }

        foreach ($invoices as $invoice) {
            $invoice->setRelation('receipts', collect($receiptsByInvoiceId[$invoice->id] ?? []));
        }
    }

    public function index()
    {
        $this->authorize('view sales reports');
        return view('sales.reports.index');
    }

    public function salesSummary(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $customerId = $request->get('customer_id');
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $groupBy = $request->get('group_by', 'day'); // day, week, month, year

        // Ensure Carbon instances
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $summaryData = $this->buildSalesSummaryData($dateFrom, $dateTo, $branchId, $customerId, $groupBy);

        $customers = Customer::where('company_id', auth()->user()->company_id)
            ->when($branchId && $branchId !== 'all', function($q) use ($branchId) { 
                $q->where('branch_id', $branchId); 
            })
            ->select('id', 'name')
            ->orderBy('name')
            ->get();
        $branches = $this->getUserAssignedBranches();

        return view('sales.reports.sales-summary', compact(
            'summaryData', 'customers', 'branches', 'dateFrom', 'dateTo', 
            'customerId', 'branchId', 'groupBy'
        ));
    }

    public function salesByProduct(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from'))->startOfDay() : Carbon::now()->startOfMonth()->startOfDay();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to'))->endOfDay() : Carbon::now()->endOfMonth()->endOfDay();
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Get combined product sales (from invoices + POS + cash)
        $productSales = $this->getCombinedProductSales($dateFrom, $dateTo, $branchId, [$this, 'applyBranchFilter']);

        // Compute derived metrics
        $totalRevenueAll = $productSales->sum('total_revenue') ?: 0;
        $productSales = $productSales->map(function ($item) use ($totalRevenueAll) {
            $item->gross_profit = (float)($item->total_revenue ?? 0) - (float)($item->total_cogs ?? 0);
            $item->profit_margin_percentage = ($item->total_revenue ?? 0) > 0
                ? ($item->gross_profit / $item->total_revenue) * 100
                : 0;
            $item->contribution_percentage = $totalRevenueAll > 0
                ? (($item->total_revenue ?? 0) / $totalRevenueAll) * 100
                : 0;
            return $item;
        });

        // For Sales by Product Report, prioritize assigned branch
        if ($userBranches->count() > 1) {
            // If user has multiple branches, show only assigned branch + all branches option
            $assignedBranch = null;
            if ($sessionBranchId) {
                $assignedBranch = $userBranches->where('id', $sessionBranchId)->first();
            }
            
            $allBranchesOption = (object) [
                'id' => 'all',
                'name' => 'All Branches',
                'company_id' => auth()->user()->company_id
            ];
            
            if ($assignedBranch) {
                // Show only assigned branch + all branches option
                $branches = collect([$assignedBranch])->prepend($allBranchesOption);
            } else {
                // Fallback to showing all branches with "All Branches" first
                $branches = $userBranches->prepend($allBranchesOption);
            }
        } else {
            // Single branch - just show that branch
            $branches = $userBranches;
        }

        return view('sales.reports.sales-by-product', compact(
            'productSales', 'branches', 'dateFrom', 'dateTo', 'branchId'
        ));
    }

    public function salesByCustomer(Request $request)
    {
        $this->authorize('view customer reports');
        
        $dateFrom = $request->get('date_from', Carbon::today()->startOfDay());
        $dateTo = $request->get('date_to', Carbon::today()->endOfDay());
        // Branch selection: use assigned branches; if more than one, default to 'all'
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Ensure Carbon instances
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $branchIds = SalesReportAggregator::companyBranchIds((int) auth()->user()->company_id, $branchId);
        $customerSales = SalesReportAggregator::customerSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            $branchIds
        );

        $totalSales = $customerSales->sum('total_sales');
        $customerSales = $customerSales->map(function ($customer) use ($totalSales) {
            $customer->contribution_percentage = $totalSales > 0
                ? ($customer->total_sales / $totalSales) * 100
                : 0;
            return $customer;
        });

        $branches = $this->getUserAccessibleBranches();

        return view('sales.reports.sales-by-customer', compact(
            'customerSales', 'branches', 'dateFrom', 'dateTo', 'branchId', 'totalSales'
        ));
    }

    public function salesByBranch(Request $request)
    {
        $this->authorize('view branch performance');

        [$dateFrom, $dateTo] = $this->parseSalesReportDateRange($request);
        $branchSales = $this->buildBranchSalesData($dateFrom, $dateTo);
        $totalSales = $branchSales->sum('total_sales');

        return view('sales.reports.sales-by-branch', compact(
            'branchSales', 'dateFrom', 'dateTo', 'totalSales'
        ));
    }

    /**
     * Build sales-by-branch aggregates from combined sales (invoices + POS + cash)
     * scoped to the user's assigned branches.
     */
    private function buildBranchSalesData(Carbon $dateFrom, Carbon $dateTo)
    {
        $branchIds = SalesReportAggregator::assignedBranchIds(auth()->user(), 'all');

        return SalesReportAggregator::branchSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            $branchIds
        );
    }

    private function parseSalesReportDateRange(Request $request): array
    {
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());

        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        return [$dateFrom, $dateTo];
    }

    public function branchProfitability(Request $request)
    {
        $this->authorize('view branch performance');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        if (is_string($dateFrom)) { $dateFrom = Carbon::parse($dateFrom)->startOfDay(); }
        if (is_string($dateTo)) { $dateTo = Carbon::parse($dateTo)->endOfDay(); }

        $revenueByBranch = SalesReportAggregator::headerRevenueByBranch(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::companyBranchIds((int) auth()->user()->company_id, 'all')
        );

        // 2) Cost of Sales (COGS) per branch from GL
        $user = auth()->user();
        $company = $user->company;
        $costOfGoodsSoldAccountId = \App\Models\SystemSetting::where('key', 'inventory_default_cost_account')->value('value') ?? 173;
        $cogsQuery = DB::table('gl_transactions')
            ->where('chart_account_id', $costOfGoodsSoldAccountId)
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->select('branch_id',
                DB::raw('SUM(CASE WHEN nature = "debit" THEN amount ELSE -amount END) as total_cogs'))
            ->groupBy('branch_id')
            ->get()
            ->keyBy('branch_id');

        // 3) Operating Expenses per branch from GL (exclude COGS)
        $expensesQuery = DB::table('gl_transactions')
            ->join('chart_accounts', 'gl_transactions.chart_account_id', '=', 'chart_accounts.id')
            ->join('account_class_groups', 'chart_accounts.account_class_group_id', '=', 'account_class_groups.id')
            ->join('account_class', 'account_class_groups.class_id', '=', 'account_class.id')
            ->where('account_class_groups.company_id', $company->id)
            ->whereBetween('gl_transactions.date', [$dateFrom, $dateTo])
            ->whereIn('account_class.name', ['expenses', 'expense'])
            ->when($costOfGoodsSoldAccountId, function($q) use ($costOfGoodsSoldAccountId) {
                $q->where('chart_accounts.id', '!=', $costOfGoodsSoldAccountId);
            })
            ->select('gl_transactions.branch_id',
                DB::raw('SUM(CASE WHEN gl_transactions.nature = "debit" THEN gl_transactions.amount ELSE -gl_transactions.amount END) as net_expense'))
            ->groupBy('gl_transactions.branch_id')
            ->get()
            ->keyBy('branch_id');

        $allBranchIds = collect(array_unique(array_merge(
            $revenueByBranch->keys()->toArray(), 
            $cogsQuery->keys()->toArray(),
            $expensesQuery->keys()->toArray()
        )));
        $branches = Branch::whereIn('id', $allBranchIds->all())->get()->keyBy('id');
        $staffCounts = empty($allBranchIds->all())
            ? collect()
            : DB::table('branch_user')
                ->whereIn('branch_id', $allBranchIds->all())
                ->selectRaw('branch_id, COUNT(DISTINCT user_id) as staff_count')
                ->groupBy('branch_id')
                ->pluck('staff_count', 'branch_id');
        $branchData = $allBranchIds->map(function ($branchId) use ($revenueByBranch, $cogsQuery, $expensesQuery, $branches, $staffCounts) {
            $totalRevenue = (float)($revenueByBranch[$branchId] ?? 0);
            $costOfSales = (float)($cogsQuery[$branchId]->total_cogs ?? 0);
            $grossProfit = $totalRevenue - $costOfSales;
            $operatingExpenses = (float)($expensesQuery[$branchId]->net_expense ?? 0);
            $netProfit = $grossProfit - $operatingExpenses;
            $marginPct = $totalRevenue > 0 ? ($netProfit / $totalRevenue) * 100 : 0;
            $staffCount = (int) ($staffCounts[$branchId] ?? 0);
            $profitPerStaff = $staffCount > 0 ? ($netProfit / $staffCount) : $netProfit;
            return (object)[
                'branch_id' => $branchId,
                'branch' => $branches->get($branchId),
                'total_revenue' => $totalRevenue,
                'cost_of_sales' => $costOfSales,
                'gross_profit' => $grossProfit,
                'operating_expenses' => $operatingExpenses,
                'net_profit' => $netProfit,
                'profit_margin_percentage' => $marginPct,
                'staff_count' => $staffCount,
                'profit_per_staff' => $profitPerStaff,
            ];
        })->sortByDesc('net_profit')->values();

        return view('sales.reports.branch-profitability', compact(
            'branchData', 'dateFrom', 'dateTo'
        ));
    }

    public function salesTrend(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->subMonths(12));
        $dateTo = $request->get('date_to', Carbon::now());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $period = $request->get('period', 'month'); // day, week, month

        $trendData = SalesInvoice::where('branch_id', $branchId)
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->select([
                DB::raw('DATE(invoice_date) as period'),
                DB::raw('SUM(total_amount) as sales_amount'),
                DB::raw('COUNT(*) as invoice_count')
            ])
            ->groupBy('period')
            ->orderBy('period')
            ->get();

        // Calculate moving averages
        $trendData = $trendData->map(function ($item, $index) use ($trendData) {
            $window = 3; // 3-period moving average
            $start = max(0, $index - $window + 1);
            $end = $index + 1;
            $periodData = $trendData->slice($start, $end);
            $item->moving_average = $periodData->avg('sales_amount');
            return $item;
        });

        $branches = $this->getUserAccessibleBranches();

        return view('sales.reports.sales-trend', compact(
            'trendData', 'branches', 'dateFrom', 'dateTo', 'branchId', 'period'
        ));
    }


    /**
     * Get user's assigned branches for Sales by Salesperson report
     */
    private function getUserAssignedBranches()
    {
        $user = auth()->user();
        $assignedBranches = $user->branches()->get();
        
        // If user has more than one assigned branch, add "All My Branches" option
        if ($assignedBranches->count() > 1) {
            $allBranchesOption = (object) [
                'id' => 'all',
                'name' => 'All My Branches',
                'company_id' => $user->company_id
            ];
            return $assignedBranches->prepend($allBranchesOption);
        }
        
        return $assignedBranches;
    }

    /**
     * Apply branch filter for assigned branches (for Sales by Salesperson)
     */
    private function applyAssignedBranchFilter($query, $branchId)
    {
        $user = auth()->user();
        $assignedBranchIds = $user->branches()->pluck('branches.id')->toArray();
        
        // Handle "all" branches selection - use all assigned branches
        if ($branchId === 'all') {
            if (!empty($assignedBranchIds)) {
                $query->whereIn('branch_id', $assignedBranchIds);
            } else {
                // If no assigned branches, return empty result
                $query->whereRaw('1 = 0');
            }
        } else {
            // Ensure the selected branch is in the user's assigned branches
            if (in_array($branchId, $assignedBranchIds)) {
                $query->where('branch_id', $branchId);
            } else {
                // If branch not assigned, return empty result
                $query->whereRaw('1 = 0');
            }
        }
        
        return $query;
    }

    /**
     * Resolve assigned branch IDs for SQL sales-summary queries.
     */
    private function resolveAssignedBranchIds($branchId): array
    {
        $assignedBranchIds = auth()->user()->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();

        if ($branchId === 'all') {
            return $assignedBranchIds;
        }

        $branchId = (int) $branchId;

        return in_array($branchId, $assignedBranchIds, true) ? [$branchId] : [];
    }

    /**
     * SQL period expression for sales-summary grouping (MariaDB/MySQL).
     */
    private function salesSummaryPeriodExpression(string $dateColumn, string $groupBy): string
    {
        return match ($groupBy) {
            'week' => "DATE_FORMAT({$dateColumn}, '%x-W%v')",
            'month' => "DATE_FORMAT({$dateColumn}, '%Y-%m')",
            'year' => "DATE_FORMAT({$dateColumn}, '%Y')",
            default => "DATE_FORMAT({$dateColumn}, '%Y-%m-%d')",
        };
    }

    private function formatSalesSummaryPeriodLabel(string $key, string $groupBy): string
    {
        try {
            return match ($groupBy) {
                'week' => preg_match('/^(\d{4})-W(\d{2})$/', $key, $m)
                    ? Carbon::now()->setISODate((int) $m[1], (int) $m[2])->isoFormat('GGGG-[W]WW')
                    : $key,
                'month' => Carbon::createFromFormat('Y-m', $key)->startOfMonth()->format('M Y'),
                'year' => $key,
                default => Carbon::parse($key)->format('d M Y'),
            };
        } catch (\Throwable $e) {
            return $key;
        }
    }

    /**
     * Aggregate sales summary in SQL (avoids loading all sales + line items into PHP).
     */
    private function buildSalesSummaryData($dateFrom, $dateTo, $branchId, $customerId, $groupBy)
    {
        $companyId = auth()->user()->company_id;
        $branchIds = $this->resolveAssignedBranchIds($branchId);

        if (empty($branchIds)) {
            return collect();
        }

        $invoicePeriod = $this->salesSummaryPeriodExpression('si.invoice_date', $groupBy);
        $posPeriod = $this->salesSummaryPeriodExpression('ps.sale_date', $groupBy);
        $cashPeriod = $this->salesSummaryPeriodExpression('cs.sale_date', $groupBy);

        $invoiceQty = DB::table('sales_invoice_items as sii')
            ->select('sii.sales_invoice_id', DB::raw('COALESCE(SUM(sii.quantity), 0) as qty'))
            ->whereNull('sii.deleted_at')
            ->groupBy('sii.sales_invoice_id');

        $posQty = DB::table('pos_sale_items as psi')
            ->select('psi.pos_sale_id', DB::raw('COALESCE(SUM(psi.quantity), 0) as qty'))
            ->groupBy('psi.pos_sale_id');

        $cashQty = DB::table('cash_sale_items as csi')
            ->select('csi.cash_sale_id', DB::raw('COALESCE(SUM(csi.quantity), 0) as qty'))
            ->whereNull('csi.deleted_at')
            ->groupBy('csi.cash_sale_id');

        $invoiceRows = DB::table('sales_invoices as si')
            ->leftJoinSub($invoiceQty, 'qty', 'qty.sales_invoice_id', '=', 'si.id')
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->when($customerId, fn ($q) => $q->where('si.customer_id', $customerId))
            ->groupBy(DB::raw($invoicePeriod))
            ->selectRaw("
                {$invoicePeriod} as period_key,
                COUNT(*) as invoice_count,
                COALESCE(SUM(COALESCE(qty.qty, 0)), 0) as total_quantity,
                COALESCE(SUM(COALESCE(si.subtotal, 0) + COALESCE(si.vat_amount, 0)), 0) as total_sales,
                COALESCE(SUM(COALESCE(si.discount_amount, 0)), 0) as total_discounts,
                COUNT(DISTINCT DATE(si.invoice_date)) as unique_days
            ")
            ->get();

        $posRows = DB::table('pos_sales as ps')
            ->leftJoinSub($posQty, 'qty', 'qty.pos_sale_id', '=', 'ps.id')
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->when($customerId, fn ($q) => $q->where('ps.customer_id', $customerId))
            ->groupBy(DB::raw($posPeriod))
            ->selectRaw("
                {$posPeriod} as period_key,
                COUNT(*) as invoice_count,
                COALESCE(SUM(COALESCE(qty.qty, 0)), 0) as total_quantity,
                COALESCE(SUM(COALESCE(ps.subtotal, 0) + COALESCE(ps.vat_amount, 0)), 0) as total_sales,
                COALESCE(SUM(COALESCE(ps.discount_amount, 0)), 0) as total_discounts,
                COUNT(DISTINCT DATE(ps.sale_date)) as unique_days
            ")
            ->get();

        $cashRows = DB::table('cash_sales as cs')
            ->leftJoinSub($cashQty, 'qty', 'qty.cash_sale_id', '=', 'cs.id')
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->when($customerId, fn ($q) => $q->where('cs.customer_id', $customerId))
            ->groupBy(DB::raw($cashPeriod))
            ->selectRaw("
                {$cashPeriod} as period_key,
                COUNT(*) as invoice_count,
                COALESCE(SUM(COALESCE(qty.qty, 0)), 0) as total_quantity,
                COALESCE(SUM(COALESCE(cs.subtotal, 0) + COALESCE(cs.vat_amount, 0)), 0) as total_sales,
                COALESCE(SUM(COALESCE(cs.discount_amount, 0)), 0) as total_discounts,
                COUNT(DISTINCT DATE(cs.sale_date)) as unique_days
            ")
            ->get();

        $merged = [];
        foreach ([$invoiceRows, $posRows, $cashRows] as $rows) {
            foreach ($rows as $row) {
                $key = (string) $row->period_key;
                if ($key === '') {
                    continue;
                }

                if (!isset($merged[$key])) {
                    $merged[$key] = [
                        'key' => $key,
                        'invoice_count' => 0,
                        'total_quantity' => 0.0,
                        'total_sales' => 0.0,
                        'total_discounts' => 0.0,
                        'unique_days' => 0,
                    ];
                }

                $merged[$key]['invoice_count'] += (int) $row->invoice_count;
                $merged[$key]['total_quantity'] += (float) $row->total_quantity;
                $merged[$key]['total_sales'] += (float) $row->total_sales;
                $merged[$key]['total_discounts'] += (float) $row->total_discounts;
            }
        }

        // Distinct active days per period across all sale sources (avoids double-count / under-count).
        if ($groupBy === 'day') {
            foreach ($merged as $key => $row) {
                $merged[$key]['unique_days'] = 1;
            }
        } else {
            $dayPeriod = $this->salesSummaryPeriodExpression('sale_day', $groupBy);

            $invoiceDays = DB::table('sales_invoices as si')
                ->where('si.company_id', $companyId)
                ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
                ->where('si.status', '!=', 'cancelled')
                ->whereIn('si.branch_id', $branchIds)
                ->when($customerId, fn ($q) => $q->where('si.customer_id', $customerId))
                ->selectRaw('DATE(si.invoice_date) as sale_day');

            $posDays = DB::table('pos_sales as ps')
                ->where('ps.company_id', $companyId)
                ->whereNull('ps.deleted_at')
                ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
                ->whereIn('ps.branch_id', $branchIds)
                ->when($customerId, fn ($q) => $q->where('ps.customer_id', $customerId))
                ->selectRaw('DATE(ps.sale_date) as sale_day');

            $cashDays = DB::table('cash_sales as cs')
                ->where('cs.company_id', $companyId)
                ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
                ->whereIn('cs.branch_id', $branchIds)
                ->when($customerId, fn ($q) => $q->where('cs.customer_id', $customerId))
                ->selectRaw('DATE(cs.sale_date) as sale_day');

            $uniqueDaysByPeriod = DB::query()
                ->fromSub($invoiceDays->union($posDays)->union($cashDays), 'sale_days')
                ->selectRaw("{$dayPeriod} as period_key, COUNT(DISTINCT sale_day) as unique_days")
                ->groupBy(DB::raw($dayPeriod))
                ->pluck('unique_days', 'period_key');

            foreach ($merged as $key => $row) {
                $merged[$key]['unique_days'] = (int) ($uniqueDaysByPeriod[$key] ?? 1);
            }
        }

        ksort($merged);

        $previousNet = null;
        $summaryData = collect($merged)->values()->map(function (array $row) use ($groupBy, &$previousNet) {
            $netSales = $row['total_sales'] - $row['total_discounts'];
            $uniqueDays = max(1, (int) $row['unique_days']);
            $growth = null;
            if ($previousNet !== null && $previousNet != 0) {
                $growth = (($netSales - $previousNet) / $previousNet) * 100.0;
            }
            $previousNet = $netSales;

            return [
                'key' => $row['key'],
                'period_label' => $this->formatSalesSummaryPeriodLabel($row['key'], $groupBy),
                'invoice_count' => (int) $row['invoice_count'],
                'total_quantity' => (float) $row['total_quantity'],
                'total_sales' => (float) $row['total_sales'],
                'total_discounts' => (float) $row['total_discounts'],
                'net_sales' => (float) $netSales,
                'average_daily_sales' => (float) ($netSales / $uniqueDays),
                'growth_vs_prev' => $growth,
            ];
        });

        return $summaryData;
    }

    /**
     * Get combined sales data from SalesInvoice, PosSale, and CashSale
     * Returns a collection with unified structure for reporting
     *
     * @param  bool  $withItems  Load line items (expensive). Pass false when only header totals are needed.
     * @param  bool  $withCustomer  Eager-load customers.
     */
    private function getCombinedSalesData($dateFrom, $dateTo, $branchId, $applyBranchFilter = null, bool $withItems = true, bool $withCustomer = true)
    {
        $user = auth()->user();
        $companyId = $user->company_id;
        
        // Determine branch filter function
        $branchFilter = $applyBranchFilter ?? [$this, 'applyBranchFilter'];

        $invoiceWith = array_values(array_filter([
            $withItems ? 'items' : null,
            $withCustomer ? 'customer' : null,
        ]));
        $posWith = $invoiceWith;
        $cashWith = $invoiceWith;
        
        // Get Sales Invoices
        $invoiceQuery = SalesInvoice::query()
            ->when(!empty($invoiceWith), fn ($q) => $q->with($invoiceWith))
            ->select([
                'id', 'invoice_date', 'customer_id', 'created_by', 'branch_id',
                'total_amount', 'subtotal', 'vat_amount', 'discount_amount',
                'paid_amount', 'balance_due', 'company_id', 'status',
            ])
            ->where('company_id', $companyId)
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $branchFilter($invoiceQuery, $branchId);
        $invoices = $invoiceQuery->get();
        
        // Get POS Sales
        $posQuery = PosSale::query()
            ->when(!empty($posWith), fn ($q) => $q->with($posWith))
            ->select([
                'id', 'sale_date', 'customer_id', 'operator_id', 'created_by', 'branch_id',
                'total_amount', 'subtotal', 'vat_amount', 'discount_amount', 'company_id',
            ])
            ->where('company_id', $companyId)
            ->whereBetween('sale_date', [$dateFrom, $dateTo]);
        $branchFilter($posQuery, $branchId);
        $posSales = $posQuery->get();
        
        // Get Cash Sales
        $cashQuery = CashSale::query()
            ->when(!empty($cashWith), fn ($q) => $q->with($cashWith))
            ->select([
                'id', 'sale_date', 'customer_id', 'created_by', 'branch_id',
                'total_amount', 'subtotal', 'vat_amount', 'discount_amount', 'company_id',
            ])
            ->where('company_id', $companyId)
            ->whereBetween('sale_date', [$dateFrom, $dateTo]);
        $branchFilter($cashQuery, $branchId);
        $cashSales = $cashQuery->get();
        
        // Transform to unified structure
        $combined = collect();
        
        // Add invoices
        foreach ($invoices as $invoice) {
            $combined->push((object)[
                'type' => 'invoice',
                'id' => $invoice->id,
                'date' => $invoice->invoice_date,
                'customer_id' => $invoice->customer_id,
                'customer' => $withCustomer ? $invoice->customer : null,
                'created_by' => $invoice->created_by,
                'branch_id' => $invoice->branch_id,
                'total_amount' => $invoice->total_amount,
                'subtotal' => $invoice->subtotal ?? 0,
                'vat_amount' => $invoice->vat_amount ?? 0,
                'discount_amount' => $invoice->discount_amount ?? 0,
                'paid_amount' => $invoice->paid_amount ?? 0,
                'balance_due' => $invoice->balance_due ?? 0,
                'items' => $withItems ? $invoice->items : collect(),
                'invoice_count' => 1,
            ]);
        }
        
        // Add POS sales
        foreach ($posSales as $pos) {
            $combined->push((object)[
                'type' => 'pos',
                'id' => $pos->id,
                'date' => $pos->sale_date,
                'customer_id' => $pos->customer_id,
                'customer' => $withCustomer ? $pos->customer : null,
                'created_by' => $pos->operator_id ?? $pos->created_by,
                'branch_id' => $pos->branch_id,
                'total_amount' => $pos->total_amount,
                'subtotal' => $pos->subtotal ?? 0,
                'vat_amount' => $pos->vat_amount ?? 0,
                'discount_amount' => $pos->discount_amount ?? 0,
                'paid_amount' => $pos->total_amount, // POS is always fully paid
                'balance_due' => 0, // POS has no outstanding
                'items' => $withItems ? $pos->items : collect(),
                'invoice_count' => 1,
            ]);
        }
        
        // Add Cash sales
        foreach ($cashSales as $cash) {
            $combined->push((object)[
                'type' => 'cash',
                'id' => $cash->id,
                'date' => $cash->sale_date,
                'customer_id' => $cash->customer_id,
                'customer' => $withCustomer ? $cash->customer : null,
                'created_by' => $cash->created_by,
                'branch_id' => $cash->branch_id,
                'total_amount' => $cash->total_amount,
                'subtotal' => $cash->subtotal ?? 0,
                'vat_amount' => $cash->vat_amount ?? 0,
                'discount_amount' => $cash->discount_amount ?? 0,
                'paid_amount' => $cash->total_amount, // Cash sales are always fully paid
                'balance_due' => 0, // Cash sales have no outstanding
                'items' => $withItems ? $cash->items : collect(),
                'invoice_count' => 1,
            ]);
        }
        
        return $combined;
    }

    /**
     * Calculate total cost for a collection of items (works for SalesInvoiceItem, PosSaleItem, CashSaleItem)
     */
    private function calculateItemsCost($items, $branchId = null, $locationId = null)
    {
        $totalCost = 0;
        foreach ($items as $item) {
            $costPrice = 0;
            if ($item->inventoryItem) {
                // Use resolved cost price (location → branch → default)
                $costPrice = (float)$item->inventoryItem->getCostPriceForBranchOrLocation($branchId, $locationId);
            }
            $totalCost += (float)$item->quantity * $costPrice;
        }
        return $totalCost;
    }

    /**
     * Get combined product sales data from SalesInvoiceItem, PosSaleItem, and CashSaleItem
     * Returns aggregated data grouped by inventory_item_id
     */
    private function getCombinedProductSales($dateFrom, $dateTo, $branchId, $applyBranchFilter = null)
    {
        $user = auth()->user();
        $useAssigned = is_array($applyBranchFilter) && ($applyBranchFilter[1] ?? null) === 'applyAssignedBranchFilter';
        $branchIds = $useAssigned
            ? SalesReportAggregator::assignedBranchIds($user, $branchId)
            : SalesReportAggregator::companyBranchIds((int) $user->company_id, $branchId);
        $costBranchId = ($branchId === 'all')
            ? (session('branch_id') ? (int) session('branch_id') : null)
            : (int) $branchId;

        return SalesReportAggregator::productSales(
            (int) $user->company_id,
            Carbon::parse($dateFrom),
            Carbon::parse($dateTo),
            $branchIds,
            $costBranchId
        );
    }

    public function salesBySalesperson(Request $request)
    {
        $this->authorize('view staff performance');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $salespersonData = SalesReportAggregator::salespersonSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::assignedBranchIds(auth()->user(), $branchId)
        );

        $totalSales = $salespersonData->sum('total_sales');
        $totalCollected = $salespersonData->sum('amount_collected');
        $totalOutstanding = $salespersonData->sum('outstanding_amount');

        $branches = $this->getUserAssignedBranches();

        return view('sales.reports.sales-by-salesperson', compact(
            'salespersonData', 'branches', 'dateFrom', 'dateTo', 'branchId', 
            'totalSales', 'totalCollected', 'totalOutstanding'
        ));
    }

    public function discountEffectiveness(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Smart branch selection logic
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Get detailed discount data for the table
        $discountDataQuery = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->where('discount_amount', '>', 0);
        
        $this->applyBranchFilter($discountDataQuery, $branchId);
        
        $discountData = $discountDataQuery->select([
                'id',
                'invoice_number',
                'customer_id',
                'invoice_date',
                'total_amount',
                'discount_amount'
            ])
            ->get()
            ->map(function ($invoice) {
                $invoice->gross_sales = $invoice->total_amount + $invoice->discount_amount;
                $invoice->net_sales = $invoice->total_amount;
                $invoice->discount_percentage = $invoice->gross_sales > 0 
                    ? ($invoice->discount_amount / $invoice->gross_sales) * 100 
                    : 0;
                return $invoice;
            });

        // Calculate summary statistics
        $totalSales = $discountData->sum('gross_sales');
        $totalDiscounts = $discountData->sum('discount_amount');
        $discountPercentage = $totalSales > 0 ? ($totalDiscounts / $totalSales) * 100 : 0;
        $invoicesWithDiscounts = $discountData->count();
        
        $totalInvoicesQuery = SalesInvoice::whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($totalInvoicesQuery, $branchId);
        $totalInvoices = $totalInvoicesQuery->count();
        
        $averageDiscountPerInvoice = $invoicesWithDiscounts > 0 ? $totalDiscounts / $invoicesWithDiscounts : 0;
        $averageDiscountRate = $invoicesWithDiscounts > 0 ? $discountData->avg('discount_percentage') : 0;

        // Smart branch dropdown logic
        if ($userBranches->count() > 1) {
            // If user has multiple branches, show only assigned branch + all branches option
            $assignedBranch = null;
            if ($sessionBranchId) {
                $assignedBranch = $userBranches->where('id', $sessionBranchId)->first();
            }
            
            $allBranchesOption = (object) [
                'id' => 'all',
                'name' => 'All Branches',
                'company_id' => auth()->user()->company_id
            ];
            
            if ($assignedBranch) {
                // Show only assigned branch + all branches option
                $branches = collect([$assignedBranch])->prepend($allBranchesOption);
            } else {
                // Fallback to showing all branches with "All Branches" first
                $branches = $userBranches->prepend($allBranchesOption);
            }
        } else {
            // Single branch - just show that branch
            $branches = $userBranches;
        }

        return view('sales.reports.discount-effectiveness', compact(
            'discountData', 'branches', 'dateFrom', 'dateTo', 'branchId',
            'totalSales', 'totalDiscounts', 'discountPercentage', 'invoicesWithDiscounts',
            'totalInvoices', 'averageDiscountPerInvoice', 'averageDiscountRate'
        ));
    }

    public function salesReturn(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $reason = $request->get('reason');

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        // Build query for return data
        $query = CreditNote::with(['customer', 'items.inventoryItem'])
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        
        // Apply branch filtering
        // Apply assigned branch filtering
        $this->applyAssignedBranchFilter($query, $branchId);

        // Apply reason filter if provided
        if ($reason) {
            $query->where('reason_code', $reason);
        }

        $returnData = $query->get();

        // Transform return data for display
        $returnData = $returnData->map(function ($creditNote) {
            $creditNote->return_date = $creditNote->credit_note_date;
            $creditNote->original_invoice_id = $creditNote->sales_invoice_id;
            $creditNote->original_invoice_number = $creditNote->sales_invoice_number ?? 'N/A';
            $creditNote->customer_name = $creditNote->customer->name ?? 'Unknown Customer';
            
            // Get first item for display (in real system, you might want to show all items)
            $firstItem = $creditNote->items->first();
            if ($firstItem) {
                $creditNote->item_name = $firstItem->item_name ?? 'Unknown Item';
                $creditNote->item_code = $firstItem->item_code ?? 'N/A';
                $creditNote->quantity = $firstItem->quantity;
                $creditNote->unit_price = $firstItem->unit_price;
                $creditNote->return_value = $firstItem->line_total;
            } else {
                $creditNote->item_name = 'No Items';
                $creditNote->item_code = 'N/A';
                $creditNote->quantity = 0;
                $creditNote->unit_price = 0;
                $creditNote->return_value = 0;
            }
            
            $creditNote->reason = $creditNote->reason_code ?? 'unknown';
            $creditNote->status = $creditNote->status ?? 'processed';
            
            return $creditNote;
        });

        // Calculate summary statistics
        $totalReturnValue = $returnData->sum('return_value');
        $totalReturns = $returnData->count();
        
        // Get gross sales for comparison
        $grossSalesQuery = SalesInvoice::whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($grossSalesQuery, $branchId);
        $grossSales = $grossSalesQuery->sum('total_amount');

        $returnRate = $grossSales > 0 ? ($totalReturnValue / $grossSales) * 100 : 0;
        $netSales = $grossSales - $totalReturnValue;

        // Get returns by reason
        $returnsByReason = $returnData->groupBy('reason')->map(function ($group, $reason) use ($totalReturns) {
            return (object) [
                'reason' => $reason,
                'count' => $group->count(),
                'percentage' => $totalReturns > 0 ? ($group->count() / $totalReturns) * 100 : 0
            ];
        })->values();

        // Get top return reason
        $topReturnReason = $returnsByReason->sortByDesc('count')->first();

        $branches = $this->getUserAccessibleBranches();

        return view('sales.reports.sales-return', compact(
            'returnData', 'totalReturnValue', 'totalReturns', 'grossSales', 
            'returnRate', 'netSales', 'returnsByReason', 'topReturnReason',
            'branches', 'dateFrom', 'dateTo', 'branchId', 'reason'
        ));
    }

    public function profitabilityByProduct(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        // Get combined product sales (from invoices + POS + cash)
        $profitabilityData = $this->getCombinedProductSales($dateFrom, $dateTo, $branchId, [$this, 'applyAssignedBranchFilter']);
        
        // Calculate additional metrics
        $profitabilityData = $profitabilityData->map(function ($item) {
            $item->avg_selling_price = $item->avg_unit_price;
            $item->avg_cost_price = $item->total_quantity > 0 ? ($item->total_cogs / $item->total_quantity) : 0;
            return $item;
        });

        $profitabilityData = $profitabilityData->map(function ($item) {
            $item->gross_profit = $item->total_revenue - $item->total_cogs;
            $item->margin_percentage = $item->total_revenue > 0 
                ? ($item->gross_profit / $item->total_revenue) * 100 
                : 0;
            $item->profit_per_unit = $item->total_quantity > 0 
                ? $item->gross_profit / $item->total_quantity 
                : 0;
            return $item;
        });

        // Calculate summary statistics
        $totalRevenue = $profitabilityData->sum('total_revenue');
        $totalCogs = $profitabilityData->sum('total_cogs');
        $totalGrossProfit = $profitabilityData->sum('gross_profit');
        $averageMarginPercentage = $totalRevenue > 0 ? ($totalGrossProfit / $totalRevenue) * 100 : 0;

        // Categorize products by margin
        $highMarginProducts = $profitabilityData->where('margin_percentage', '>=', 30)->count();
        $mediumMarginProducts = $profitabilityData->whereBetween('margin_percentage', [15, 30])->count();
        $lowMarginProducts = $profitabilityData->where('margin_percentage', '<', 15)->count();

        // Get top performers
        $topProduct = $profitabilityData->sortByDesc('margin_percentage')->first();
        $revenueLeader = $profitabilityData->sortByDesc('total_revenue')->first();

        $branches = $this->getUserAssignedBranches();

        return view('sales.reports.profitability-by-product', compact(
            'profitabilityData', 'branches', 'dateFrom', 'dateTo', 'branchId',
            'totalRevenue', 'totalCogs', 'totalGrossProfit', 'averageMarginPercentage',
            'highMarginProducts', 'mediumMarginProducts', 'lowMarginProducts',
            'topProduct', 'revenueLeader'
        ));
    }

    public function receivablesAging(Request $request)
    {
        $this->authorize('view collection report');
        
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $customerId = $request->get('customer_id');
        $asOfDate = $request->get('as_of_date', Carbon::now()->format('Y-m-d'));
        $viewType = $request->get('view_type', 'summary'); // summary | detailed | trend
        $bucket = $request->get('bucket', '0-30'); // 0-30 | 31-60 | 61-90 | 90+
        if (!in_array($bucket, ['0-30','31-60','61-90','90+'])) {
            $bucket = '0-30';
        }

        $query = SalesInvoice::with(['customer:id,name,phone'])
            ->select([
                'id', 'invoice_number', 'customer_id', 'invoice_date', 'due_date', 'payment_days',
                'total_amount', 'paid_amount', 'balance_due', 'status', 'branch_id', 'company_id',
            ])
            ->where('status', '!=', 'cancelled')
            ->where('invoice_date', '<=', $asOfDate)
            ->where(function ($q) {
                $q->where('balance_due', '>', 0)
                    ->orWhereRaw('COALESCE(total_amount, 0) > COALESCE(paid_amount, 0)');
            });
        
        $this->applyBranchFilter($query, $branchId);

        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        $outstandingInvoices = $query->get()->map(function ($invoice) use ($asOfDate) {
            $asOf = Carbon::parse($asOfDate);
            $invoiceDate = Carbon::parse($invoice->invoice_date);
            // Determine due date: prefer stored due_date, else payment_days, else +30
            $dueDate = !empty($invoice->due_date)
                ? Carbon::parse($invoice->due_date)
                : $invoiceDate->copy()->addDays($invoice->payment_days ?? 30);
            // Days overdue (0 if not yet due)
            $daysOverdue = $dueDate->lt($asOf) ? $dueDate->diffInDays($asOf) : 0;
            // Outstanding amount, prefer balance_due
            $outstandingAmount = $invoice->balance_due ?? (($invoice->total_amount ?? 0) - ($invoice->paid_amount ?? 0));
            $invoice->due_date = $dueDate;
            $invoice->days_overdue = $daysOverdue;
            $invoice->aging_bucket = $this->getAgingBucket($daysOverdue);
            $invoice->outstanding_amount = (float)$outstandingAmount;
            return $invoice;
        })->filter(function ($inv) {
            return (($inv->outstanding_amount ?? 0) > 0);
        });

        // Executive summary buckets
        $buckets = ['0-30','31-60','61-90','90+'];
        $agingSummary = collect($buckets)->mapWithKeys(function($b) use ($outstandingInvoices) {
            // Match detailed logic: include ONLY overdue items (days_overdue > 0)
            $filtered = $outstandingInvoices
                ->where('aging_bucket', $b)
                ->filter(function($inv){ return ($inv->days_overdue ?? 0) > 0; });
            return [$b => [
                'count' => $filtered->count(),
                'total_amount' => (float)$filtered->sum('outstanding_amount'),
                'invoices' => $filtered,
            ]];
        });
        // Totals that reflect the current filtered summary (overdue-only)
        $summaryTotalAmount = (float)collect($agingSummary)->sum('total_amount');
        $summaryTotalCount = (int)collect($agingSummary)->sum('count');
        // Overall outstanding (including current, not just overdue) if needed elsewhere
        $totalOutstanding = (float)$outstandingInvoices->sum('outstanding_amount');

        // Detailed: build all buckets grouped by customer, ONLY overdue (days_overdue > 0)
        $bucketLabels = ['0-30' => '0 – 30 Days', '31-60' => '31 – 60 Days', '61-90' => '61 – 90 Days', '90+' => 'Over 90 Days'];
        $detailedAllBuckets = collect($bucketLabels)->map(function($label, $key) use ($outstandingInvoices) {
            $bucketInvoices = $outstandingInvoices->where('aging_bucket', $key)
                ->filter(function($inv){ return ($inv->days_overdue ?? 0) > 0; });
            $groups = $bucketInvoices
                ->groupBy(function($inv){ return $inv->customer->name ?? 'Unknown'; })
                ->map(function($group, $customerName) {
                    $subtotal = (float)$group->sum('outstanding_amount');
                    return [
                        'customer_name' => $customerName,
                        'invoices' => $group->map(function($inv){
                            return [
                                'customer_name' => $inv->customer->name ?? 'Unknown',
                                'invoice_number' => $inv->invoice_number,
                                'invoice_date' => $inv->invoice_date,
                                'due_date' => $inv->due_date,
                                'outstanding_amount' => (float)$inv->outstanding_amount,
                                'days_overdue' => $inv->days_overdue,
                                'status' => $inv->status,
                            ];
                        }),
                        'subtotal' => $subtotal,
                    ];
                })->values();
            $bucketTotal = (float)$bucketInvoices->sum('outstanding_amount');
            return [
                'label' => $label,
                'key' => $key,
                'groups' => $groups,
                'bucket_total' => $bucketTotal,
            ];
        })->values();

        // Trend: current vs previous month
        $currentMonthStart = Carbon::parse($asOfDate)->copy()->startOfMonth();
        $prevMonthEnd = $currentMonthStart->copy()->subDay();
        $prevMonthStart = $prevMonthEnd->copy()->startOfMonth();

        $prevInvoices = SalesInvoice::query()
            ->select([
                'id', 'invoice_date', 'due_date', 'payment_days',
                'total_amount', 'paid_amount', 'balance_due', 'status', 'branch_id', 'customer_id',
            ])
            ->where('status', '!=', 'cancelled')
            ->where('invoice_date', '<=', $prevMonthEnd)
            ->where(function ($q) {
                $q->where('balance_due', '>', 0)
                    ->orWhereRaw('COALESCE(total_amount, 0) > COALESCE(paid_amount, 0)');
            });
        $this->applyAssignedBranchFilter($prevInvoices, $branchId);
        if ($customerId) { $prevInvoices->where('customer_id', $customerId); }
        $prevAging = $prevInvoices->get()->map(function ($inv) use ($prevMonthEnd) {
            $asOf = Carbon::parse($prevMonthEnd);
            $invoiceDate = Carbon::parse($inv->invoice_date);
            $dueDate = !empty($inv->due_date)
                ? Carbon::parse($inv->due_date)
                : $invoiceDate->copy()->addDays($inv->payment_days ?? 30);
            $daysOverdue = $dueDate->lt($asOf) ? $dueDate->diffInDays($asOf) : 0;
            $outstandingAmount = ($inv->balance_due ?? 0) ?: (($inv->total_amount ?? 0) - ($inv->paid_amount ?? 0));
            return [
                'aging_bucket' => $this->getAgingBucket($daysOverdue),
                'outstanding_amount' => $outstandingAmount,
                'days_overdue' => $daysOverdue,
            ];
        })->filter(function ($i) { return (($i['outstanding_amount'] ?? 0) > 0) && (($i['days_overdue'] ?? 0) > 0); });

        // Use overdue-only for current buckets, to match summary/detailed
        $overdueOnly = $outstandingInvoices->filter(function($inv){ return ($inv->days_overdue ?? 0) > 0; });
        $currentByBucket = collect($buckets)->mapWithKeys(function($b) use ($overdueOnly) {
            return [$b => (float)$overdueOnly->where('aging_bucket', $b)->sum('outstanding_amount')];
        });
        $prevByBucket = collect($buckets)->mapWithKeys(function($b) use ($prevAging) {
            return [$b => (float)$prevAging->where('aging_bucket', $b)->sum('outstanding_amount')];
        });
        $trend = collect($buckets)->map(function($b) use ($currentByBucket, $prevByBucket) {
            $current = $currentByBucket[$b] ?? 0;
            $prev = $prevByBucket[$b] ?? 0;
            $pctChange = $prev > 0 ? (($current - $prev) / $prev) * 100 : ($current > 0 ? 100 : 0);
            return [
                'bucket' => $b,
                'current' => $current,
                'previous' => $prev,
                'pct_change' => $pctChange,
            ];
        });

        // Customers: if 'all', show only those in user's assigned branches; otherwise specific branch
        $assignedBranchIds = auth()->user()->branches()->pluck('branches.id')->toArray();
        $customers = Customer::where('company_id', auth()->user()->company_id)
            ->when($branchId !== 'all', function($q) use ($branchId) {
                $q->where('branch_id', $branchId);
            }, function($q) use ($assignedBranchIds) {
                if (!empty($assignedBranchIds)) {
                    $q->whereIn('branch_id', $assignedBranchIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
            })
            ->orderBy('name')->get();
        // Branches list: assigned branches with 'All My Branches' when >1
        $branches = $this->getUserAssignedBranches();

        return view('sales.reports.receivables-aging', compact(
            'agingSummary', 'customers', 'branches', 'customerId', 'branchId', 'asOfDate',
            'totalOutstanding', 'summaryTotalAmount', 'summaryTotalCount',
            'detailedAllBuckets', 'trend', 'viewType'
        ));
    }

    public function collectionEfficiency(Request $request)
    {
        $this->authorize('view collection report');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);

        // Get all invoices for collection analysis
        $collectionData = SalesInvoice::with(['customer'])
            ->where('branch_id', $branchId)
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->get()
            ->map(function ($invoice) {
                $invoice->days_outstanding = Carbon::now()->diffInDays($invoice->due_date);
                return $invoice;
            });

        // Calculate summary statistics
        $totalCreditSales = $collectionData->sum('total_amount');
        $totalCollected = $collectionData->sum('paid_amount');
        $totalOutstanding = $collectionData->sum('balance_due');
        
        // Calculate DSO (Days Sales Outstanding)
        $accountsReceivable = $totalOutstanding;
        $daysInPeriod = Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo)) + 1;
        $dso = $totalCreditSales > 0 ? ($accountsReceivable / $totalCreditSales) * $daysInPeriod : 0;

        // Calculate collection efficiency
        $totalInvoices = $collectionData->count();
        $paidInvoicesCount = $collectionData->where('status', 'paid')->count();
        $collectionRate = $totalCreditSales > 0 ? ($totalCollected / $totalCreditSales) * 100 : 0;

        // Calculate collection performance metrics
        $onTimeCollections = $collectionData->where('days_outstanding', '<=', 30)->count();
        $overdueCollections = $collectionData->where('days_outstanding', '>', 30)->count();
        $onTimePercentage = $totalInvoices > 0 ? ($onTimeCollections / $totalInvoices) * 100 : 0;
        $overduePercentage = $totalInvoices > 0 ? ($overdueCollections / $totalInvoices) * 100 : 0;
        
        // Calculate average collection period
        $paidInvoices = $collectionData->where('status', 'paid');
        $averageCollectionPeriod = $paidInvoices->count() > 0 
            ? $paidInvoices->avg('days_outstanding') 
            : 0;

        $branches = $this->getUserAccessibleBranches();

        return view('sales.reports.collection-efficiency', compact(
            'collectionData', 'dso', 'collectionRate', 'totalCreditSales', 'totalCollected', 'totalOutstanding',
            'accountsReceivable', 'paidInvoicesCount', 'totalInvoices', 'onTimeCollections', 'overdueCollections',
            'onTimePercentage', 'overduePercentage', 'averageCollectionPeriod',
            'branches', 'dateFrom', 'dateTo', 'branchId'
        ));
    }

    public function invoiceRegister(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);
        $status = $request->get('status');

        $query = SalesInvoice::with(['customer:id,name'])
            ->select([
                'id', 'invoice_number', 'customer_id', 'invoice_date', 'due_date',
                'total_amount', 'paid_amount', 'balance_due', 'status', 'branch_id', 'company_id',
            ])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo]);

        $this->applyBranchFilter($query, $branchId);

        if ($status) {
            $query->where('status', $status);
        }

        $summaryQuery = clone $query;
        $summary = [
            'total_invoices' => (clone $summaryQuery)->count(),
            'total_value' => (float) (clone $summaryQuery)->sum('total_amount'),
            'paid_value' => (float) (clone $summaryQuery)->where('status', 'paid')->sum('total_amount'),
            'outstanding_value' => (float) (clone $summaryQuery)->where('status', '!=', 'paid')->sum('total_amount'),
        ];

        $invoices = $query->orderBy('invoice_date', 'desc')->get();

        // For Invoice Register Report, prioritize assigned branch
        if ($userBranches->count() > 1) {
            // If user has multiple branches, show only assigned branch + all branches option
            $assignedBranch = null;
            if ($sessionBranchId) {
                $assignedBranch = $userBranches->where('id', $sessionBranchId)->first();
            }
            
            $allBranchesOption = (object) [
                'id' => 'all',
                'name' => 'All Branches',
                'company_id' => auth()->user()->company_id
            ];
            
            if ($assignedBranch) {
                // Show only assigned branch + all branches option
                $branches = collect([$assignedBranch])->prepend($allBranchesOption);
            } else {
                // Fallback to showing all branches with "All Branches" first
                $branches = $userBranches->prepend($allBranchesOption);
            }
        } else {
            // Single branch - just show that branch
            $branches = $userBranches;
        }

        return view('sales.reports.invoice-register', compact(
            'invoices', 'summary', 'branches', 'dateFrom', 'dateTo', 'branchId', 'status'
        ));
    }

    public function customerStatement(Request $request)
    {
        $this->authorize('view customer reports');
        
        // Default dates to current month if not provided
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth()->format('Y-m-d'));
        $customerId = $request->get('customer_id');
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Initialize variables
        $customer = null;
        $openingBalance = 0;
        $closingBalance = 0;
        $totalInvoices = 0;
        $totalPayments = 0;
        $totalPaidInPeriod = 0;
        $transactions = collect();
        $errorMessage = null;
        $statementCurrency = 'TZS';
        
        // Get branches for filter
        if ($userBranches->count() > 1) {
            $assignedBranch = null;
            if ($sessionBranchId) {
                $assignedBranch = $userBranches->where('id', $sessionBranchId)->first();
            }
            
            $allBranchesOption = (object) [
                'id' => 'all',
                'name' => 'All Branches',
                'company_id' => auth()->user()->company_id
            ];
            
            if ($assignedBranch) {
                $branches = collect([$assignedBranch])->prepend($allBranchesOption);
            } else {
                $branches = $userBranches->prepend($allBranchesOption);
            }
        } else {
            $branches = $userBranches;
        }
        
        // Get customers for the selected branch
        $customers = Customer::where('company_id', auth()->user()->company_id)
            ->when($branchId && $branchId !== 'all', function($q) use ($branchId) { 
                $q->where('branch_id', $branchId); 
            })
            ->orderBy('name')->get();

        // Only process report data if customer is selected and dates are valid
        if ($customerId && $dateFrom && $dateTo) {
            try {
                $dateFromCarbon = Carbon::parse($dateFrom)->startOfDay();
                $dateToCarbon = Carbon::parse($dateTo)->endOfDay();
                
                if ($dateFromCarbon->gt($dateToCarbon)) {
                    $errorMessage = 'Start date cannot be later than end date. Please select a valid date range.';
                } else {
                    $customer = Customer::find($customerId);
                    
                    if ($customer) {
                        $openingBalance = $this->customerStatementOpeningBalance((int) $customerId, $dateFromCarbon, $branchId);
                        $core = $this->buildCustomerStatementCore((int) $customerId, $dateFromCarbon, $dateToCarbon, $branchId);
                        $invoices = $core['invoices'];
                        $creditNotes = $core['creditNotes'];
                        $transactions = $core['transactions'];

                        $totalInvoices = $invoices->sum('total_amount');
                        $totalPayments = $this->customerStatementPeriodPaymentsTotal((int) $customerId, $dateFromCarbon, $dateToCarbon, $branchId);
                        $totalCreditNotes = $creditNotes->sum('total_amount');
                        $totalPaidInPeriod = $totalPayments + $totalCreditNotes;
                        $transactions = $this->applyCustomerStatementRunningBalances($transactions, $openingBalance);
                        $closingBalance = $this->customerStatementClosingBalance($transactions, $openingBalance);

                        // Determine primary currency from invoices
                        $statementCurrency = $invoices->pluck('currency')->filter()->first() ?? 'TZS';
                    } else {
                        $errorMessage = 'Customer not found.';
                    }
                }
            } catch (\Exception $e) {
                $errorMessage = 'Invalid date format. Please select valid dates.';
            }
        }

        $totalCreditNotes = $totalCreditNotes ?? 0;
        $totalPaidInPeriod = $totalPaidInPeriod ?? ($totalPayments ?? 0);
        
        return view('sales.reports.customer-statement', compact(
            'customer', 'openingBalance', 'closingBalance', 'totalInvoices', 'totalPayments', 'totalCreditNotes',
            'totalPaidInPeriod',
            'transactions', 'customers', 'branches', 'dateFrom', 'dateTo', 'branchId', 'customerId', 'errorMessage',
            'statementCurrency'
        ));
    }

    public function paidInvoice(Request $request)
    {
        $this->authorize('view sales reports');
        
        // Default to today's date
        $dateFrom = $request->get('date_from', Carbon::today()->startOfDay());
        $dateTo = $request->get('date_to', Carbon::today()->endOfDay());
        if (is_string($dateFrom)) { $dateFrom = Carbon::parse($dateFrom)->startOfDay(); }
        if (is_string($dateTo)) { $dateTo = Carbon::parse($dateTo)->endOfDay(); }
        // Assigned branches with 'all' option
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $customerId = $request->get('customer_id');

        $query = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('paid_amount', '>', 0);
        // Apply assigned branch filter
        $this->applyAssignedBranchFilter($query, $branchId);
        // Customer filter by branch
        if (!empty($customerId)) {
            $query->where('customer_id', $customerId);
        }
        $paidInvoices = $query->orderBy('invoice_date', 'desc')->get();

        $summary = [
            'total_paid_invoices' => $paidInvoices->count(),
            'total_paid_value' => $paidInvoices->sum('paid_amount'),
            'total_invoice_value' => $paidInvoices->sum('total_amount'),
            'fully_paid_count' => $paidInvoices->where('status', 'paid')->count(),
            'partially_paid_count' => $paidInvoices->where('status', '!=', 'paid')->where('paid_amount', '>', 0)->count()
        ];

        // Branches and customers (by assigned branches or selected branch)
        $branches = $this->getUserAssignedBranches();
        $assignedBranchIds = auth()->user()->branches()->pluck('branches.id')->toArray();
        $customers = \App\Models\Customer::where('company_id', auth()->user()->company_id)
            ->when($branchId !== 'all', function($q) use ($branchId) {
                $q->where('branch_id', $branchId);
            }, function($q) use ($assignedBranchIds) {
                if (!empty($assignedBranchIds)) {
                    $q->whereIn('branch_id', $assignedBranchIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
            })
            ->orderBy('name')->get();

        return view('sales.reports.paid-invoice', compact(
            'paidInvoices', 'summary', 'branches', 'customers', 'dateFrom', 'dateTo', 'branchId', 'customerId'
        ));
    }

    public function creditNote(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        // Parse dates if provided as strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }
        // Branch handling: assigned branches with 'all' option
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $customerId = $request->get('customer_id');
        $reason = $request->get('reason');

        $query = CreditNote::with(['customer'])
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        // Apply assigned branch filter (supports 'all')
        $this->applyAssignedBranchFilter($query, $branchId);

        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        if ($reason) {
            $query->where('reason_code', $reason);
        }

        $creditNotes = $query->orderBy('credit_note_date', 'desc')->get();

        // Calculate return rate based on total sales in the period
        $totalSalesQuery = SalesInvoice::query()
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $this->applyAssignedBranchFilter($totalSalesQuery, $branchId);
        $totalSales = $totalSalesQuery->sum('total_amount');

        $returnRate = $totalSales > 0 ? ($creditNotes->sum('total_amount') / $totalSales) * 100 : 0;

        // Get top reason
        $topReason = $creditNotes->groupBy('reason_code')
            ->map->count()
            ->sortDesc()
            ->keys()
            ->first();

        $summary = [
            'total_credit_notes' => $creditNotes->count(),
            'total_credit_value' => $creditNotes->sum('total_amount'),
            'return_rate' => $returnRate,
            'top_reason' => $topReason
        ];

        // Customers within assigned branches or specific branch
        $assignedBranchIds = auth()->user()->branches()->pluck('branches.id')->toArray();
        $customers = Customer::where('company_id', auth()->user()->company_id)
            ->when($branchId !== 'all', function($q) use ($branchId) { 
                $q->where('branch_id', $branchId); 
            }, function($q) use ($assignedBranchIds) {
                if (!empty($assignedBranchIds)) {
                    $q->whereIn('branch_id', $assignedBranchIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
            })
            ->orderBy('name')->get();
        $branches = $this->getUserAssignedBranches();

        return view('sales.reports.credit-note', compact(
            'creditNotes', 'summary', 'customers', 'branches', 'dateFrom', 'dateTo', 'branchId', 'customerId', 'reason'
        ));
    }

    public function taxInvoice(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from')) : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to')) : Carbon::now()->endOfMonth();
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $taxType = $request->get('tax_type', 'both'); // Default to 'both' if not specified

        $query = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        
        $this->applyBranchFilter($query, $branchId);

        if ($taxType !== null && $taxType !== '') {
            if ($taxType === 'vat') {
                // Show only invoices with VAT (no WHT)
                $query->where('vat_amount', '>', 0)
                      ->where(function($q) {
                          $q->where('withholding_tax_amount', 0)
                            ->orWhereNull('withholding_tax_amount');
                      });
            } elseif ($taxType === 'wht') {
                // Show only invoices with WHT (no VAT)
                $query->where('withholding_tax_amount', '>', 0)
                      ->where(function($q) {
                          $q->where('vat_amount', 0)
                            ->orWhereNull('vat_amount');
                      });
            } elseif ($taxType === 'both') {
                // Show only invoices with both VAT and WHT
                $query->where('vat_amount', '>', 0)
                      ->where('withholding_tax_amount', '>', 0);
            } elseif ($taxType === 'none') {
                // Show only invoices with no tax
                $query->where(function($q) {
                    $q->where('vat_amount', 0)
                      ->orWhereNull('vat_amount');
                })->where(function($q) {
                    $q->where('withholding_tax_amount', 0)
                      ->orWhereNull('withholding_tax_amount');
                });
            }
        }

        $taxInvoices = $query->orderBy('invoice_date', 'desc')->get();

        $summary = [
            'total_invoices' => $taxInvoices->count(),
            'total_taxable_amount' => $taxInvoices->sum('subtotal'),
            'total_vat_amount' => $taxInvoices->sum('vat_amount'),
            'total_wht_amount' => $taxInvoices->sum('withholding_tax_amount'),
            'total_tax_amount' => $taxInvoices->sum('vat_amount') + $taxInvoices->sum('withholding_tax_amount'),
            'total_invoice_amount' => $taxInvoices->sum('total_amount')
        ];

        $branches = $this->getUserAccessibleBranches();

        return view('sales.reports.tax-invoice', compact(
            'taxInvoices', 'summary', 'branches', 'dateFrom', 'dateTo', 'branchId', 'taxType'
        ));
    }

    private function downloadSalesPdf(string $view, array $data, string $filename, string $orientation = 'landscape')
    {
        @ini_set('memory_limit', '512M');

        $pdf = Pdf::loadView($view, $data)
            ->setPaper('a4', $orientation)
            ->setOptions([
                'isRemoteEnabled' => false,
                'isHtml5ParserEnabled' => true,
                'isFontSubsettingEnabled' => false,
                'dpi' => 72,
                'defaultFont' => 'DejaVu Sans',
            ]);

        return $pdf->download($filename);
    }

    /**
     * DomPDF cannot safely render thousands of table rows. Keep full totals, print top N only.
     */
    private function limitRowsForPdf($rows, int $limit = 400): array
    {
        $collection = collect($rows);
        $totalCount = $collection->count();

        return [
            'rows' => $collection->take($limit)->values(),
            'total_count' => $totalCount,
            'shown_count' => min($limit, $totalCount),
            'truncated' => $totalCount > $limit,
        ];
    }

    /**
     * Export Sales Summary Report to PDF
     */
    public function exportSalesSummaryPdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from'))->startOfDay() : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to'))->endOfDay() : Carbon::now()->endOfMonth();
        $customerId = $request->get('customer_id');
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $groupBy = $request->get('group_by', 'day');

        $summaryData = $this->buildSalesSummaryData($dateFrom, $dateTo, $branchId, $customerId, $groupBy);

        $branch = ($branchId && $branchId !== 'all') ? Branch::find($branchId) : null;
        $customer = $customerId ? Customer::find($customerId) : null;
        $company = current_company();

        return $this->downloadSalesPdf(
            'sales.reports.exports.sales-summary-pdf',
            compact('summaryData', 'dateFrom', 'dateTo', 'branch', 'customer', 'groupBy', 'company', 'branchId'),
            'sales-summary-report-' . now()->format('Y-m-d') . '.pdf'
        );
    }

    /**
     * Export Sales Summary Report to Excel
     */
    public function exportSalesSummaryExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from'))->startOfDay() : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to'))->endOfDay() : Carbon::now()->endOfMonth();
        $customerId = $request->get('customer_id');
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $groupBy = $request->get('group_by', 'day');

        $summaryData = $this->buildSalesSummaryData($dateFrom, $dateTo, $branchId, $customerId, $groupBy);

        $branch = ($branchId && $branchId !== 'all') ? Branch::find($branchId) : null;
        $customer = $customerId ? Customer::find($customerId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\SalesSummaryExport($summaryData, $dateFrom, $dateTo, $branch, $customer, $groupBy, $company), 
            'sales-summary-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Sales by Product Report to PDF
     */
    public function exportSalesByProductPdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from'))->startOfDay() : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to'))->endOfDay() : Carbon::now()->endOfMonth();
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);

        $productSales = $this->getCombinedProductSales($dateFrom, $dateTo, $branchId, [$this, 'applyBranchFilter']);

        $totalRevenueAll = $productSales->sum('total_revenue') ?: 0;
        $productSales = $productSales->map(function ($item) use ($totalRevenueAll) {
            $item->gross_profit = (float)($item->total_revenue ?? 0) - (float)($item->total_cogs ?? 0);
            $item->profit_margin_percentage = ($item->total_revenue ?? 0) > 0
                ? ($item->gross_profit / $item->total_revenue) * 100
                : 0;
            $item->contribution_percentage = $totalRevenueAll > 0
                ? (($item->total_revenue ?? 0) / $totalRevenueAll) * 100
                : 0;
            return $item;
        });

        $pdfTotals = [
            'total_revenue' => (float) $productSales->sum('total_revenue'),
            'total_quantity' => (float) $productSales->sum('total_quantity'),
            'total_cogs' => (float) $productSales->sum('total_cogs'),
            'total_gross_profit' => (float) $productSales->sum('gross_profit'),
        ];
        $limited = $this->limitRowsForPdf($productSales);
        $productSales = $limited['rows'];
        $pdfRowMeta = $limited;

        $branch = $branchId !== 'all' ? Branch::find($branchId) : null;
        $company = current_company();

        return $this->downloadSalesPdf(
            'sales.reports.exports.sales-by-product-pdf',
            compact('productSales', 'dateFrom', 'dateTo', 'branch', 'company', 'branchId', 'pdfTotals', 'pdfRowMeta'),
            'sales-by-product-report-' . now()->format('Y-m-d') . '.pdf'
        );
    }

    /**
     * Export Sales by Product Report to Excel
     */
    public function exportSalesByProductExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from')) : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to')) : Carbon::now()->endOfMonth();
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);

        $productSales = $this->getCombinedProductSales($dateFrom, $dateTo, $branchId, [$this, 'applyBranchFilter']);
        $totalRevenueAll = $productSales->sum('total_revenue') ?: 0;
        $productSales = $productSales->map(function ($item) use ($totalRevenueAll) {
            $item->gross_profit = (float) ($item->total_revenue ?? 0) - (float) ($item->total_cogs ?? 0);
            $item->profit_margin_percentage = ($item->total_revenue ?? 0) > 0
                ? ($item->gross_profit / $item->total_revenue) * 100
                : 0;
            $item->contribution_percentage = $totalRevenueAll > 0
                ? (($item->total_revenue ?? 0) / $totalRevenueAll) * 100
                : 0;
            return $item;
        });

        $branch = $branchId !== 'all' ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\SalesByProductExport($productSales, $dateFrom, $dateTo, $branch, $company), 
            'sales-by-product-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Sales by Customer Report to PDF
     */
    public function exportSalesByCustomerPdf(Request $request)
    {
        $this->authorize('view customer reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from'))->startOfDay() : Carbon::today()->startOfDay();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to'))->endOfDay() : Carbon::today()->endOfDay();
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);

        $customerSales = SalesReportAggregator::customerSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::companyBranchIds((int) auth()->user()->company_id, $branchId)
        );
        $totalSales = $customerSales->sum('total_sales');
        $customerSales = $customerSales->map(function ($customer) use ($totalSales) {
            $customer->contribution_percentage = $totalSales > 0
                ? ($customer->total_sales / $totalSales) * 100
                : 0;
            return $customer;
        });

        $branch = $branchId !== 'all' ? Branch::find($branchId) : null;
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.sales-by-customer-pdf', compact(
            'customerSales', 'dateFrom', 'dateTo', 'branch', 'company'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('sales-by-customer-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Sales by Customer Report to Excel
     */
    public function exportSalesByCustomerExcel(Request $request)
    {
        $this->authorize('view customer reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from'))->startOfDay() : Carbon::today()->startOfDay();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to'))->endOfDay() : Carbon::today()->endOfDay();
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);

        $customerSales = SalesReportAggregator::customerSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::companyBranchIds((int) auth()->user()->company_id, $branchId)
        );
        $totalSales = $customerSales->sum('total_sales');
        $customerSales = $customerSales->map(function ($customer) use ($totalSales) {
            $customer->contribution_percentage = $totalSales > 0
                ? ($customer->total_sales / $totalSales) * 100
                : 0;
            return $customer;
        });

        $branch = $branchId !== 'all' ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\SalesByCustomerExport($customerSales, $dateFrom, $dateTo, $branch, $company), 
            'sales-by-customer-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Sales by Branch Report to PDF
     */
    public function exportSalesByBranchPdf(Request $request)
    {
        $this->authorize('view branch performance');

        [$dateFrom, $dateTo] = $this->parseSalesReportDateRange($request);
        $branchSales = $this->buildBranchSalesData($dateFrom, $dateTo);
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.sales-by-branch-pdf', compact(
            'branchSales', 'dateFrom', 'dateTo', 'company'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('sales-by-branch-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Sales by Branch Report to Excel
     */
    public function exportSalesByBranchExcel(Request $request)
    {
        $this->authorize('view branch performance');

        [$dateFrom, $dateTo] = $this->parseSalesReportDateRange($request);
        $branchSales = $this->buildBranchSalesData($dateFrom, $dateTo);
        $company = current_company();

        return Excel::download(new \App\Exports\SalesByBranchExport($branchSales, $dateFrom, $dateTo, $company),
            'sales-by-branch-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Receivables Aging Report to PDF
     */
    public function exportReceivablesAgingPdf(Request $request)
    {
        $this->authorize('view collection report');
        
        $asOfDate = $request->get('as_of_date', Carbon::now()->format('Y-m-d'));
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $viewType = $request->get('view_type', 'summary'); // summary | detailed | trend

        $agingData = SalesInvoice::with(['customer:id,name'])
            ->select([
                'id', 'invoice_number', 'customer_id', 'invoice_date', 'due_date', 'payment_days',
                'total_amount', 'paid_amount', 'balance_due', 'status', 'branch_id',
            ])
            ->where('status', '!=', 'cancelled')
            ->where('invoice_date', '<=', $asOfDate)
            ->where(function ($q) {
                $q->where('balance_due', '>', 0)
                    ->orWhereRaw('COALESCE(total_amount, 0) > COALESCE(paid_amount, 0)');
            });

        $this->applyBranchFilter($agingData, $branchId);

        $agingData = $agingData->get()->map(function ($invoice) use ($asOfDate) {
            $asOf = Carbon::parse($asOfDate);
            $invoiceDate = Carbon::parse($invoice->invoice_date);
            $dueDate = !empty($invoice->due_date)
                ? Carbon::parse($invoice->due_date)
                : $invoiceDate->copy()->addDays($invoice->payment_days ?? 30);
            $daysOverdue = $dueDate->lt($asOf) ? $dueDate->diffInDays($asOf) : 0;
            $outstandingAmount = ($invoice->balance_due ?? 0) ?: (($invoice->total_amount ?? 0) - ($invoice->paid_amount ?? 0));
            
            return [
                'customer_name' => $invoice->customer->name ?? 'Unknown',
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date,
                'due_date' => $dueDate,
                'total_amount' => (float)$invoice->total_amount,
                'paid_amount' => (float)($invoice->paid_amount ?? 0),
                'outstanding_amount' => (float)$outstandingAmount,
                'days_overdue' => $daysOverdue,
                'aging_bucket' => $this->getAgingBucket($daysOverdue),
                'status' => $invoice->status,
            ];
        })->filter(function ($item) {
            return $item['outstanding_amount'] > 0;
        });

        $branch = Branch::find($branchId);
        $company = current_company();

        // Build executive summary buckets (overdue-only)
        $buckets = ['0-30','31-60','61-90','90+'];
        $overdueOnly = collect($agingData)->filter(function ($i) { return ($i['days_overdue'] ?? 0) > 0; });
        $summary = collect($buckets)->mapWithKeys(function($b) use ($overdueOnly) {
            $filtered = $overdueOnly->where('aging_bucket', $b);
            return [$b => [
                'count' => $filtered->count(),
                'amount' => (float)$filtered->sum('outstanding_amount'),
            ]];
        });
        $totalOutstanding = (float)$overdueOnly->sum('outstanding_amount');
        $summary = $summary->map(function($row) use ($totalOutstanding) {
            $row['pct'] = $totalOutstanding > 0 ? ($row['amount'] / $totalOutstanding) * 100 : 0;
            return $row;
        });

        // Detailed ALL buckets grouped by customer (overdue only)
        $bucketLabels = ['0-30' => '0 – 30 Days', '31-60' => '31 – 60 Days', '61-90' => '61 – 90 Days', '90+' => 'Over 90 Days'];
        $detailedAllBuckets = collect($bucketLabels)->map(function($label, $key) use ($overdueOnly) {
            $bucketInvoices = $overdueOnly->where('aging_bucket', $key);
            $groups = $bucketInvoices
                ->groupBy('customer_name')
                ->map(function($invoices, $customerName) {
                    $subtotal = (float)collect($invoices)->sum('outstanding_amount');
                    return [
                        'customer_name' => $customerName,
                        'invoices' => $invoices,
                        'subtotal' => $subtotal,
                    ];
                })->values();
            $bucketTotal = (float)$bucketInvoices->sum('outstanding_amount');
            return [
                'label' => $label,
                'key' => $key,
                'groups' => $groups,
                'bucket_total' => $bucketTotal,
            ];
        })->values();

        // Trend comparison: current month vs previous month by bucket
        $currentMonthStart = Carbon::parse($asOfDate)->copy()->startOfMonth();
        $prevMonthEnd = $currentMonthStart->copy()->subDay();
        $prevMonthStart = $prevMonthEnd->copy()->startOfMonth();

        $prevAgingData = SalesInvoice::with(['customer'])
            ->where('status', '!=', 'cancelled')
            ->where('invoice_date', '<=', $prevMonthEnd)
            ->get()
            ->map(function ($invoice) use ($prevMonthEnd) {
                $asOf = Carbon::parse($prevMonthEnd);
                $invoiceDate = Carbon::parse($invoice->invoice_date);
                $dueDate = !empty($invoice->due_date)
                    ? Carbon::parse($invoice->due_date)
                    : $invoiceDate->copy()->addDays($invoice->payment_days ?? 30);
                $daysOverdue = $dueDate->lt($asOf) ? $dueDate->diffInDays($asOf) : 0;
                $outstandingAmount = ($invoice->balance_due ?? 0) ?: (($invoice->total_amount ?? 0) - ($invoice->paid_amount ?? 0));
                return [
                    'outstanding_amount' => (float)$outstandingAmount,
                    'aging_bucket' => $this->getAgingBucket($daysOverdue)
                ];
            })->filter(function ($item) {
                return $item['outstanding_amount'] > 0;
            });

        $currentByBucket = collect($buckets)->mapWithKeys(function($b) use ($overdueOnly) {
            return [$b => (float)$overdueOnly->where('aging_bucket', $b)->sum('outstanding_amount')];
        });
        $prevByBucket = collect($buckets)->mapWithKeys(function($b) use ($prevAgingData) {
            return [$b => (float)$prevAgingData->where('aging_bucket', $b)->sum('outstanding_amount')];
        });
        $trend = collect($buckets)->map(function($b) use ($currentByBucket, $prevByBucket) {
            $current = $currentByBucket[$b] ?? 0;
            $prev = $prevByBucket[$b] ?? 0;
            $pctChange = $prev > 0 ? (($current - $prev) / $prev) * 100 : ($current > 0 ? 100 : 0);
            return [
                'bucket' => $b,
                'current' => $current,
                'previous' => $prev,
                'pct_change' => $pctChange,
            ];
        });

        $pdf = Pdf::loadView('sales.reports.exports.receivables-aging-pdf', compact(
            'summary', 'totalOutstanding', 'detailedAllBuckets', 'trend', 'asOfDate', 'branch', 'company', 'viewType'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('receivables-aging-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Receivables Aging Report to Excel
     */
    public function exportReceivablesAgingExcel(Request $request)
    {
        $this->authorize('view collection report');
        
        $asOfDate = $request->get('as_of_date', Carbon::now()->format('Y-m-d'));
        $branchId = $request->get('branch_id', auth()->user()->branch_id);

        $agingData = SalesInvoice::with(['customer:id,name'])
            ->select([
                'id', 'invoice_number', 'customer_id', 'invoice_date', 'due_date', 'payment_days',
                'total_amount', 'paid_amount', 'balance_due', 'status', 'branch_id',
            ])
            ->where('status', '!=', 'cancelled')
            ->where('invoice_date', '<=', $asOfDate)
            ->where(function ($q) {
                $q->where('balance_due', '>', 0)
                    ->orWhereRaw('COALESCE(total_amount, 0) > COALESCE(paid_amount, 0)');
            });

        $this->applyBranchFilter($agingData, $branchId);

        $agingData = $agingData->get()->map(function ($invoice) use ($asOfDate) {
            $daysOutstanding = Carbon::parse($asOfDate)->diffInDays(Carbon::parse($invoice->invoice_date));
            $outstandingAmount = $invoice->total_amount - $invoice->paid_amount;
            
            return [
                'customer_name' => $invoice->customer->name ?? 'Unknown',
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date,
                'total_amount' => $invoice->total_amount,
                'paid_amount' => $invoice->paid_amount,
                'outstanding_amount' => $outstandingAmount,
                'days_outstanding' => $daysOutstanding,
                'aging_bucket' => $this->getAgingBucket($daysOutstanding)
            ];
        })->filter(function ($item) {
            return $item['outstanding_amount'] > 0;
        });

        $branch = Branch::find($branchId);
        $company = current_company();

        return Excel::download(new \App\Exports\ReceivablesAgingExport($agingData, $asOfDate, $branch, $company), 
            'receivables-aging-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Tax Invoice Report to PDF
     */
    public function exportTaxInvoicePdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }
        
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $taxType = $request->get('tax_type', 'both');

        $query = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');

        $this->applyBranchFilter($query, $branchId);

        // Apply tax type filter
        if ($taxType === 'vat') {
            $query->where('vat_amount', '>', 0)->where('withholding_tax_amount', 0);
        } elseif ($taxType === 'wht') {
            $query->where('withholding_tax_amount', '>', 0)->where('vat_amount', 0);
        } elseif ($taxType === 'both') {
            $query->where(function($q) {
                $q->where('vat_amount', '>', 0)->orWhere('withholding_tax_amount', '>', 0);
            });
        } elseif ($taxType === 'none') {
            $query->where('vat_amount', 0)->where('withholding_tax_amount', 0);
        }

        $taxInvoices = $query->orderBy('invoice_date', 'desc')->get();

        $branch = Branch::find($branchId);
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.tax-invoice-pdf', compact(
            'taxInvoices', 'dateFrom', 'dateTo', 'branch', 'taxType', 'company'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('tax-invoice-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Tax Invoice Report to Excel
     */
    public function exportTaxInvoiceExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }
        
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $taxType = $request->get('tax_type', 'both');

        $query = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');

        $this->applyBranchFilter($query, $branchId);

        // Apply tax type filter
        if ($taxType === 'vat') {
            $query->where('vat_amount', '>', 0)->where('withholding_tax_amount', 0);
        } elseif ($taxType === 'wht') {
            $query->where('withholding_tax_amount', '>', 0)->where('vat_amount', 0);
        } elseif ($taxType === 'both') {
            $query->where(function($q) {
                $q->where('vat_amount', '>', 0)->orWhere('withholding_tax_amount', '>', 0);
            });
        } elseif ($taxType === 'none') {
            $query->where('vat_amount', 0)->where('withholding_tax_amount', 0);
        }

        $taxInvoices = $query->orderBy('invoice_date', 'desc')->get();

        $branch = Branch::find($branchId);
        $company = current_company();

        return Excel::download(new \App\Exports\TaxInvoiceExport($taxInvoices, $dateFrom, $dateTo, $branch, $taxType, $company), 
            'tax-invoice-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Sales by Salesperson Report to PDF
     */
    public function exportSalesBySalespersonPdf(Request $request)
    {
        $this->authorize('view staff performance');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $salespersonSales = SalesReportAggregator::salespersonSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::assignedBranchIds(auth()->user(), $branchId)
        );

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.sales-by-salesperson-pdf', compact(
            'salespersonSales', 'dateFrom', 'dateTo', 'branch', 'company'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('sales-by-salesperson-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Sales by Salesperson Report to Excel
     */
    public function exportSalesBySalespersonExcel(Request $request)
    {
        $this->authorize('view staff performance');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $salespersonSales = SalesReportAggregator::salespersonSales(
            (int) auth()->user()->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::assignedBranchIds(auth()->user(), $branchId)
        );
        
        // Calculate collection percentage for each salesperson
        $salespersonSales = $salespersonSales->map(function ($salesperson) {
            $salesperson->collection_percentage = $salesperson->total_sales > 0 
                ? (($salesperson->amount_collected ?? 0) / $salesperson->total_sales) * 100 
                : 0;
            $salesperson->amount_collected = (float)($salesperson->amount_collected ?? 0);
            $salesperson->outstanding_amount = (float)($salesperson->outstanding_amount ?? 0);
            return $salesperson;
        });

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\SalesBySalespersonExport($salespersonSales, $dateFrom, $dateTo, $branch, $company), 
            'sales-by-salesperson-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Discount Effectiveness Report to PDF
     */
    public function exportDiscountEffectivenessPdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Smart branch selection logic
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        $branchId = $request->get('branch_id', $defaultBranchId);

        $invoices = SalesInvoice::with(['customer:id,name'])
            ->select(['id', 'invoice_number', 'customer_id', 'invoice_date', 'total_amount', 'discount_amount', 'branch_id'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->where('discount_amount', '>', 0);

        $this->applyBranchFilter($invoices, $branchId);

        $discountData = $invoices->get()->map(function ($invoice) {
            $grossSales = $invoice->total_amount + $invoice->discount_amount;
            $netSales = $invoice->total_amount;
            $discountPercentage = $grossSales > 0 ? ($invoice->discount_amount / $grossSales) * 100 : 0;
            
            return [
                'invoice_number' => $invoice->invoice_number,
                'customer_name' => $invoice->customer->name ?? 'Unknown',
                'invoice_date' => $invoice->invoice_date,
                'gross_sales' => $grossSales,
                'discount_amount' => $invoice->discount_amount,
                'net_sales' => $netSales,
                'discount_percentage' => $discountPercentage
            ];
        });

        $branch = $branchId !== 'all' ? Branch::find($branchId) : null;
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.discount-effectiveness-pdf', compact(
            'discountData', 'dateFrom', 'dateTo', 'branch', 'company', 'branchId'
        ));

        return $pdf->download('discount-effectiveness-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Discount Effectiveness Report to Excel
     */
    public function exportDiscountEffectivenessExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Smart branch selection logic
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        $branchId = $request->get('branch_id', $defaultBranchId);

        $invoices = SalesInvoice::with(['customer:id,name'])
            ->select(['id', 'invoice_number', 'customer_id', 'invoice_date', 'total_amount', 'discount_amount', 'branch_id'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->where('discount_amount', '>', 0);

        $this->applyBranchFilter($invoices, $branchId);

        $discountData = $invoices->get()->map(function ($invoice) {
            $grossSales = $invoice->total_amount + $invoice->discount_amount;
            $netSales = $invoice->total_amount;
            $discountPercentage = $grossSales > 0 ? ($invoice->discount_amount / $grossSales) * 100 : 0;
            
            return [
                'invoice_number' => $invoice->invoice_number,
                'customer_name' => $invoice->customer->name ?? 'Unknown',
                'invoice_date' => $invoice->invoice_date,
                'gross_sales' => $grossSales,
                'discount_amount' => $invoice->discount_amount,
                'net_sales' => $netSales,
                'discount_percentage' => $discountPercentage
            ];
        });

        $branch = $branchId !== 'all' ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\DiscountEffectivenessExport($discountData, $dateFrom, $dateTo, $branch, $company), 
            'discount-effectiveness-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Profitability by Product Report to PDF
     */
    public function exportProfitabilityByProductPdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $productProfitability = $this->getCombinedProductSales($dateFrom, $dateTo, $branchId, [$this, 'applyAssignedBranchFilter'])
            ->map(function ($item) {
                $item->gross_profit = (float) $item->total_revenue - (float) $item->total_cogs;
                $item->margin_percentage = $item->total_revenue > 0
                    ? ($item->gross_profit / $item->total_revenue) * 100
                    : 0;
                return $item;
            })
            ->sortByDesc('gross_profit')
            ->values();

        $pdfTotals = [
            'total_revenue' => (float) $productProfitability->sum('total_revenue'),
            'total_cogs' => (float) $productProfitability->sum('total_cogs'),
            'total_gross_profit' => (float) $productProfitability->sum('gross_profit'),
            'total_quantity' => (float) $productProfitability->sum('total_quantity'),
        ];
        $limited = $this->limitRowsForPdf($productProfitability);
        $productProfitability = $limited['rows'];
        $pdfRowMeta = $limited;

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        return $this->downloadSalesPdf(
            'sales.reports.exports.profitability-by-product-pdf',
            compact('productProfitability', 'dateFrom', 'dateTo', 'branch', 'company', 'pdfTotals', 'pdfRowMeta'),
            'profitability-by-product-report-' . now()->format('Y-m-d') . '.pdf'
        );
    }

    /**
     * Export Profitability by Product Report to Excel
     */
    public function exportProfitabilityByProductExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        
        // Get user's assigned branches
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? null);
        $branchId = $request->get('branch_id', $defaultBranchId);

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        $productProfitability = $this->getCombinedProductSales($dateFrom, $dateTo, $branchId, [$this, 'applyAssignedBranchFilter'])
            ->map(function ($item) {
                $item->gross_profit = (float) $item->total_revenue - (float) $item->total_cogs;
                $item->margin_percentage = $item->total_revenue > 0
                    ? ($item->gross_profit / $item->total_revenue) * 100
                    : 0;
                return $item;
            })
            ->sortByDesc('gross_profit')
            ->values();

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\ProfitabilityByProductExport($productProfitability, $dateFrom, $dateTo, $branch, $company), 
            'profitability-by-product-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Collection Efficiency Report to PDF
     */
    public function exportCollectionEfficiencyPdf(Request $request)
    {
        $this->authorize('view collection report');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);

        $invoices = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');

        $this->applyBranchFilter($invoices, $branchId);

        $invoices = $invoices->get();

        $collectionData = $invoices->map(function ($invoice) {
            $outstandingAmount = $invoice->total_amount - $invoice->paid_amount;
            $collectionRate = $invoice->total_amount > 0 ? ($invoice->paid_amount / $invoice->total_amount) * 100 : 0;
            $daysOutstanding = Carbon::now()->diffInDays($invoice->due_date);
            
            return [
                'invoice_number' => $invoice->invoice_number,
                'customer_name' => $invoice->customer->name ?? 'Unknown',
                'invoice_date' => $invoice->invoice_date,
                'total_amount' => $invoice->total_amount,
                'paid_amount' => $invoice->paid_amount,
                'outstanding_amount' => $outstandingAmount,
                'collection_rate' => $collectionRate,
                'days_outstanding' => $daysOutstanding
            ];
        });

        $branch = Branch::find($branchId);
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.collection-efficiency-pdf', compact(
            'collectionData', 'dateFrom', 'dateTo', 'branch', 'company'
        ));

        return $pdf->download('collection-efficiency-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Collection Efficiency Report to Excel
     */
    public function exportCollectionEfficiencyExcel(Request $request)
    {
        $this->authorize('view collection report');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);

        $invoices = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');

        $this->applyBranchFilter($invoices, $branchId);

        $invoices = $invoices->get();

        $collectionData = $invoices->map(function ($invoice) {
            $outstandingAmount = $invoice->total_amount - $invoice->paid_amount;
            $collectionRate = $invoice->total_amount > 0 ? ($invoice->paid_amount / $invoice->total_amount) * 100 : 0;
            $daysOutstanding = Carbon::now()->diffInDays($invoice->due_date);
            
            return [
                'invoice_number' => $invoice->invoice_number,
                'customer_name' => $invoice->customer->name ?? 'Unknown',
                'invoice_date' => $invoice->invoice_date,
                'total_amount' => $invoice->total_amount,
                'paid_amount' => $invoice->paid_amount,
                'outstanding_amount' => $outstandingAmount,
                'collection_rate' => $collectionRate,
                'days_outstanding' => $daysOutstanding
            ];
        });

        $branch = Branch::find($branchId);
        $company = current_company();

        return Excel::download(new \App\Exports\CollectionEfficiencyExport($collectionData, $dateFrom, $dateTo, $branch, $company), 
            'collection-efficiency-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Invoice Register Report to PDF
     */
    public function exportInvoiceRegisterPdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from')) : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to')) : Carbon::now()->endOfMonth();
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);
        $status = $request->get('status');

        $query = SalesInvoice::with(['customer', 'createdBy'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo]);

        $this->applyBranchFilter($query, $branchId);

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $invoices = $query->orderBy('invoice_date', 'desc')->get();

        $branch = Branch::find($branchId);
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.invoice-register-pdf', compact(
            'invoices', 'dateFrom', 'dateTo', 'branch', 'status', 'company'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('invoice-register-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Invoice Register Report to Excel
     */
    public function exportInvoiceRegisterExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from') ? Carbon::parse($request->get('date_from')) : Carbon::now()->startOfMonth();
        $dateTo = $request->get('date_to') ? Carbon::parse($request->get('date_to')) : Carbon::now()->endOfMonth();
        
        // Use session branch as default, fallback to user's branch
        $sessionBranchId = session('branch_id');
        $userBranchId = auth()->user()->branch_id;
        
        // Get all user's accessible branches
        $userBranches = Branch::where('company_id', auth()->user()->company_id)->get();
        
        // If user has more than 1 branch, default to 'all', otherwise use assigned branch
        if ($userBranches->count() > 1) {
            $defaultBranchId = 'all';
        } else {
            $defaultBranchId = $sessionBranchId ?? $userBranchId;
        }
        
        $branchId = $request->get('branch_id', $defaultBranchId);
        $status = $request->get('status');

        $query = SalesInvoice::with(['customer', 'createdBy'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo]);

        $this->applyBranchFilter($query, $branchId);

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $invoices = $query->orderBy('invoice_date', 'desc')->get();

        $branch = Branch::find($branchId);
        $company = current_company();

        return Excel::download(new \App\Exports\InvoiceRegisterExport($invoices, $dateFrom, $dateTo, $branch, $status, $company), 
            'invoice-register-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Paid Invoice Report to PDF
     */
    public function exportPaidInvoicePdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        // Default to today's date
        $dateFrom = $request->get('date_from', Carbon::today()->startOfDay());
        $dateTo = $request->get('date_to', Carbon::today()->endOfDay());
        if (is_string($dateFrom)) { $dateFrom = Carbon::parse($dateFrom)->startOfDay(); }
        if (is_string($dateTo)) { $dateTo = Carbon::parse($dateTo)->endOfDay(); }
        
        // Assigned branches with 'all' option
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $paymentStatus = $request->get('payment_status', 'all');

        $query = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->where('paid_amount', '>', 0);

        $this->applyAssignedBranchFilter($query, $branchId);

        if ($paymentStatus === 'fully_paid') {
            $query->whereRaw('paid_amount >= total_amount');
        } elseif ($paymentStatus === 'partially_paid') {
            $query->whereRaw('paid_amount < total_amount');
        }

        $invoices = $query->orderBy('invoice_date', 'desc')->get();

        $branch = $branchId === 'all' ? null : Branch::find($branchId);
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.paid-invoice-pdf', compact(
            'invoices', 'dateFrom', 'dateTo', 'branch', 'paymentStatus', 'company', 'branchId'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('paid-invoice-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Paid Invoice Report to Excel
     */
    public function exportPaidInvoiceExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        // Default to today's date
        $dateFrom = $request->get('date_from', Carbon::today()->startOfDay());
        $dateTo = $request->get('date_to', Carbon::today()->endOfDay());
        if (is_string($dateFrom)) { $dateFrom = Carbon::parse($dateFrom)->startOfDay(); }
        if (is_string($dateTo)) { $dateTo = Carbon::parse($dateTo)->endOfDay(); }
        
        // Assigned branches with 'all' option
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);
        $paymentStatus = $request->get('payment_status', 'all');

        $query = SalesInvoice::with(['customer'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->where('paid_amount', '>', 0);

        $this->applyAssignedBranchFilter($query, $branchId);

        if ($paymentStatus === 'fully_paid') {
            $query->whereRaw('paid_amount >= total_amount');
        } elseif ($paymentStatus === 'partially_paid') {
            $query->whereRaw('paid_amount < total_amount');
        }

        $invoices = $query->orderBy('invoice_date', 'desc')->get();

        $branch = $branchId === 'all' ? null : Branch::find($branchId);
        $company = current_company();

        return Excel::download(new \App\Exports\PaidInvoiceExport($invoices, $dateFrom, $dateTo, $branch, $paymentStatus, $company), 
            'paid-invoice-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Credit Note Report to PDF
     */
    public function exportCreditNotePdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        // Parse dates if provided as strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);

        $query = \App\Models\Sales\CreditNote::with(['customer'])
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo]);

        $this->applyAssignedBranchFilter($query, $branchId);

        $creditNotes = $query->orderBy('credit_note_date', 'desc')->get();

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.credit-note-pdf', compact(
            'creditNotes', 'dateFrom', 'dateTo', 'branch', 'company'
        ));

        return $pdf->download('credit-note-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Credit Note Report to Excel
     */
    public function exportCreditNoteExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }
        $assignedBranches = auth()->user()->branches()->get();
        $defaultBranchId = $assignedBranches->count() > 1 ? 'all' : ($assignedBranches->first()->id ?? auth()->user()->branch_id);
        $branchId = $request->get('branch_id', $defaultBranchId);

        $query = \App\Models\Sales\CreditNote::with(['customer'])
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo]);

        $this->applyAssignedBranchFilter($query, $branchId);

        $creditNotes = $query->orderBy('credit_note_date', 'desc')->get();

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\CreditNoteExport($creditNotes, $dateFrom, $dateTo, $branch, $company), 
            'credit-note-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Helper method to get aging bucket
     */
    private function getAgingBucket($daysOutstanding)
    {
        if ($daysOutstanding <= 30) return '0-30';
        if ($daysOutstanding <= 60) return '31-60';
        if ($daysOutstanding <= 90) return '61-90';
        return '90+';
    }

    /**
     * Export Branch Profitability Report to PDF
     */
    public function exportBranchProfitabilityPdf(Request $request)
    {
        $this->authorize('view branch performance');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        if (is_string($dateFrom)) { $dateFrom = Carbon::parse($dateFrom)->startOfDay(); }
        if (is_string($dateTo)) { $dateTo = Carbon::parse($dateTo)->endOfDay(); }

        $user = auth()->user();
        $company = $user->company;
        $revenueByBranch = SalesReportAggregator::headerRevenueByBranch(
            (int) $user->company_id,
            $dateFrom,
            $dateTo,
            SalesReportAggregator::companyBranchIds((int) $user->company_id, 'all')
        );

        $costOfGoodsSoldAccountId = \App\Models\SystemSetting::where('key', 'inventory_default_cost_account')->value('value') ?? 173;
        $cogsQuery = DB::table('gl_transactions')
            ->where('chart_account_id', $costOfGoodsSoldAccountId)
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->select('branch_id',
                DB::raw('SUM(CASE WHEN nature = "debit" THEN amount ELSE -amount END) as total_cogs'))
            ->groupBy('branch_id')
            ->get()
            ->keyBy('branch_id');

        $expensesQuery = DB::table('gl_transactions')
            ->join('chart_accounts', 'gl_transactions.chart_account_id', '=', 'chart_accounts.id')
            ->join('account_class_groups', 'chart_accounts.account_class_group_id', '=', 'account_class_groups.id')
            ->join('account_class', 'account_class_groups.class_id', '=', 'account_class.id')
            ->where('account_class_groups.company_id', $company->id)
            ->whereBetween('gl_transactions.date', [$dateFrom, $dateTo])
            ->whereIn('account_class.name', ['expenses', 'expense'])
            ->when($costOfGoodsSoldAccountId, function($q) use ($costOfGoodsSoldAccountId) {
                $q->where('chart_accounts.id', '!=', $costOfGoodsSoldAccountId);
            })
            ->select('gl_transactions.branch_id',
                DB::raw('SUM(CASE WHEN gl_transactions.nature = "debit" THEN gl_transactions.amount ELSE -gl_transactions.amount END) as net_expense'))
            ->groupBy('gl_transactions.branch_id')
            ->get()
            ->keyBy('branch_id');

        $allBranchIds = collect(array_unique(array_merge(
            $revenueByBranch->keys()->toArray(), 
            $cogsQuery->keys()->toArray(),
            $expensesQuery->keys()->toArray()
        )));
        $branches = Branch::whereIn('id', $allBranchIds->all())->get()->keyBy('id');
        $staffCounts = DB::table('branch_user')
            ->whereIn('branch_id', $allBranchIds->all())
            ->selectRaw('branch_id, COUNT(DISTINCT user_id) as staff_count')
            ->groupBy('branch_id')
            ->pluck('staff_count', 'branch_id');
        $branchData = $allBranchIds->map(function ($branchId) use ($revenueByBranch, $cogsQuery, $expensesQuery, $branches, $staffCounts) {
            $totalRevenue = (float)($revenueByBranch[$branchId] ?? 0);
            $costOfSales = (float)($cogsQuery[$branchId]->total_cogs ?? 0);
            $grossProfit = $totalRevenue - $costOfSales;
            $operatingExpenses = (float)($expensesQuery[$branchId]->net_expense ?? 0);
            $netProfit = $grossProfit - $operatingExpenses;
            $marginPct = $totalRevenue > 0 ? ($netProfit / $totalRevenue) * 100 : 0;
            $staffCount = (int) ($staffCounts[$branchId] ?? 0);
            $profitPerStaff = $staffCount > 0 ? ($netProfit / $staffCount) : $netProfit;
            return (object)[
                'branch_id' => $branchId,
                'branch' => $branches->get($branchId),
                'total_revenue' => $totalRevenue,
                'cost_of_sales' => $costOfSales,
                'gross_profit' => $grossProfit,
                'operating_expenses' => $operatingExpenses,
                'net_profit' => $netProfit,
                'profit_margin_percentage' => $marginPct,
                'staff_count' => $staffCount,
                'profit_per_staff' => $profitPerStaff,
            ];
        })->sortByDesc('net_profit')->values();

        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.branch-profitability-pdf', compact(
            'branchData', 'dateFrom', 'dateTo', 'company'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('branch-profitability-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Branch Profitability Report to Excel
     */
    public function exportBranchProfitabilityExcel(Request $request)
    {
        $this->authorize('view branch performance');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());

        $branchData = SalesInvoice::with(['branch'])
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->select([
                'branch_id',
                DB::raw('SUM(total_amount) as total_revenue'),
                DB::raw('COUNT(*) as invoice_count')
            ])
            ->groupBy('branch_id')
            ->get();

        // Add placeholder expenses (would need actual expense data)
        $branchData = $branchData->map(function ($branch) {
            $branch->estimated_expenses = $branch->total_revenue * 0.3; // 30% placeholder
            $branch->net_profit = $branch->total_revenue - $branch->estimated_expenses;
            $branch->net_margin_percentage = $branch->total_revenue > 0 
                ? ($branch->net_profit / $branch->total_revenue) * 100 
                : 0;
            return $branch;
        });

        $company = current_company();

        return Excel::download(new \App\Exports\BranchProfitabilityExport($branchData, $dateFrom, $dateTo, $company), 
            'branch-profitability-report-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Customer Statement Report to PDF
     */
    public function exportCustomerStatementPdf(Request $request)
    {
        $this->authorize('view customer reports');
        
        $customerId = $request->get('customer_id');
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        if (!$customerId || !$dateFrom || !$dateTo) {
            abort(400, 'Customer, date from, and date to are required for export');
        }

        $customer = Customer::findOrFail($customerId);
        $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        $dateTo = Carbon::parse($dateTo)->endOfDay();
        $branchId = $request->get('branch_id', $this->defaultCustomerStatementBranchId());

        $openingBalance = $this->customerStatementOpeningBalance((int) $customerId, $dateFrom, $branchId);
        $core = $this->buildCustomerStatementCore((int) $customerId, $dateFrom, $dateTo, $branchId);
        $invoices = $core['invoices'];
        $creditNotes = $core['creditNotes'];
        $transactions = $core['transactions'];

        $transactions = $this->applyCustomerStatementRunningBalances($transactions, $openingBalance);

        $totalInvoices = $invoices->sum('total_amount');
        $totalPayments = $this->customerStatementPeriodPaymentsTotal((int) $customerId, $dateFrom, $dateTo, $branchId);
        $totalCreditNotes = $creditNotes->sum('total_amount');
        $totalPaidInPeriod = $totalPayments + $totalCreditNotes;
        $closingBalance = $this->customerStatementClosingBalance($transactions, $openingBalance);

        $company = current_company();
        $branchName = $branchId === 'all'
            ? 'All Branches'
            : (optional(Branch::find($branchId))->name);

        $pdf = Pdf::loadView('sales.reports.exports.customer-statement-pdf', compact(
            'customer',
            'transactions',
            'dateFrom',
            'dateTo',
            'company',
            'openingBalance',
            'totalInvoices',
            'totalPayments',
            'totalCreditNotes',
            'totalPaidInPeriod',
            'closingBalance',
            'branchName'
        ))->setPaper('a4', 'landscape');

        return $pdf->download('customer-statement-' . $customer->name . '-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Customer Statement Report to Excel
     */
    public function exportCustomerStatementExcel(Request $request)
    {
        $this->authorize('view customer reports');
        
        $customerId = $request->get('customer_id');
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        if (!$customerId || !$dateFrom || !$dateTo) {
            abort(400, 'Customer, date from, and date to are required for export');
        }

        $customer = Customer::findOrFail($customerId);
        $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        $dateTo = Carbon::parse($dateTo)->endOfDay();
        $branchId = $request->get('branch_id', $this->defaultCustomerStatementBranchId());

        $openingBalance = $this->customerStatementOpeningBalance((int) $customerId, $dateFrom, $branchId);
        $core = $this->buildCustomerStatementCore((int) $customerId, $dateFrom, $dateTo, $branchId);
        $invoices = $core['invoices'];
        $creditNotes = $core['creditNotes'];
        $transactions = $core['transactions'];

        $transactions = $this->applyCustomerStatementRunningBalances($transactions, $openingBalance);

        $totalInvoices = $invoices->sum('total_amount');
        $totalPayments = $this->customerStatementPeriodPaymentsTotal((int) $customerId, $dateFrom, $dateTo, $branchId);
        $closingBalance = $this->customerStatementClosingBalance($transactions, $openingBalance);

        $company = current_company();

        return Excel::download(new \App\Exports\CustomerStatementExport($customer, $transactions, $dateFrom, $dateTo, $company),
            'customer-statement-' . $customer->name . '-' . now()->format('Y-m-d') . '.xlsx');
    }

    /**
     * Export Sales Return Report to PDF
     */
    public function exportSalesReturnPdf(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $reason = $request->get('reason');

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        // Build query for return data
        $query = CreditNote::with(['customer', 'items.inventoryItem'])
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        
        // Apply branch filtering
        $this->applyBranchFilter($query, $branchId);

        // Apply reason filter if provided
        if ($reason) {
            $query->where('reason_code', $reason);
        }

        $returnData = $query->get();

        // Transform return data for display
        $returnData = $returnData->map(function ($creditNote) {
            $creditNote->return_date = $creditNote->credit_note_date;
            $creditNote->original_invoice_id = $creditNote->sales_invoice_id;
            $creditNote->original_invoice_number = $creditNote->sales_invoice_number ?? 'N/A';
            $creditNote->customer_name = $creditNote->customer->name ?? 'Unknown Customer';
            
            // Get first item for display
            $firstItem = $creditNote->items->first();
            if ($firstItem) {
                $creditNote->item_name = $firstItem->item_name ?? 'Unknown Item';
                $creditNote->item_code = $firstItem->item_code ?? 'N/A';
                $creditNote->quantity = $firstItem->quantity;
                $creditNote->unit_price = $firstItem->unit_price;
                $creditNote->return_value = $firstItem->line_total;
            } else {
                $creditNote->item_name = 'No Items';
                $creditNote->item_code = 'N/A';
                $creditNote->quantity = 0;
                $creditNote->unit_price = 0;
                $creditNote->return_value = 0;
            }
            
            $creditNote->reason = $creditNote->reason_code ?? 'unknown';
            $creditNote->status = $creditNote->status ?? 'processed';
            
            return $creditNote;
        });

        // Calculate summary statistics
        $totalReturnValue = $returnData->sum('return_value');
        $totalReturns = $returnData->count();
        
        // Get gross sales for comparison
        $grossSalesQuery = SalesInvoice::whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        $this->applyBranchFilter($grossSalesQuery, $branchId);
        $grossSales = $grossSalesQuery->sum('total_amount');

        $returnRate = $grossSales > 0 ? ($totalReturnValue / $grossSales) * 100 : 0;
        $netSales = $grossSales - $totalReturnValue;

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        $pdf = Pdf::loadView('sales.reports.exports.sales-return-pdf', compact(
            'returnData', 'dateFrom', 'dateTo', 'branch', 'reason', 'company', 'grossSales'
        ));

        return $pdf->download('sales-return-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export Sales Return Report to Excel
     */
    public function exportSalesReturnExcel(Request $request)
    {
        $this->authorize('view sales reports');
        
        $dateFrom = $request->get('date_from', Carbon::now()->startOfMonth());
        $dateTo = $request->get('date_to', Carbon::now()->endOfMonth());
        $branchId = $request->get('branch_id', auth()->user()->branch_id);
        $reason = $request->get('reason');

        // Parse dates if they are strings
        if (is_string($dateFrom)) {
            $dateFrom = Carbon::parse($dateFrom)->startOfDay();
        }
        if (is_string($dateTo)) {
            $dateTo = Carbon::parse($dateTo)->endOfDay();
        }

        // Build query for return data
        $query = CreditNote::with(['customer', 'items.inventoryItem'])
            ->whereBetween('credit_note_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled');
        
        // Apply branch filtering
        $this->applyBranchFilter($query, $branchId);

        // Apply reason filter if provided
        if ($reason) {
            $query->where('reason_code', $reason);
        }

        $returnData = $query->get();

        // Transform return data for display
        $returnData = $returnData->map(function ($creditNote) {
            $creditNote->return_date = $creditNote->credit_note_date;
            $creditNote->original_invoice_id = $creditNote->sales_invoice_id;
            $creditNote->original_invoice_number = $creditNote->sales_invoice_number ?? 'N/A';
            $creditNote->customer_name = $creditNote->customer->name ?? 'Unknown Customer';
            
            // Get first item for display
            $firstItem = $creditNote->items->first();
            if ($firstItem) {
                $creditNote->item_name = $firstItem->item_name ?? 'Unknown Item';
                $creditNote->item_code = $firstItem->item_code ?? 'N/A';
                $creditNote->quantity = $firstItem->quantity;
                $creditNote->unit_price = $firstItem->unit_price;
                $creditNote->return_value = $firstItem->line_total;
            } else {
                $creditNote->item_name = 'No Items';
                $creditNote->item_code = 'N/A';
                $creditNote->quantity = 0;
                $creditNote->unit_price = 0;
                $creditNote->return_value = 0;
            }
            
            $creditNote->reason = $creditNote->reason_code ?? 'unknown';
            $creditNote->status = $creditNote->status ?? 'processed';
            
            return $creditNote;
        });

        $branch = ($branchId !== 'all') ? Branch::find($branchId) : null;
        $company = current_company();

        return Excel::download(new \App\Exports\SalesReturnExport($returnData, $dateFrom, $dateTo, $branch, $reason, $company), 
            'sales-return-report-' . now()->format('Y-m-d') . '.xlsx');
    }

}
