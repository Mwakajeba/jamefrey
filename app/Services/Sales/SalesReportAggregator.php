<?php

namespace App\Services\Sales;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Inventory\Item as InventoryItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesReportAggregator
{
    public static function boost(): void
    {
        @ini_set('max_execution_time', '0');
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);
        DB::connection()->disableQueryLog();
    }

    public static function companyBranchIds(int $companyId, $branchId): array
    {
        if ($branchId === 'all' || $branchId === null || $branchId === '') {
            return Branch::where('company_id', $companyId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return [(int) $branchId];
    }

    public static function assignedBranchIds(User $user, $branchId): array
    {
        $assigned = $user->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();

        if ($branchId === 'all' || $branchId === null || $branchId === '') {
            return $assigned;
        }

        $branchId = (int) $branchId;

        return in_array($branchId, $assigned, true) ? [$branchId] : [];
    }

    public static function productSales(
        int $companyId,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $branchIds,
        ?int $costBranchId = null
    ): Collection {
        if (empty($branchIds)) {
            return collect();
        }

        $costExpr = self::costPriceSql('ii', 'bip', $costBranchId);

        $invoice = DB::table('sales_invoice_items as sii')
            ->join('sales_invoices as si', 'si.id', '=', 'sii.sales_invoice_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'sii.inventory_item_id')
            ->leftJoin('inventory_item_prices as bip', function ($join) use ($costBranchId) {
                $join->on('bip.item_id', '=', 'sii.inventory_item_id');
                if ($costBranchId) {
                    $join->where('bip.branch_id', '=', $costBranchId);
                } else {
                    $join->whereRaw('1 = 0');
                }
            })
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->whereNull('sii.deleted_at')
            ->groupBy('sii.inventory_item_id')
            ->selectRaw("
                sii.inventory_item_id,
                COALESCE(SUM(sii.quantity), 0) as total_quantity,
                COALESCE(SUM(sii.quantity * sii.unit_price), 0) as total_revenue,
                COALESCE(SUM(sii.quantity * {$costExpr}), 0) as total_cogs
            ");

        $pos = DB::table('pos_sale_items as psi')
            ->join('pos_sales as ps', 'ps.id', '=', 'psi.pos_sale_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'psi.inventory_item_id')
            ->leftJoin('inventory_item_prices as bip', function ($join) use ($costBranchId) {
                $join->on('bip.item_id', '=', 'psi.inventory_item_id');
                if ($costBranchId) {
                    $join->where('bip.branch_id', '=', $costBranchId);
                } else {
                    $join->whereRaw('1 = 0');
                }
            })
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->groupBy('psi.inventory_item_id')
            ->selectRaw("
                psi.inventory_item_id,
                COALESCE(SUM(psi.quantity), 0) as total_quantity,
                COALESCE(SUM(psi.quantity * psi.unit_price), 0) as total_revenue,
                COALESCE(SUM(psi.quantity * {$costExpr}), 0) as total_cogs
            ");

        $cash = DB::table('cash_sale_items as csi')
            ->join('cash_sales as cs', 'cs.id', '=', 'csi.cash_sale_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'csi.inventory_item_id')
            ->leftJoin('inventory_item_prices as bip', function ($join) use ($costBranchId) {
                $join->on('bip.item_id', '=', 'csi.inventory_item_id');
                if ($costBranchId) {
                    $join->where('bip.branch_id', '=', $costBranchId);
                } else {
                    $join->whereRaw('1 = 0');
                }
            })
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->whereNull('csi.deleted_at')
            ->groupBy('csi.inventory_item_id')
            ->selectRaw("
                csi.inventory_item_id,
                COALESCE(SUM(csi.quantity), 0) as total_quantity,
                COALESCE(SUM(csi.quantity * csi.unit_price), 0) as total_revenue,
                COALESCE(SUM(csi.quantity * {$costExpr}), 0) as total_cogs
            ");

        $rows = DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'product_sales')
            ->selectRaw('
                inventory_item_id,
                SUM(total_quantity) as total_quantity,
                SUM(total_revenue) as total_revenue,
                SUM(total_cogs) as total_cogs
            ')
            ->groupBy('inventory_item_id')
            ->orderByDesc('total_revenue')
            ->get();

        $items = InventoryItem::whereIn('id', $rows->pluck('inventory_item_id')->filter()->all())
            ->get(['id', 'name', 'code', 'cost_price', 'unit_cost'])
            ->keyBy('id');

        return $rows->map(function ($row) use ($items) {
            $qty = (float) $row->total_quantity;
            $revenue = (float) $row->total_revenue;
            $cogs = (float) $row->total_cogs;

            return (object) [
                'inventory_item_id' => $row->inventory_item_id,
                'inventoryItem' => $items->get($row->inventory_item_id),
                'total_quantity' => $qty,
                'total_revenue' => $revenue,
                'total_cogs' => $cogs,
                'avg_unit_price' => $qty > 0 ? ($revenue / $qty) : 0,
            ];
        })->values();
    }

    public static function customerSales(
        int $companyId,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $branchIds
    ): Collection {
        if (empty($branchIds)) {
            return collect();
        }

        $invoice = DB::table('sales_invoices as si')
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->groupBy('si.customer_id')
            ->selectRaw('
                si.customer_id,
                COALESCE(SUM(si.total_amount), 0) as total_sales,
                COUNT(*) as invoice_count,
                MIN(si.invoice_date) as first_invoice_date,
                MAX(si.invoice_date) as last_invoice_date
            ');

        $pos = DB::table('pos_sales as ps')
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->groupBy('ps.customer_id')
            ->selectRaw('
                ps.customer_id,
                COALESCE(SUM(ps.total_amount), 0) as total_sales,
                COUNT(*) as invoice_count,
                MIN(ps.sale_date) as first_invoice_date,
                MAX(ps.sale_date) as last_invoice_date
            ');

        $cash = DB::table('cash_sales as cs')
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->groupBy('cs.customer_id')
            ->selectRaw('
                cs.customer_id,
                COALESCE(SUM(cs.total_amount), 0) as total_sales,
                COUNT(*) as invoice_count,
                MIN(cs.sale_date) as first_invoice_date,
                MAX(cs.sale_date) as last_invoice_date
            ');

        $rows = DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'customer_sales')
            ->selectRaw('
                customer_id,
                SUM(total_sales) as total_sales,
                SUM(invoice_count) as invoice_count,
                MIN(first_invoice_date) as first_invoice_date,
                MAX(last_invoice_date) as last_invoice_date
            ')
            ->groupBy('customer_id')
            ->orderByDesc('total_sales')
            ->get();

        $costs = self::customerCosts($companyId, $dateFrom, $dateTo, $branchIds);
        $customerIds = $rows->pluck('customer_id')->filter()->unique()->values()->all();
        $customers = Customer::whereIn('id', $customerIds)->get(['id', 'name', 'phone'])->keyBy('id');
        $outstanding = empty($customerIds)
            ? collect()
            : DB::table('sales_invoices')
                ->whereIn('customer_id', $customerIds)
                ->where('status', '!=', 'cancelled')
                ->where('balance_due', '>', 0)
                ->groupBy('customer_id')
                ->selectRaw('customer_id, SUM(balance_due) as outstanding_balance')
                ->pluck('outstanding_balance', 'customer_id');

        return $rows->map(function ($row) use ($customers, $costs, $outstanding) {
            $totalSales = (float) $row->total_sales;
            $invoiceCount = (int) $row->invoice_count;
            $totalCost = (float) ($costs[$row->customer_id] ?? 0);
            $customer = $customers->get($row->customer_id);

            return (object) [
                'customer_id' => $row->customer_id,
                'customer' => $customer,
                'total_sales' => $totalSales,
                'total_cost' => $totalCost,
                'gross_profit' => $totalSales - $totalCost,
                'invoice_count' => $invoiceCount,
                'avg_invoice_value' => $invoiceCount > 0 ? ($totalSales / $invoiceCount) : 0,
                'first_invoice_date' => $row->first_invoice_date,
                'last_invoice_date' => $row->last_invoice_date,
                'outstanding_balance' => (float) ($outstanding[$row->customer_id] ?? 0),
                'customer_phone' => $customer->phone ?? 'N/A',
            ];
        })->values();
    }

    public static function branchSales(
        int $companyId,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $branchIds
    ): Collection {
        if (empty($branchIds)) {
            return collect();
        }

        $invoice = DB::table('sales_invoices as si')
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->groupBy('si.branch_id')
            ->selectRaw('
                si.branch_id,
                COALESCE(SUM(si.total_amount), 0) as total_sales,
                COUNT(*) as invoice_count,
                COUNT(DISTINCT si.customer_id) as customers_served
            ');

        $pos = DB::table('pos_sales as ps')
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->groupBy('ps.branch_id')
            ->selectRaw('
                ps.branch_id,
                COALESCE(SUM(ps.total_amount), 0) as total_sales,
                COUNT(*) as invoice_count,
                COUNT(DISTINCT ps.customer_id) as customers_served
            ');

        $cash = DB::table('cash_sales as cs')
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->groupBy('cs.branch_id')
            ->selectRaw('
                cs.branch_id,
                COALESCE(SUM(cs.total_amount), 0) as total_sales,
                COUNT(*) as invoice_count,
                COUNT(DISTINCT cs.customer_id) as customers_served
            ');

        $rows = DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'branch_sales')
            ->selectRaw('
                branch_id,
                SUM(total_sales) as total_sales,
                SUM(invoice_count) as invoice_count,
                SUM(customers_served) as customers_served
            ')
            ->groupBy('branch_id')
            ->orderByDesc('total_sales')
            ->get();

        $costs = self::branchCosts($companyId, $dateFrom, $dateTo, $branchIds);
        $branches = Branch::whereIn('id', $rows->pluck('branch_id')->all())->get()->keyBy('id');
        $totalSalesAll = (float) $rows->sum('total_sales');

        return $rows->map(function ($row) use ($branches, $costs, $totalSalesAll) {
            $totalSales = (float) $row->total_sales;
            $invoiceCount = (int) $row->invoice_count;
            $totalCost = (float) ($costs[$row->branch_id] ?? 0);
            $grossProfit = $totalSales - $totalCost;

            return (object) [
                'branch_id' => $row->branch_id,
                'branch' => $branches->get($row->branch_id),
                'total_sales' => $totalSales,
                'total_cost' => $totalCost,
                'gross_profit' => $grossProfit,
                'margin_percentage' => $totalSales > 0 ? ($grossProfit / $totalSales) * 100 : 0,
                'invoice_count' => $invoiceCount,
                'customers_served' => (int) $row->customers_served,
                'avg_invoice_value' => $invoiceCount > 0 ? ($totalSales / $invoiceCount) : 0,
                'contribution_percentage' => $totalSalesAll > 0 ? ($totalSales / $totalSalesAll) * 100 : 0,
            ];
        })->values();
    }

    public static function salespersonSales(
        int $companyId,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $branchIds
    ): Collection {
        if (empty($branchIds)) {
            return collect();
        }

        $invoice = DB::table('sales_invoices as si')
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->groupBy('si.created_by')
            ->selectRaw('
                si.created_by as salesperson_id,
                COALESCE(SUM(si.total_amount), 0) as total_sales,
                COALESCE(SUM(si.paid_amount), 0) as amount_collected,
                COALESCE(SUM(si.balance_due), 0) as outstanding_amount,
                COUNT(*) as invoice_count,
                COUNT(DISTINCT si.customer_id) as customers_served
            ');

        $pos = DB::table('pos_sales as ps')
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->groupBy(DB::raw('COALESCE(ps.operator_id, ps.created_by)'))
            ->selectRaw('
                COALESCE(ps.operator_id, ps.created_by) as salesperson_id,
                COALESCE(SUM(ps.total_amount), 0) as total_sales,
                COALESCE(SUM(ps.total_amount), 0) as amount_collected,
                0 as outstanding_amount,
                COUNT(*) as invoice_count,
                COUNT(DISTINCT ps.customer_id) as customers_served
            ');

        $cash = DB::table('cash_sales as cs')
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->groupBy('cs.created_by')
            ->selectRaw('
                cs.created_by as salesperson_id,
                COALESCE(SUM(cs.total_amount), 0) as total_sales,
                COALESCE(SUM(cs.total_amount), 0) as amount_collected,
                0 as outstanding_amount,
                COUNT(*) as invoice_count,
                COUNT(DISTINCT cs.customer_id) as customers_served
            ');

        $rows = DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'sp_sales')
            ->selectRaw('
                salesperson_id,
                SUM(total_sales) as total_sales,
                SUM(amount_collected) as amount_collected,
                SUM(outstanding_amount) as outstanding_amount,
                SUM(invoice_count) as invoice_count,
                SUM(customers_served) as customers_served
            ')
            ->groupBy('salesperson_id')
            ->orderByDesc('total_sales')
            ->get();

        $users = User::whereIn('id', $rows->pluck('salesperson_id')->filter()->all())
            ->get(['id', 'name', 'email'])
            ->keyBy('id');
        $totalSalesAll = (float) $rows->sum('total_sales');

        return $rows->map(function ($row) use ($users, $totalSalesAll) {
            $totalSales = (float) $row->total_sales;
            $collected = (float) $row->amount_collected;

            return (object) [
                'created_by' => $row->salesperson_id,
                'createdBy' => $users->get($row->salesperson_id),
                'total_sales' => $totalSales,
                'amount_collected' => $collected,
                'outstanding_amount' => (float) $row->outstanding_amount,
                'invoice_count' => (int) $row->invoice_count,
                'customers_served' => (int) $row->customers_served,
                'contribution_percentage' => $totalSalesAll > 0 ? ($totalSales / $totalSalesAll) * 100 : 0,
                'collection_percentage' => $totalSales > 0 ? ($collected / $totalSales) * 100 : 0,
            ];
        })->values();
    }

    public static function headerRevenueByBranch(
        int $companyId,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $branchIds
    ): Collection {
        if (empty($branchIds)) {
            return collect();
        }

        $invoice = DB::table('sales_invoices')
            ->where('company_id', $companyId)
            ->whereBetween('invoice_date', [$dateFrom, $dateTo])
            ->where('status', '!=', 'cancelled')
            ->whereIn('branch_id', $branchIds)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, COALESCE(SUM(total_amount), 0) as total_sales');

        $pos = DB::table('pos_sales')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereBetween('sale_date', [$dateFrom, $dateTo])
            ->whereIn('branch_id', $branchIds)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, COALESCE(SUM(total_amount), 0) as total_sales');

        $cash = DB::table('cash_sales')
            ->where('company_id', $companyId)
            ->whereBetween('sale_date', [$dateFrom, $dateTo])
            ->whereIn('branch_id', $branchIds)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, COALESCE(SUM(total_amount), 0) as total_sales');

        return DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'rev')
            ->selectRaw('branch_id, SUM(total_sales) as total_sales')
            ->groupBy('branch_id')
            ->pluck('total_sales', 'branch_id');
    }

    private static function costPriceSql(string $itemAlias, string $branchPriceAlias, ?int $costBranchId): string
    {
        if ($costBranchId) {
            return "COALESCE(NULLIF({$branchPriceAlias}.cost_price, 0), NULLIF({$itemAlias}.unit_cost, 0), COALESCE({$itemAlias}.cost_price, 0))";
        }

        return "COALESCE(NULLIF({$itemAlias}.unit_cost, 0), COALESCE({$itemAlias}.cost_price, 0))";
    }

    private static function customerCosts(int $companyId, Carbon $dateFrom, Carbon $dateTo, array $branchIds): Collection
    {
        $invoice = DB::table('sales_invoice_items as sii')
            ->join('sales_invoices as si', 'si.id', '=', 'sii.sales_invoice_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'sii.inventory_item_id')
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->whereNull('sii.deleted_at')
            ->groupBy('si.customer_id')
            ->selectRaw('si.customer_id, COALESCE(SUM(sii.quantity * COALESCE(NULLIF(ii.unit_cost, 0), ii.cost_price, 0)), 0) as total_cost');

        $pos = DB::table('pos_sale_items as psi')
            ->join('pos_sales as ps', 'ps.id', '=', 'psi.pos_sale_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'psi.inventory_item_id')
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->groupBy('ps.customer_id')
            ->selectRaw('ps.customer_id, COALESCE(SUM(psi.quantity * COALESCE(NULLIF(ii.unit_cost, 0), ii.cost_price, 0)), 0) as total_cost');

        $cash = DB::table('cash_sale_items as csi')
            ->join('cash_sales as cs', 'cs.id', '=', 'csi.cash_sale_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'csi.inventory_item_id')
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->whereNull('csi.deleted_at')
            ->groupBy('cs.customer_id')
            ->selectRaw('cs.customer_id, COALESCE(SUM(csi.quantity * COALESCE(NULLIF(ii.unit_cost, 0), ii.cost_price, 0)), 0) as total_cost');

        return DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'costs')
            ->selectRaw('customer_id, SUM(total_cost) as total_cost')
            ->groupBy('customer_id')
            ->pluck('total_cost', 'customer_id');
    }

    private static function branchCosts(int $companyId, Carbon $dateFrom, Carbon $dateTo, array $branchIds): Collection
    {
        $invoice = DB::table('sales_invoice_items as sii')
            ->join('sales_invoices as si', 'si.id', '=', 'sii.sales_invoice_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'sii.inventory_item_id')
            ->where('si.company_id', $companyId)
            ->whereBetween('si.invoice_date', [$dateFrom, $dateTo])
            ->where('si.status', '!=', 'cancelled')
            ->whereIn('si.branch_id', $branchIds)
            ->whereNull('sii.deleted_at')
            ->groupBy('si.branch_id')
            ->selectRaw('si.branch_id, COALESCE(SUM(sii.quantity * COALESCE(NULLIF(ii.unit_cost, 0), ii.cost_price, 0)), 0) as total_cost');

        $pos = DB::table('pos_sale_items as psi')
            ->join('pos_sales as ps', 'ps.id', '=', 'psi.pos_sale_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'psi.inventory_item_id')
            ->where('ps.company_id', $companyId)
            ->whereNull('ps.deleted_at')
            ->whereBetween('ps.sale_date', [$dateFrom, $dateTo])
            ->whereIn('ps.branch_id', $branchIds)
            ->groupBy('ps.branch_id')
            ->selectRaw('ps.branch_id, COALESCE(SUM(psi.quantity * COALESCE(NULLIF(ii.unit_cost, 0), ii.cost_price, 0)), 0) as total_cost');

        $cash = DB::table('cash_sale_items as csi')
            ->join('cash_sales as cs', 'cs.id', '=', 'csi.cash_sale_id')
            ->leftJoin('inventory_items as ii', 'ii.id', '=', 'csi.inventory_item_id')
            ->where('cs.company_id', $companyId)
            ->whereBetween('cs.sale_date', [$dateFrom, $dateTo])
            ->whereIn('cs.branch_id', $branchIds)
            ->whereNull('csi.deleted_at')
            ->groupBy('cs.branch_id')
            ->selectRaw('cs.branch_id, COALESCE(SUM(csi.quantity * COALESCE(NULLIF(ii.unit_cost, 0), ii.cost_price, 0)), 0) as total_cost');

        return DB::query()
            ->fromSub($invoice->unionAll($pos)->unionAll($cash), 'costs')
            ->selectRaw('branch_id, SUM(total_cost) as total_cost')
            ->groupBy('branch_id')
            ->pluck('total_cost', 'branch_id');
    }
}
