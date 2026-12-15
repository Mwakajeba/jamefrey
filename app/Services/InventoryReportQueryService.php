<?php

namespace App\Services;

use App\Models\Inventory\Category as InventoryCategory;
use App\Models\Inventory\Item as InventoryItem;
use App\Models\InventoryLocation;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Fast SQL aggregations for inventory reports (avoids N×locations queries).
 */
class InventoryReportQueryService
{
    public const STOCK_IN_TYPES = ['opening_balance', 'transfer_in', 'purchased', 'adjustment_in'];

    public const STOCK_OUT_TYPES = ['transfer_out', 'sold', 'adjustment_out', 'write_off'];

    public function systemCostMethod(): string
    {
        return SystemSetting::where('key', 'inventory_cost_method')->value('value') ?? 'fifo';
    }

    /**
     * Bust dashboard inventory value cache for a company (all branch variants).
     */
    public function forgetDashboardInventoryCache(int $companyId): void
    {
        try {
            Cache::forever('dashboard:inventorySummary:ver:'.$companyId, (string) microtime(true));
        } catch (\Throwable $e) {
            // ignore
        }
    }

    public function dashboardInventoryCacheVersion(int $companyId): string
    {
        return (string) Cache::get('dashboard:inventorySummary:ver:'.$companyId, '0');
    }

