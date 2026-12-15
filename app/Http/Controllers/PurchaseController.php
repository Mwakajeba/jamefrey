<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Purchase\CashPurchase;
use App\Models\Purchase\DebitNote;
use App\Models\Purchase\GoodsReceipt;
use App\Models\Purchase\PurchaseInvoice;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseQuotation;
use App\Models\Purchase\PurchaseRequisition;
use App\Models\Supplier;
use Illuminate\Support\Facades\Cache;

class PurchaseController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $branchId = session('branch_id') ?? $user->branch_id;
        $companyId = (int) $user->company_id;
        $month = now()->month;
        $year = now()->year;
        $branchName = optional($user->branch)->name ?? 'N/A';

        $stats = Cache::remember(
            "purchases_hub_stats:{$companyId}:".($branchId ?: 'all'),
            now()->addMinutes(2),
            function () use ($branchId, $companyId, $month, $year) {
                $qBranch = fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q;

                $quotationsTotal = PurchaseQuotation::query()->tap($qBranch)->count();
                $quotationsApproved = PurchaseQuotation::query()->tap($qBranch)->where('status', 'approved')->count();
                $quotationsDraft = PurchaseQuotation::query()->tap($qBranch)->where('status', 'draft')->count();
                $quotationsThisMonth = PurchaseQuotation::query()->tap($qBranch)
                    ->whereMonth('start_date', $month)->whereYear('start_date', $year)->count();

                $ordersTotal = PurchaseOrder::query()->tap($qBranch)->count();
                $ordersThisMonth = PurchaseOrder::query()->tap($qBranch)
                    ->whereMonth('order_date', $month)->whereYear('order_date', $year)->count();

                $grnTotal = GoodsReceipt::query()->tap($qBranch)->count();
                $invoicesTotal = PurchaseInvoice::query()->tap($qBranch)->count();
                $cashTotal = CashPurchase::where('company_id', $companyId)->tap($qBranch)->count();
                $debitTotal = DebitNote::query()->tap($qBranch)->count();
                $requisitionsTotal = PurchaseRequisition::query()->tap($qBranch)->count();
                $suppliersTotal = Supplier::query()->tap($qBranch)->count();

                $billsThisMonth = Bill::query()
                    ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->whereMonth('created_at', $month)
                    ->whereYear('created_at', $year)
                    ->count();
                $billsTotal = Bill::query()
                    ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->count();

                return [
                    'quotations_total' => $quotationsTotal,
                    'quotations_approved' => $quotationsApproved,
                    'quotations_draft' => $quotationsDraft,
                    'quotations_this_month' => $quotationsThisMonth,
                    'orders_total' => $ordersTotal,
                    'orders_this_month' => $ordersThisMonth,
                    'grn_total' => $grnTotal,
                    'invoices_total' => $invoicesTotal,
                    'cash_total' => $cashTotal,
                    'debit_total' => $debitTotal,
                    'requisitions_total' => $requisitionsTotal,
                    'suppliers_total' => $suppliersTotal,
                    'bills_this_month' => $billsThisMonth,
                    'bills_total' => $billsTotal,
                ];
            }
        );

        $recentQuotations = PurchaseQuotation::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with('supplier:id,name')
            ->latest('start_date')
            ->limit(10)
            ->get();

        return view('purchases.index', compact('stats', 'branchName', 'recentQuotations'));
    }
}
