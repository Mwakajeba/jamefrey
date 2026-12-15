<?php

namespace App\Models;

use App\Models\Sales\SalesInvoice;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesProforma;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Vinkla\Hashids\Facades\Hashids;

class Customer extends Model
{
    public static function resolveCashDepositChartAccountId(): int
    {
        $byCode = \App\Models\ChartAccount::query()
            ->where('account_code', '1020')
            ->first();
        if ($byCode) {
            return (int) $byCode->id;
        }

        $byName = \App\Models\ChartAccount::query()
            ->where('account_name', 'like', '%cash%deposit%')
            ->orderBy('id')
            ->first();
        if ($byName) {
            return (int) $byName->id;
        }

        return 28;
    }

    public function getCashDepositBalanceByCurrency(?string $currency = null): float
    {
        $functionalCurrency = \App\Models\SystemSetting::getValue(
            'functional_currency',
            auth()->user()->company->functional_currency ?? 'TZS'
        );
        $selectedCurrency = self::normalizeCurrencyCode($currency ?: $functionalCurrency);
        $cashDepositChartId = self::resolveCashDepositChartAccountId();

        // Get customer collateral IDs once so we can avoid double-counting those receipts.
        $collateralIds = $this->cashCollaterals()->pluck('id');

        // If customer has a cash collateral account, use the same ledger source
        // as cash collateral screens so balances always match exactly.
        if ($collateralIds->isNotEmpty()) {
            $collateralDeposits = \App\Models\Receipt::query()
                ->whereIn('reference', $collateralIds)
                ->where('reference_type', 'Deposit')
                ->with('bankAccount:id,currency')
                ->get()
                ->filter(function ($receipt) use ($selectedCurrency, $functionalCurrency) {
                    $receiptCurrency = self::normalizeCurrencyCode(
                        ($receipt->bankAccount->currency ?? null)
                        ?? $receipt->currency
                        ?? $functionalCurrency
                    );

                    return $receiptCurrency === $selectedCurrency;
                })
                ->sum('amount');

            $collateralWithdrawals = \App\Models\Payment::query()
                ->whereIn('reference', $collateralIds)
                ->where('reference_type', 'Withdrawal')
                ->with('bankAccount:id,currency')
                ->get()
                ->filter(function ($payment) use ($selectedCurrency, $functionalCurrency) {
                    $paymentCurrency = self::normalizeCurrencyCode(
                        ($payment->bankAccount->currency ?? null)
                        ?? $payment->currency
                        ?? $functionalCurrency
                    );

                    return $paymentCurrency === $selectedCurrency;
                })
                ->sum('amount');

            $collateralJournalUsage = \App\Models\Journal::query()
                ->where('customer_id', $this->id)
                ->whereIn('reference_type', ['sales_invoice_payment', 'cash_sale_payment'])
                ->with('items')
                ->get()
                ->filter(function ($journal) use ($selectedCurrency, $functionalCurrency) {
                    $journalCurrency = self::normalizeCurrencyCode(
                        \App\Models\Sales\SalesInvoice::where('invoice_number', $journal->reference)->value('currency')
                        ?? $functionalCurrency
                    );
                    return $journalCurrency === $selectedCurrency;
                })
                ->sum(function ($journal) use ($cashDepositChartId) {
                    return (float) $journal->items
                        ->where('nature', 'debit')
                        ->where('chart_account_id', $cashDepositChartId)
                        ->sum('amount');
                });

            $collateralReceiptVoucherUsageQuery = \App\Models\Receipt::query()
                ->whereRaw('LOWER(COALESCE(payee_type, "")) = ?', ['customer'])
                ->where('payee_id', $this->id)
                ->whereIn('payment_method', ['cash', 'cash_deposit'])
                ->where(function ($query) {
                    $query->whereNull('reference_type')
                        ->orWhere('reference_type', 'manual');
                });

            $collateralReceiptVoucherUsage = $collateralReceiptVoucherUsageQuery
                ->with('bankAccount:id,currency')
                ->get()
                ->filter(function ($receipt) use ($selectedCurrency, $functionalCurrency) {
                    $receiptCurrency = self::normalizeCurrencyCode(
                        ($receipt->bankAccount->currency ?? null)
                        ?? $receipt->currency
                        ?? $functionalCurrency
                    );

                    return $receiptCurrency === $selectedCurrency;
                })
                ->sum('amount');

            $collateralBalance = (float) $collateralDeposits
                - ((float) $collateralWithdrawals + (float) $collateralJournalUsage + (float) $collateralReceiptVoucherUsage);
            return max(0, round($collateralBalance, 2));
        }

        // Receipts posted as direct deposits for this customer (excluding collateral deposits).
        $hasReceiptCurrency = self::tableHasColumn('receipts', 'currency');
        $hasBankCurrency = self::tableHasColumn('bank_accounts', 'currency');
        $hasCashDepositCurrency = self::tableHasColumn('cash_deposits', 'currency');
        $hasPaymentCurrency = self::tableHasColumn('payments', 'currency');
        $hasReceiptPaymentMethod = self::tableHasColumn('receipts', 'payment_method');

        $depositReceipts = \App\Models\Receipt::query()
            ->whereRaw('LOWER(COALESCE(payee_type, "")) = ?', ['customer'])
            ->where('payee_id', $this->id)
            ->where('reference_type', 'Deposit')
            ->when($collateralIds->isNotEmpty(), function ($query) use ($collateralIds) {
                $query->whereNotIn('reference', $collateralIds);
            })
            ->with('bankAccount:id,currency')
            ->get()
            ->filter(function ($receipt) use ($selectedCurrency, $functionalCurrency, $hasReceiptCurrency, $hasBankCurrency) {
                $receiptCurrency = self::normalizeCurrencyCode(
                    ($hasReceiptCurrency ? $receipt->currency : null)
                    ?? ($hasBankCurrency ? ($receipt->bankAccount->currency ?? null) : null)
                    ?? $functionalCurrency
                );
                return $receiptCurrency === $selectedCurrency;
            })
            ->sum('amount');

        // Legacy cash deposits table values.
        $legacyCashDepositsQuery = $this->cashDeposits();
        if ($hasCashDepositCurrency) {
            $legacyCashDepositsQuery->where(function ($q) use ($selectedCurrency) {
                $q->whereNull('currency')
                    ->orWhere('currency', $selectedCurrency);
            });
        }
        $legacyCashDeposits = $legacyCashDepositsQuery->sum('amount');

        // Cash collateral deposits (only amounts in selected currency).
        $collateralDepositsQuery = \App\Models\Receipt::query()
            ->whereIn('reference', $collateralIds)
            ->where('reference_type', 'Deposit');
        if ($hasReceiptCurrency || $hasBankCurrency) {
            $collateralDepositsQuery->where(function ($receiptQuery) use ($selectedCurrency, $functionalCurrency, $hasReceiptCurrency, $hasBankCurrency) {
                if ($hasReceiptCurrency) {
                    $receiptQuery->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [$functionalCurrency, $selectedCurrency]);
                }

                if ($hasBankCurrency) {
                    $receiptQuery->orWhereExists(function ($bankQuery) use ($selectedCurrency) {
                        $bankQuery->select(\DB::raw(1))
                            ->from('bank_accounts')
                            ->whereColumn('bank_accounts.id', 'receipts.bank_account_id')
                            ->whereRaw('UPPER(COALESCE(bank_accounts.currency, "TZS")) = ?', [$selectedCurrency]);
                    });
                }
            });
        }
        $collateralDeposits = $collateralDepositsQuery->sum('amount');