    /**
     * Stock qty CASE expression (same source of truth as dashboard).
     */
    public function stockQtySql(string $alias = 'im'): string
    {
        $ins = implode('","', self::STOCK_IN_TYPES);
        $outs = implode('","', self::STOCK_OUT_TYPES);

        return "SUM(CASE
            WHEN {$alias}.movement_type IN (\"{$ins}\") THEN {$alias}.quantity
            WHEN {$alias}.movement_type IN (\"{$outs}\") THEN -{$alias}.quantity
            ELSE 0
        END)";
    }

    /**
     * Exact dashboard inventory valuation (item-level qty × FIFO/fallback cost).
     *
     * @param  list<int>  $permittedBranchIds
     * @return array{totalInventoryValue: float, totalInventoryItemsCount: int, rows: Collection}
     */
    public function computeDashboardInventorySummary(
        int $companyId,
        array $permittedBranchIds = [],
        ?int $branchId = null,
        ?int $categoryId = null,
        ?int $locationId = null
    ): array {
        $systemCostMethod = $this->systemCostMethod();
        $stockExpr = $this->stockQtySql('im');

        $movementRows = DB::table('inventory_movements as im')
            ->join('inventory_locations as il', 'im.location_id', '=', 'il.id')
            ->join('inventory_items as ii', 'im.item_id', '=', 'ii.id')
            ->where('ii.company_id', $companyId)
            ->when($permittedBranchIds !== [], fn ($q) => $q->whereIn('il.branch_id', $permittedBranchIds))
            ->when($branchId, fn ($q) => $q->where('il.branch_id', $branchId))
            ->when($locationId, fn ($q) => $q->where('im.location_id', $locationId))
            ->when($categoryId, fn ($q) => $q->where('ii.category_id', $categoryId))
            ->selectRaw("
                im.item_id,
                {$stockExpr} as stock_qty,
                MAX(COALESCE(ii.unit_cost, ii.cost_price, 0)) as fallback_unit_cost
            ")
            ->groupBy('im.item_id')
            ->havingRaw('stock_qty > 0')
            ->get();

        $fifoAvgCosts = collect();
        if ($systemCostMethod === 'fifo' && $movementRows->isNotEmpty()) {
            $itemIds = $movementRows->pluck('item_id')->all();
            $fifoAvgCosts = DB::table('inventory_cost_layers')
                ->whereIn('item_id', $itemIds)
                ->where('remaining_quantity', '>', 0)
                ->where('is_consumed', false)
                ->selectRaw('item_id, SUM(remaining_quantity * unit_cost) / SUM(remaining_quantity) as avg_cost')
                ->groupBy('item_id')
                ->pluck('avg_cost', 'item_id');
        }

        $totalValue = (float) $movementRows->sum(function ($r) use ($systemCostMethod, $fifoAvgCosts) {
            $unitCost = (float) $r->fallback_unit_cost;
            if ($systemCostMethod === 'fifo') {
                $fifoCost = (float) ($fifoAvgCosts->get($r->item_id) ?? 0);
                if ($fifoCost > 0) {
                    $unitCost = $fifoCost;
                }
            }

            return ((float) $r->stock_qty) * $unitCost;
        });

        return [
            'totalInventoryValue' => $totalValue,
            'totalInventoryItemsCount' => $movementRows->count(),
            'rows' => $movementRows,
            'fifoAvgCosts' => $fifoAvgCosts,
            'systemCostMethod' => $systemCostMethod,
        ];
    }

    /**
     * Resolve branch IDs the user may see (same rules as dashboard).
     *
     * @return list<int>
     */
    public function permittedBranchIdsForUser($user): array
    {
        if (! $user) {
            return [];
        }
        $isSuper = (method_exists($user, 'hasRole') && (
            $user->hasRole('super-admin') || $user->hasRole('Super Admin') || $user->hasRole('admin')
        )) || (($user->is_admin ?? false) === true);

        if ($isSuper && $user->company) {
            return $user->company->branches()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $ids = collect($user->branches ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === [] && $user->branch_id) {
            $ids = [(int) $user->branch_id];
        }

        return $ids;
    }

    /**
     * Build Stock on Hand rows with location breakdown using bulk SQL.
     * Default scope + valuation match dashboard inventory card exactly.
     *
     * @param  list<int>|null  $permittedBranchIds
     * @return array{
     *     itemsWithStock: Collection,
     *     totalQuantity: float,
     *     totalValue: float,
     *     systemCostMethod: string,
     *     locations: Collection,
     *     categories: Collection,
     *     scopeLabel: string,
     *     itemCount: int
     * }
     */
    public function buildStockOnHand(
        Request $request,
        int $companyId,
        ?int $sessionBranchId = null,
        ?array $permittedBranchIds = null
    ): array {
        $systemCostMethod = $this->systemCostMethod();
        $rawLocation = $request->input('location_id');
        $companyWide = $rawLocation === '__company__' || $request->boolean('company_wide');
        $locationId = (! $companyWide && $rawLocation !== null && $rawLocation !== '')
            ? (int) $rawLocation
            : null;
        $categoryId = $request->filled('category_id') ? (int) $request->category_id : null;
        $permittedBranchIds = $permittedBranchIds ?? [];

        // Match dashboard inventory card exactly:
        // dashboard fetch uses branch_id="" → ALL permitted branches (NOT session branch alone).
        // Only narrow if user picks a location, company-wide, or explicit branch_id on the report.
        $branchFilter = null;
        if ($request->filled('branch_id') && $request->input('branch_id') !== 'all') {
            $branchFilter = (int) $request->input('branch_id');
        }
        $scopeLabel = 'Dashboard scope (all permitted branches) · costing: '.strtoupper($systemCostMethod);
        if ($locationId) {
            $scopeLabel = 'Selected location · costing: '.strtoupper($systemCostMethod);
        } elseif ($companyWide) {
            $permittedBranchIds = [];
            $branchFilter = null;
            $scopeLabel = 'All company locations · costing: '.strtoupper($systemCostMethod);
        } elseif ($branchFilter) {
            $scopeLabel = 'Branch filter · costing: '.strtoupper($systemCostMethod);
        }

        $locationsQuery = InventoryLocation::with('branch:id,name')
            ->where('company_id', $companyId);
        if ($locationId) {
            $locationsQuery->where('id', $locationId);
        } elseif (! $companyWide) {
            if ($branchFilter) {
                $locationsQuery->where('branch_id', $branchFilter);
            } elseif ($permittedBranchIds !== []) {
                $locationsQuery->whereIn('branch_id', $permittedBranchIds);
            }
        }
        $locations = $locationsQuery->orderBy('name')->get()->keyBy('id');
        $locationIds = $locations->keys()->map(fn ($id) => (int) $id)->all();

        $categories = InventoryCategory::where('company_id', $companyId)->orderBy('name')->get();
        $allLocationsDropdown = InventoryLocation::where('company_id', $companyId)->orderBy('name')->get();

        if ($locationIds === []) {
            return [
                'itemsWithStock' => collect(),
                'totalQuantity' => 0.0,
                'totalValue' => 0.0,
                'systemCostMethod' => $systemCostMethod,
                'locations' => $allLocationsDropdown,
                'categories' => $categories,
                'scopeLabel' => $scopeLabel,
                'itemCount' => 0,
            ];
        }

        // Item-level totals — identical to dashboard card.
        $dash = $this->computeDashboardInventorySummary(
            $companyId,
            $companyWide ? [] : $permittedBranchIds,
            $companyWide ? null : $branchFilter,
            $categoryId,
            $locationId
        );

        $stockExpr = $this->stockQtySql('im');
        $rows = DB::table('inventory_movements as im')
            ->join('inventory_locations as il', 'im.location_id', '=', 'il.id')
            ->join('inventory_items as ii', 'im.item_id', '=', 'ii.id')
            ->where('ii.company_id', $companyId)
            ->whereIn('im.location_id', $locationIds)
            ->when($categoryId, fn ($q) => $q->where('ii.category_id', $categoryId))
            ->selectRaw("
                im.item_id,
                im.location_id,
                {$stockExpr} as stock_qty,
                MAX(COALESCE(ii.unit_cost, ii.cost_price, 0)) as fallback_unit_cost
            ")
            ->groupBy('im.item_id', 'im.location_id')
            ->havingRaw('stock_qty > 0')
            ->get();

        $itemIds = $dash['rows']->pluck('item_id')->map(fn ($id) => (int) $id)->values()->all();
        $items = InventoryItem::with(['category:id,name'])
            ->where('company_id', $companyId)
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $fifoAvgCosts = $dash['fifoAvgCosts'];
        $byItem = [];
        foreach ($dash['rows'] as $itemRow) {
            $itemId = (int) $itemRow->item_id;
            if (! $items->has($itemId)) {
                continue;
            }
            $unitCost = (float) $itemRow->fallback_unit_cost;
            if ($systemCostMethod === 'fifo') {
                $fifoCost = (float) ($fifoAvgCosts->get($itemId) ?? 0);
                if ($fifoCost > 0) {
                    $unitCost = $fifoCost;
                }
            }
            $qty = (float) $itemRow->stock_qty;
            $byItem[$itemId] = [
                'item' => $items->get($itemId),
                'total_stock' => $qty,
                'total_value' => $qty * $unitCost,
                'locations' => [],
                'unit_cost' => $unitCost,
            ];
        }

        foreach ($rows as $row) {
            $itemId = (int) $row->item_id;
            if (! isset($byItem[$itemId])) {
                continue;
            }
            $locId = (int) $row->location_id;
            $location = $locations->get($locId);
            if (! $location) {
                continue;
            }
            $stock = (float) $row->stock_qty;
            $unitCost = $byItem[$itemId]['unit_cost'];
            $byItem[$itemId]['locations'][] = [
                'location' => $location,
                'stock' => $stock,
                'value' => $stock * $unitCost,
            ];
        }

        $itemsWithStock = collect($byItem)
            ->filter(fn ($d) => $d['total_stock'] > 0)
            ->sortBy(fn ($d) => strtolower((string) ($d['item']->name ?? '')))
            ->values();

        return [
            'itemsWithStock' => $itemsWithStock,
            // Force dashboard card totals so report header always matches.
            'totalQuantity' => (float) $itemsWithStock->sum('total_stock'),
            'totalValue' => (float) $dash['totalInventoryValue'],
            'systemCostMethod' => $systemCostMethod,
            'locations' => $allLocationsDropdown,
            'categories' => $categories,
            'scopeLabel' => $scopeLabel,
            'itemCount' => (int) $dash['totalInventoryItemsCount'],
        ];
    }

    /**
     * Period value/qty summary per item (opening / purchases / production / sold / adjustments / closing).
     * Replaces N×6 movement queries with 2 aggregate queries.
     *
     * @param  list<int>  $userBranches
     * @param  'total_cost'|'quantity'  $metric
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function buildPeriodMovementSummary(
        int $companyId,
        \Carbon\Carbon $dateFrom,
        \Carbon\Carbon $dateTo,
        ?int $categoryId,
        ?int $locationId,
        $branchId,
        array $userBranches,
        string $metric = 'total_cost'
    ): Collection {
        $col = $metric === 'quantity' ? 'im.quantity' : 'im.total_cost';
        $inTypes = '"'.implode('","', self::STOCK_IN_TYPES).'"';
        $outTypes = '"'.implode('","', self::STOCK_OUT_TYPES).'"';

        $applyScope = function ($q) use ($companyId, $categoryId, $locationId, $branchId, $userBranches) {
            $q->join('inventory_items as ii', 'im.item_id', '=', 'ii.id')
                ->join('inventory_locations as il', 'im.location_id', '=', 'il.id')
                ->where('ii.company_id', $companyId)
                ->when($categoryId, fn ($qq) => $qq->where('ii.category_id', $categoryId))
                ->when($locationId, fn ($qq) => $qq->where('im.location_id', $locationId));

            // Match dashboard: scope by location branch, not movement.branch_id
            if ($branchId && $branchId !== 'all_my_branches') {
                $q->where('il.branch_id', $branchId);
            } elseif ($branchId === 'all_my_branches' && $userBranches !== []) {
                $q->whereIn('il.branch_id', $userBranches);
            } elseif ($userBranches !== []) {
                $q->whereIn('il.branch_id', $userBranches);
            }
        };

        $signedExpr = "SUM(CASE
            WHEN im.movement_type IN ({$inTypes}) THEN {$col}
            WHEN im.movement_type IN ({$outTypes}) THEN -{$col}
            ELSE 0
        END)";

        $openingQ = DB::table('inventory_movements as im');
        $applyScope($openingQ);
        $opening = $openingQ
            ->where('im.movement_date', '<', $dateFrom->toDateTimeString())
            ->selectRaw("im.item_id, {$signedExpr} as opening_balance")
            ->groupBy('im.item_id')
            ->pluck('opening_balance', 'item_id');

        $periodQ = DB::table('inventory_movements as im');
        $applyScope($periodQ);
        $period = $periodQ
            ->whereBetween('im.movement_date', [$dateFrom->toDateTimeString(), $dateTo->toDateTimeString()])
            ->selectRaw("
                im.item_id,
                SUM(CASE WHEN im.movement_type = 'purchased' THEN {$col} ELSE 0 END) as purchases,
                SUM(CASE WHEN im.movement_type = 'production' THEN {$col} ELSE 0 END) as production_orders,
                SUM(CASE WHEN im.movement_type = 'sold' THEN {$col} ELSE 0 END) as cost_of_sales,
                SUM(CASE
                    WHEN im.movement_type = 'adjustment_in' THEN {$col}
                    WHEN im.movement_type = 'adjustment_out' THEN -{$col}
                    ELSE 0
                END) as adjustments
            ")
            ->groupBy('im.item_id')
            ->get()
            ->keyBy('item_id');

        $closingQ = DB::table('inventory_movements as im');
        $applyScope($closingQ);
        $closing = $closingQ
            ->where('im.movement_date', '<=', $dateTo->toDateTimeString())
            ->selectRaw("im.item_id, {$signedExpr} as closing_balance")
            ->groupBy('im.item_id')
            ->pluck('closing_balance', 'item_id');

        $itemIds = collect($opening->keys())
            ->merge($period->keys())
            ->merge($closing->keys())
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($itemIds === []) {
            return collect();
        }

        $items = InventoryItem::with(['category:id,name'])
            ->where('company_id', $companyId)
            ->whereIn('id', $itemIds)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->orderBy('name')
            ->get()
            ->keyBy('id');

        return collect($itemIds)->map(function (int $itemId) use ($items, $opening, $period, $closing) {
            if (! $items->has($itemId)) {
                return null;
            }
            $p = $period->get($itemId);

            return [
                'item' => $items->get($itemId),
                'opening_balance' => (float) ($opening[$itemId] ?? 0),
                'purchases' => (float) ($p->purchases ?? 0),
                'production_orders' => (float) ($p->production_orders ?? 0),
                'cost_of_sales' => (float) ($p->cost_of_sales ?? 0),
                'adjustments' => (float) ($p->adjustments ?? 0),
                'closing_balance' => (float) ($closing[$itemId] ?? 0),
            ];
        })->filter(function ($data) {
            if ($data === null) {
                return false;
            }

            return $data['opening_balance'] != 0
                || $data['purchases'] != 0
                || $data['production_orders'] != 0
                || $data['cost_of_sales'] != 0
                || $data['adjustments'] != 0
                || $data['closing_balance'] != 0;
        })->values();
    }

    /**
     * Company (or location) stock totals keyed by item_id — one SQL query.
     *
     * @param  list<int>|null  $permittedBranchIds
     * @return array<int, float>
     */
    public function bulkItemStockTotals(int $companyId, ?int $locationId = null, ?int $branchId = null, ?array $permittedBranchIds = null): array
    {
        $stockExpr = $this->stockQtySql('im');

        $rows = DB::table('inventory_movements as im')
            ->join('inventory_items as ii', 'im.item_id', '=', 'ii.id')
            ->join('inventory_locations as il', 'im.location_id', '=', 'il.id')
            ->where('ii.company_id', $companyId)
            ->when($locationId, fn ($q) => $q->where('im.location_id', $locationId))
            ->when(! $locationId && $branchId, fn ($q) => $q->where('il.branch_id', $branchId))
            ->when(! $locationId && ! $branchId && $permittedBranchIds, fn ($q) => $q->whereIn('il.branch_id', $permittedBranchIds))
            ->selectRaw("im.item_id, {$stockExpr} as stock_qty")
            ->groupBy('im.item_id')
            ->havingRaw('stock_qty != 0')
            ->pluck('stock_qty', 'item_id');

        $out = [];
        foreach ($rows as $itemId => $qty) {
            $out[(int) $itemId] = (float) $qty;
        }

        return $out;
    }

    /**
     * @param  list<int>  $itemIds
     * @param  \Illuminate\Support\Collection<int, InventoryItem>  $items
     * @return array<int, float>
     */
    public function bulkUnitCosts(array $itemIds, string $systemCostMethod, Collection $items): array
    {
        $costs = [];
        foreach ($itemIds as $id) {
            $item = $items->get($id);
            $costs[$id] = $item
                ? (float) ($item->unit_cost ?? $item->cost_price ?? 0)
                : 0.0;
        }

        if ($systemCostMethod !== 'fifo' || $itemIds === []) {
            return $costs;
        }

        $fifoAvgs = DB::table('inventory_cost_layers')
            ->whereIn('item_id', $itemIds)
            ->where('remaining_quantity', '>', 0)
            ->where('is_consumed', false)
            ->selectRaw('item_id, SUM(remaining_quantity * unit_cost) / SUM(remaining_quantity) as avg_cost')
            ->groupBy('item_id')
            ->pluck('avg_cost', 'item_id');

        foreach ($fifoAvgs as $itemId => $avg) {
            $avg = (float) $avg;
            if ($avg > 0) {
                $costs[(int) $itemId] = $avg;
            }
        }

        return $costs;
    }
}
