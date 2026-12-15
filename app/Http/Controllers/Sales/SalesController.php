<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Sales\CashSale;
use App\Models\Sales\CreditNote;
use App\Models\Sales\Delivery;
use App\Models\Sales\PosSale;
use App\Models\Sales\SalesInvoice;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesProforma;
use Illuminate\Support\Facades\Cache;

class SalesController extends Controller
{
    /**
     * Display the sales dashboard
     */
    public function index()
    {
        $user = auth()->user();
        $branchId = $user->branch_id;
        $month = now()->month;

        $stats = Cache::remember("sales_hub_stats_branch_{$branchId}", 120, function () use ($branchId, $month) {
            $proformaBase = SalesProforma::forBranch($branchId);
            $orderBase = SalesOrder::forBranch($branchId);
            $invoiceBase = SalesInvoice::forBranch($branchId);
            $deliveryBase = Delivery::forBranch($branchId);
            $creditBase = CreditNote::forBranch($branchId);
            $cashBase = CashSale::forBranch($branchId);
            $posBase = PosSale::forBranch($branchId);

            $draftProformas = (clone $proformaBase)->where('status', 'draft')->count();
            $draftOrders = (clone $orderBase)->where('status', 'draft')->count();
            $draftInvoices = (clone $invoiceBase)->where('status', 'draft')->count();
            $draftDeliveries = (clone $deliveryBase)->where('status', 'draft')->count();
            $draftCreditNotes = (clone $creditBase)->where('status', 'draft')->count();

            return [
                'total_proformas' => (clone $proformaBase)->count(),
                'accepted_orders' => (clone $orderBase)->where('status', 'approved')->count(),
                'draft_items_total' => $draftProformas + $draftOrders + $draftInvoices + $draftDeliveries + $draftCreditNotes,
                'draft_proformas' => $draftProformas,
                'draft_orders' => $draftOrders,
                'draft_invoices' => $draftInvoices,
                'draft_deliveries' => $draftDeliveries,
                'draft_credit_notes' => $draftCreditNotes,
                'proformas_this_month' => (clone $proformaBase)->whereMonth('proforma_date', $month)->count(),
                'total_invoices' => (clone $invoiceBase)->count(),
                'paid_invoices' => (clone $invoiceBase)->where('status', 'paid')->count(),
                'unpaid_invoices' => (clone $invoiceBase)->where('balance_due', '>', 0)->count(),
                'invoices_this_month' => (clone $invoiceBase)->whereMonth('created_at', $month)->count(),
                'analytics_invoices_month' => (clone $invoiceBase)->whereMonth('created_at', $month)->count(),
                'analytics_orders_month' => (clone $orderBase)->whereMonth('created_at', $month)->count(),
                'analytics_cash_sales_month' => (clone $cashBase)->whereMonth('created_at', $month)->count(),
                'analytics_pos_sales_month' => (clone $posBase)->whereMonth('created_at', $month)->count(),
                'analytics_proformas_month' => (clone $proformaBase)->whereMonth('created_at', $month)->count(),
                'customers' => Customer::forBranch($branchId)->count(),
                'module_proformas' => (clone $proformaBase)->count(),
                'module_orders' => (clone $orderBase)->count(),
                'module_deliveries' => (clone $deliveryBase)->count(),
                'module_invoices' => (clone $invoiceBase)->count(),
                'module_credit_notes' => (clone $creditBase)->count(),
                'module_cash_sales' => (clone $cashBase)->count(),
                'module_pos_sales' => (clone $posBase)->count(),
            ];
        });

        $recentProformas = SalesProforma::forBranch($branchId)
            ->with('customer')
            ->latest('proforma_date')
            ->limit(10)
            ->get();

        return view('sales.index', compact('stats', 'recentProformas'));
    }

    /**
     * Test authentication endpoint for debugging
     */
    public function testAuth()
    {
        return response()->json([
            'authenticated' => auth()->check(),
            'user' => auth()->user() ? auth()->user()->name : null,
            'branch_id' => auth()->user() ? auth()->user()->branch_id : null,
            'timestamp' => now()->toDateTimeString(),
        ]);
    }
}