        $totalDeposits = (float) $depositReceipts + (float) $legacyCashDeposits + (float) $collateralDeposits;

        // Amount consumed via sales/cash-sale journals from cash deposit account.
        $journalUsage = \App\Models\Journal::query()
            ->where('customer_id', $this->id)
            ->whereIn('reference_type', ['sales_invoice_payment', 'cash_sale_payment'])
            ->with('items')
            ->get()
            ->filter(function ($journal) use ($selectedCurrency, $functionalCurrency) {
                $journalCurrency = self::normalizeCurrencyCode(
                    \App\Models\Sales\SalesInvoice::where('invoice_number', $journal->reference)->value('currency')
                    ?? $functionalCurrency
                );
                return $journalCurrency === $selectedCurrency;
            })
            ->sum(function ($journal) use ($cashDepositChartId) {
                return (float) $journal->items
                    ->where('nature', 'debit')
                    ->where('chart_account_id', $cashDepositChartId)
                    ->sum('amount');
            });

        // Receipt vouchers or manual receipts recorded as cash_deposit usage.
        $receiptUsageQuery = \App\Models\Receipt::query()
            ->whereRaw('LOWER(COALESCE(payee_type, "")) = ?', ['customer'])
            ->where('payee_id', $this->id);
        if ($hasReceiptPaymentMethod) {
            $receiptUsageQuery->whereIn('payment_method', ['cash_deposit', 'cash']);
        } else {
            $receiptUsageQuery->whereRaw('1 = 0');
        }
        if ($hasReceiptCurrency) {
            $receiptUsageQuery->whereRaw('UPPER(COALESCE(currency, ?)) = ?', [$functionalCurrency, $selectedCurrency]);
        }
        $receiptUsage = $receiptUsageQuery->sum('amount');

