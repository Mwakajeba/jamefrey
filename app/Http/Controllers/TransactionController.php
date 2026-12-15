<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\ChartAccount;
use App\Models\GlTransaction;
use Vinkla\Hashids\Facades\Hashids;
use Yajra\DataTables\Facades\DataTables;

class TransactionController extends Controller
{
    public function doubleEntries($accountId)
    {
        $account_id = Hashids::decode($accountId)[0] ?? null;
        if (!$account_id) {
            abort(404, 'Account not found');
        }

        $account = ChartAccount::with(['accountClassGroup.accountClass'])
            ->findOrFail($account_id);

        $totals = GlTransaction::where('chart_account_id', $account_id)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN nature = 'debit' THEN amount ELSE 0 END), 0) as total_debit,
                COALESCE(SUM(CASE WHEN nature = 'credit' THEN amount ELSE 0 END), 0) as total_credit
            ")
            ->first();

        $totalDebit = (float) ($totals->total_debit ?? 0);
        $totalCredit = (float) ($totals->total_credit ?? 0);
        $finalBalance = $totalDebit - $totalCredit;

        return view('transactions.double-entries', [
            'chartAccount' => $account,
            'account_name' => $account->account_name,
            'accountEncodedId' => $accountId,
            'totalDebit' => $totalDebit,
            'totalCredit' => $totalCredit,
            'balance' => $finalBalance,
        ]);
    }

    public function doubleEntriesData(Request $request, $accountId)
    {
        $account_id = Hashids::decode($accountId)[0] ?? null;
        if (!$account_id) {
            return response()->json(['error' => 'Account not found'], 404);
        }

        $query = GlTransaction::query()
            ->where('chart_account_id', $account_id)
            ->with([
                'journal',
                'paymentVoucher',
                'bill',
                'receipt.salesInvoice',
                'posSale',
                'cashSale',
                'cashPurchase',
                'purchaseInvoice',
            ]);

        $balanceCache = [];

        return DataTables::eloquent($query)
            ->addColumn('formatted_date', function (GlTransaction $transaction) {
                return $transaction->date ? $transaction->date->format('d-m-Y') : 'N/A';
            })
            ->addColumn('reference_html', function (GlTransaction $transaction) {
                return $this->buildReferenceHtml($transaction);
            })
            ->addColumn('description_limited', function (GlTransaction $transaction) {
                return e(Str::limit($transaction->description ?? '', 50));
            })
            ->addColumn('type_badge', function (GlTransaction $transaction) {
                $type = $transaction->transaction_type ?? '';
                $class = match ($type) {
                    'journal' => 'primary',
                    'payment' => 'success',
                    'receipt' => 'info',
                    default => 'warning',
                };

                return '<span class="badge bg-' . $class . '">' . e(ucfirst($type)) . '</span>';
            })
            ->addColumn('debit_html', function (GlTransaction $transaction) {
                if ($transaction->nature !== 'debit' || (float) $transaction->amount <= 0) {
                    return '<span class="text-muted">-</span>';
                }

                $url = route(
                    'accounting.transactions.details',
                    [Hashids::encode($transaction->id), $transaction->transaction_type]
                );

                return '<a href="' . e($url) . '" class="text-decoration-none fw-bold text-success">'
                    . number_format((float) $transaction->amount, 2)
                    . '</a>';
            })
            ->addColumn('credit_html', function (GlTransaction $transaction) {
                if ($transaction->nature !== 'credit' || (float) $transaction->amount <= 0) {
                    return '<span class="text-muted">-</span>';
                }

                $url = route(
                    'accounting.transactions.details',
                    [Hashids::encode($transaction->id), $transaction->transaction_type]
                );

                return '<a href="' . e($url) . '" class="text-decoration-none fw-bold text-danger">'
                    . number_format((float) $transaction->amount, 2)
                    . '</a>';
            })
            ->addColumn('running_balance_html', function (GlTransaction $transaction) use ($account_id, &$balanceCache) {
                $balance = $this->runningBalanceFor($transaction, $account_id, $balanceCache);
                $class = $balance >= 0 ? 'text-success' : 'text-danger';

                return '<span class="fw-bold ' . $class . '">' . number_format($balance, 2) . '</span>';
            })
            ->filterColumn('description_limited', function ($query, $keyword) {
                $query->where('description', 'like', "%{$keyword}%");
            })
            ->filterColumn('formatted_date', function ($query, $keyword) {
                $query->where('date', 'like', "%{$keyword}%");
            })
            ->filterColumn('type_badge', function ($query, $keyword) {
                $query->where('transaction_type', 'like', "%{$keyword}%");
            })
            ->filterColumn('reference_html', function ($query, $keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->where('description', 'like', "%{$keyword}%")
                        ->orWhere('transaction_id', 'like', "%{$keyword}%")
                        ->orWhere('transaction_type', 'like', "%{$keyword}%");
                });
            })
            ->orderColumn('formatted_date', 'date $1')
            ->orderColumn('type_badge', 'transaction_type $1')
            ->orderColumn('description_limited', 'description $1')
            ->orderColumn('debit_html', "CASE WHEN nature = 'debit' THEN amount ELSE 0 END $1")
            ->orderColumn('credit_html', "CASE WHEN nature = 'credit' THEN amount ELSE 0 END $1")
            ->orderColumn('running_balance_html', 'id $1')
            ->rawColumns([
                'reference_html',
                'type_badge',
                'debit_html',
                'credit_html',
                'running_balance_html',
            ])
            ->make(true);
    }

    public function showTransactionDetails($transactionId, $transactionType = null)
    {
        $decodedId = Hashids::decode($transactionId);
        if (empty($decodedId)) {
            abort(404, 'Transaction not found');
        }

        $transactionId = $decodedId[0];

        $transaction = GlTransaction::with([
            'chartAccount',
            'journal',
            'paymentVoucher',
            'bill',
            'receipt.salesInvoice',
            'posSale',
            'cashSale',
            'cashPurchase',
            'purchaseInvoice',
        ])->findOrFail($transactionId);

        $allRelatedTransactions = GlTransaction::where('transaction_id', $transaction->transaction_id)
            ->where('transaction_type', $transaction->transaction_type)
            ->with(['chartAccount'])
            ->orderBy('date', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();

        $debitTransactions = $allRelatedTransactions->where('nature', 'debit');
        $creditTransactions = $allRelatedTransactions->where('nature', 'credit');

        $totalDebit = $debitTransactions->sum('amount');
        $totalCredit = $creditTransactions->sum('amount');
        $balance = $totalDebit - $totalCredit;

        return view('transactions.transaction-details', compact(
            'transaction',
            'allRelatedTransactions',
            'debitTransactions',
            'creditTransactions',
            'totalDebit',
            'totalCredit',
            'balance'
        ));
    }

    /**
     * Chronological running balance for one GL row (date, created_at, id).
     */
    protected function runningBalanceFor(GlTransaction $transaction, int $accountId, array &$cache): float
    {
        if (array_key_exists($transaction->id, $cache)) {
            return $cache[$transaction->id];
        }

        $balance = (float) GlTransaction::where('chart_account_id', $accountId)
            ->where(function ($q) use ($transaction) {
                $q->where('date', '<', $transaction->date)
                    ->orWhere(function ($sameDate) use ($transaction) {
                        $sameDate->where('date', '=', $transaction->date)
                            ->where(function ($created) use ($transaction) {
                                $created->where('created_at', '<', $transaction->created_at)
                                    ->orWhere(function ($sameCreated) use ($transaction) {
                                        $sameCreated->where('created_at', '=', $transaction->created_at)
                                            ->where('id', '<=', $transaction->id);
                                    });
                            });
                    });
            })
            ->selectRaw("COALESCE(SUM(CASE WHEN nature = 'debit' THEN amount ELSE -amount END), 0) as balance")
            ->value('balance');

        return $cache[$transaction->id] = $balance;
    }

    protected function buildReferenceHtml(GlTransaction $transaction): string
    {
        try {
            if ($transaction->transaction_type === 'pos_sale' && $transaction->posSale) {
                $url = route('sales.pos.show', $transaction->posSale->encoded_id);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($transaction->posSale->pos_number) . '</a>';
            }

            if ($transaction->transaction_type === 'cash_sale' && $transaction->cashSale) {
                $url = route('sales.cash-sales.show', $transaction->cashSale->encoded_id);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($transaction->cashSale->sale_number) . '</a>';
            }

            if ($transaction->transaction_type === 'cash_purchase' && $transaction->cashPurchase) {
                $url = route('purchases.cash-purchases.show', $transaction->cashPurchase->encoded_id);
                $label = 'CP-' . str_pad((string) $transaction->cashPurchase->id, 6, '0', STR_PAD_LEFT);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($label) . '</a>';
            }

            if ($transaction->transaction_type === 'payment' && $transaction->paymentVoucher) {
                $payment = $transaction->paymentVoucher;
                $paymentReference = null;
                $description = trim($transaction->description ?? '');

                if ($payment->reference_number && stripos($payment->reference_number, 'PV-') === 0) {
                    $paymentReference = $payment->reference_number;
                } elseif ($description) {
                    if (preg_match('/Payment\s+voucher\s+(PV-[A-Z0-9]+)/i', $description, $matches)) {
                        $paymentReference = strtoupper($matches[1]);
                    } elseif (preg_match('/(PV-[A-Z0-9]+)/i', $description, $matches)) {
                        $paymentReference = strtoupper($matches[1]);
                    }
                }

                if (!$paymentReference) {
                    $paymentReference = $payment->reference;
                }

                $url = route('accounting.payment-vouchers.show', $payment->hash_id);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($paymentReference) . '</a>';
            }

            if ($transaction->transaction_type === 'bill' && $transaction->bill) {
                $bill = $transaction->bill;
                $billReference = null;
                $description = trim($transaction->description ?? '');

                if ($description) {
                    if (preg_match('/Bill\s+purchase\s+(BILL-\d{8}-\d+)/i', $description, $matches)) {
                        $billReference = strtoupper($matches[1]);
                    } elseif (preg_match('/(BILL-\d{8}-\d+)/i', $description, $matches)) {
                        $billReference = strtoupper($matches[1]);
                    } elseif (preg_match('/(BILL-[\d-]+)/i', $description, $matches)) {
                        $billReference = strtoupper($matches[1]);
                    }
                }

                if (!$billReference) {
                    $billReference = $bill->reference;
                }

                $url = route('accounting.bill-purchases.show', $bill);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($billReference) . '</a>';
            }

            if ($transaction->transaction_type === 'purchase_invoice' && $transaction->purchaseInvoice) {
                $url = route('purchases.purchase-invoices.show', $transaction->purchaseInvoice->encoded_id);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($transaction->purchaseInvoice->invoice_number) . '</a>';
            }

            if ($transaction->transaction_type === 'receipt' && $transaction->receipt) {
                $receipt = $transaction->receipt;
                $isInvoiceReceipt = $receipt->reference_type === 'sales_invoice';
                $invoice = null;

                if ($isInvoiceReceipt) {
                    $invoice = $receipt->getSalesInvoiceAttribute();
                    if (!$invoice && $receipt->reference_number) {
                        $invoice = $receipt->salesInvoice;
                    }
                    if (!$invoice && is_numeric($receipt->reference)) {
                        $invoice = \App\Models\Sales\SalesInvoice::find($receipt->reference);
                    }
                }

                if ($isInvoiceReceipt && $invoice) {
                    $url = route('sales.invoices.show', $invoice->encoded_id);
                    $label = $receipt->reference_number ?? $invoice->invoice_number;
                    return '<a href="' . e($url) . '" class="text-decoration-none">' . e($label) . '</a>';
                }

                $url = route('accounting.receipt-vouchers.show', $receipt->encoded_id);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($receipt->reference) . '</a>';
            }

            if ($transaction->journal) {
                $url = route('accounting.journals.show', $transaction->journal);
                return '<a href="' . e($url) . '" class="text-decoration-none">' . e($transaction->journal->reference) . '</a>';
            }
        } catch (\Throwable $e) {
            // Fall through to plain transaction id
        }

        return e((string) $transaction->transaction_id);
    }
}