        // Legacy payment records tied to specific cash deposit rows.
        $legacyUsageQuery = $this->payments()->whereNotNull('cash_deposit_id');
        if ($hasPaymentCurrency) {
            $legacyUsageQuery->where(function ($q) use ($selectedCurrency) {
                $q->whereNull('currency')
                    ->orWhere('currency', $selectedCurrency);
            });
        }
        $legacyUsage = $legacyUsageQuery->sum('amount');

        $availableBalance = $totalDeposits - ((float) $legacyUsage + (float) $journalUsage + (float) $receiptUsage);

        return max(0, round($availableBalance, 2));
    }

    private static function normalizeCurrencyCode(?string $currency): string
    {
        $normalized = strtoupper(trim((string) ($currency ?: 'TZS')));
        $aliases = [
            'TSH' => 'TZS',
            'TSHS' => 'TZS',
            'SHS' => 'TZS',
            'TSHS.' => 'TZS',
            'US$' => 'USD',
            '$' => 'USD',
        ];

        return $aliases[$normalized] ?? $normalized;
    }

    private static function tableHasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = Schema::hasColumn($table, $column);
        }
        return $cache[$key];
    }

    use HasFactory,LogsActivity;

    protected $fillable = [
        'customerNo',
        'name',
        'description',
        'phone',
        'email',
        'branch_id',
        'company_id',
        'has_cash_deposit',
        'status',
        'credit_limit',
        'company_name',
        'company_registration_number',
        'tin_number',
        'vat_number',
    ];


    protected $casts = [
        'has_cash_deposit' => 'boolean',
    ];




    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function collaterals()
    {
        return $this->hasMany(CashDeposit::class);
    }



    // Mutator for customer number
    public function setCustomerNoAttribute($value)
    {
        if (empty($value)) {
            $this->attributes['customerNo'] = 100000 + (self::max('id') ?? 0) + 1;
        } else {
            $this->attributes['customerNo'] = $value;
        }
    }


    /**
     * Get the customer's available cash deposit balance (only actual cash deposits)
     * This is used for cash deposit payment validation
     * Includes both CashDeposit and CashCollateral balances
     */
    public function getCashDepositBalanceAttribute()
    {
        return $this->getCashDepositBalanceByCurrency();
     }

    /**
     * Get the customer's complete account balance
     * (Available cash deposits + Total receipts - Total payments - Journal cash deposit usage)
     */
    public function getCompleteAccountBalanceAttribute()
    {
        // Get total cash deposits
        $totalDeposits = $this->cashDeposits()->sum('amount');
        
        // Get total amount used from cash deposits via old payment system
        $totalUsedFromDeposits = $this->payments()
            ->whereNotNull('cash_deposit_id')
            ->sum('amount');
        
        // Get total amount used from cash deposits via new journal system
        // This checks for debits to the cash deposit account (ID 28) for this customer
        $totalUsedFromJournals = \App\Models\Journal::where('customer_id', $this->id)
            ->whereIn('reference_type', ['sales_invoice_payment', 'cash_sale_payment'])
            ->join('journal_items', 'journals.id', '=', 'journal_items.journal_id')
            ->where('journal_items.chart_account_id', 28) // Cash Deposits account
            ->where('journal_items.nature', 'debit')
            ->sum('journal_items.amount');
        
        // Available cash deposits = total deposits - used amount from both systems
        $availableDeposits = $totalDeposits - ($totalUsedFromDeposits + $totalUsedFromJournals);
        
        // Get other receipts and payments (bank transactions)
        $totalReceipts = $this->receipts()->sum('amount');
        $totalPayments = $this->payments()
            ->whereNull('cash_deposit_id') // Exclude cash deposit payments
            ->sum('amount');
        
        return $availableDeposits + $totalReceipts - $totalPayments;
    }

    /**
     * Get available cash deposits for the customer (excluding used amounts)
     */
    public function getAvailableCashDeposits()
    {
        $deposits = $this->cashDeposits()->with('type')->get();
        
        // Calculate available amount for each deposit
        foreach ($deposits as $deposit) {
            $usedAmount = $this->payments()
                ->where('cash_deposit_id', $deposit->id)
                ->sum('amount');
            
            $deposit->available_amount = max(0, $deposit->amount - $usedAmount);
        }
        
        // Return only deposits with available amount > 0
        return $deposits->filter(function ($deposit) {
            return $deposit->available_amount > 0;
        });
    }

    // Sales Relationships
    public function salesOrders()
    {
        return $this->hasMany(SalesOrder::class);
    }

    public function salesProformas()
    {
        return $this->hasMany(SalesProforma::class);
    }

    public function salesInvoices()
    {
        return $this->hasMany(SalesInvoice::class);
    }

    public function salesDeliveries()
    {
        return $this->hasMany(\App\Models\Sales\Delivery::class);
    }

    // Financial Relationships
    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function receipts()
    {
        return $this->hasMany(Receipt::class, 'payee_id')->where('payee_type', 'customer');
    }

    public function journals()
    {
        return $this->hasMany(Journal::class);
    }

    public function glTransactions()
    {
        return $this->hasMany(GlTransaction::class);
    }

    public function cashDeposits()
    {
        return $this->hasMany(CashDeposit::class);
    }

    public function cashCollaterals()
    {
        return $this->hasMany(CashCollateral::class);
    }

    public function rentalCustomerDeposits()
    {
        return $this->hasMany(\App\Models\RentalEventEquipment\CustomerDeposit::class);
    }


    // Computed Attributes
    public function getTotalOrdersAttribute()
    {
        return $this->salesOrders()->count();
    }

    public function getTotalProformasAttribute()
    {
        return $this->salesProformas()->count();
    }

    public function getTotalInvoicesAttribute()
    {
        return $this->salesInvoices()->count();
    }

    public function getTotalDueInvoicesAttribute()
    {
        // Sum balance_due for all invoices that have an outstanding balance
        // Exclude cancelled invoices and only include invoices with balance_due > 0
        return $this->salesInvoices()
            ->where('status', '!=', 'cancelled')
            ->where('balance_due', '>', 0)
            ->sum('balance_due');
    }

    /**
     * Get customer's current outstanding balance (total due invoices)
     */
    public function getCurrentBalance()
    {
        // Calculate directly from sales invoices to avoid attribute accessor issues
        return $this->salesInvoices()
            ->where('status', '!=', 'cancelled')
            ->where('balance_due', '>', 0)
            ->sum('balance_due') ?? 0;
    }

    /**
     * Get available credit (credit limit - current balance)
     * Returns negative value if current balance exceeds credit limit
     */
    public function getAvailableCredit()
    {
        $creditLimit = $this->credit_limit ?? 0;
        if ($creditLimit <= 0) {
            return 0; // No credit limit means no available credit
        }
        $currentBalance = $this->getCurrentBalance();
        return $creditLimit - $currentBalance;
    }

    /**
     * Check if customer has sufficient credit for an amount
     */
    public function hasSufficientCredit($amount)
    {
        $availableCredit = $this->getAvailableCredit();
        return $amount <= $availableCredit;
    }

    public function getTotalPaymentsAttribute()
    {
        return $this->payments()->sum('amount');
    }

    public function getTotalReceiptsAttribute()
    {
        return $this->receipts()->sum('amount');
    }

    public function getAccountBalanceAttribute()
    {
        $debits = $this->glTransactions()->where('nature', 'debit')->sum('amount');
        $credits = $this->glTransactions()->where('nature', 'credit')->sum('amount');
        return $debits - $credits;
    }

    public function getEncodedIdAttribute()
    {
        return Hashids::encode($this->id);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeInactive($query)
    {
        return $query->where('status', 'inactive');
    }

    public function scopeSuspended($query)
    {
        return $query->where('status', 'suspended');
    }

    public function scopeForBranch($query, $branchId)
    {
        return $query->where('branch_id', $branchId);
    }

    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    // Accessors
    public function getStatusBadgeAttribute()
    {
        $badges = [
            'active' => '<span class="badge bg-success">Active</span>',
            'inactive' => '<span class="badge bg-secondary">Inactive</span>',
            'suspended' => '<span class="badge bg-warning">Suspended</span>',
        ];

        return $badges[$this->status] ?? '<span class="badge bg-secondary">Unknown</span>';
    }

    public function getIsActiveAttribute()
    {
        return $this->status === 'active';
    }

}
