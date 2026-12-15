<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use Vinkla\Hashids\Facades\Hashids;
use App\Jobs\ImportInventoryItems;

use App\Models\Inventory\Item;
use App\Models\Inventory\Category;
use App\Models\Inventory\Movement;
use App\Models\Inventory\ImportBatch;
use App\Services\InventoryStockService;
use App\Services\InventoryItemPricingService;
use App\Models\Sales\SalesInvoiceItem;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\DeliveryItem;
use App\Models\Sales\PosSaleItem;
use App\Models\Sales\CashSaleItem;
use App\Models\Sales\CreditNoteItem;
use App\Models\Purchase\PurchaseInvoiceItem;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseQuotationItem;
use App\Models\Purchase\GoodsReceiptItem;
use App\Models\Purchase\DebitNoteItem;
use App\Models\Production\ItemBatch;
use App\Models\InventoryLocation;
use App\Models\Branch;
use App\Models\Inventory\ItemBranchPrice;
use App\Models\Inventory\ItemLocationPrice;
use Illuminate\Validation\Rule;
use App\Models\ChartAccount;
use App\Models\GlTransaction;
use App\Models\AccountClass;
use App\Models\AccountClassGroup;
use App\Services\InventoryCostService;
use App\Services\InventoryOpeningBalanceService;
use App\Http\Requests\Inventory\StoreItemRequest;
use App\Http\Requests\Inventory\UpdateItemRequest;
use App\Models\InventoryCostLayer;
use App\Models\Inventory\OpeningBalance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Yajra\DataTables\Facades\DataTables;

class ItemController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Item::class);
        
        // Auto-set session location if not set
        if (!session('location_id')) {
            $user = Auth::user();
            $defaultLocation = $user->defaultLocation()->first();
            
            if ($defaultLocation) {
                session(['location_id' => $defaultLocation->id, 'branch_id' => $defaultLocation->branch_id]);
            } else {
                $firstLocation = $user->locations()->first();
                if ($firstLocation) {
                    session(['location_id' => $firstLocation->id, 'branch_id' => $firstLocation->branch_id]);
                }
            }
        }
        
        if ($request->ajax()) {
            $sessionBranchId = session('branch_id');
            $sessionLocationId = session('location_id');
            $companyId = Auth::user()->company_id;
            $totalCount = Item::where('company_id', $companyId)->count();

            $items = Item::query()
                ->with(['category:id,name', 'branchPrices', 'locationPrices'])
                ->where('inventory_items.company_id', $companyId)
                ->select('inventory_items.*');

            if ($sessionLocationId) {
                $stockSubquery = Movement::query()
                    ->select('item_id')
                    ->selectRaw('
                        SUM(CASE
                            WHEN movement_type IN ("opening_balance", "transfer_in", "purchased", "adjustment_in")
                            THEN quantity
                            WHEN movement_type IN ("transfer_out", "sold", "adjustment_out", "write_off")
                            THEN -quantity
                            ELSE 0
                        END) as current_stock
                    ')
                    ->where('location_id', $sessionLocationId)
                    ->groupBy('item_id');

                $items->leftJoinSub($stockSubquery, 'stock', function ($join) {
                    $join->on('inventory_items.id', '=', 'stock.item_id');
                })->addSelect(DB::raw('COALESCE(stock.current_stock, 0) as location_current_stock'));
            } else {
                $items->selectRaw('0 as location_current_stock');
            }

            return DataTables::of($items)
                ->setTotalRecords($totalCount)
                ->filterColumn('name', function ($query, $keyword) {
                    $query->where('inventory_items.name', 'like', "%{$keyword}%");
                })
                ->filterColumn('code', function ($query, $keyword) {
                    $query->where('inventory_items.code', 'like', "%{$keyword}%");
                })
                ->filterColumn('category_name', function ($query, $keyword) {
                    $query->whereHas('category', function ($q) use ($keyword) {
                        $q->where('name', 'like', "%{$keyword}%");
                    });
                })
                ->orderColumn('name', 'inventory_items.name $1')
                ->orderColumn('code', 'inventory_items.code $1')
                ->orderColumn('cost_price', 'inventory_items.cost_price $1')
                ->orderColumn('unit_price', 'inventory_items.unit_price $1')
                ->orderColumn('current_stock', 'location_current_stock $1')
                ->addColumn('category_name', function ($item) {
                    return $item->category?->name ?? 'No Category';
                })
                ->addColumn('expiry_tracking_badge', function ($item) {
                    return $item->track_expiry
                        ? '<span class="badge bg-success">Tracks Expiry</span>'
                        : '<span class="badge bg-secondary">No Expiry</span>';
                })
                ->addColumn('status_badge', function ($item) {
                    return $item->status_badge;
                })
                ->editColumn('cost_price', function ($item) use ($sessionBranchId, $sessionLocationId) {
                    return number_format(
                        $item->getCostPriceForBranchOrLocation($sessionBranchId, $sessionLocationId),
                        2
                    );
                })
                ->editColumn('unit_price', function ($item) use ($sessionBranchId, $sessionLocationId) {
                    return number_format(
                        $item->getUnitPriceForBranchOrLocation($sessionBranchId, $sessionLocationId),
                        2
                    );
                })
                ->editColumn('current_stock', function ($item) {
                    return number_format((float) ($item->location_current_stock ?? 0), 2);
                })
                ->addColumn('actions', function ($item) {
                    return $item->actions;
                })
                ->rawColumns(['expiry_tracking_badge', 'status_badge', 'actions'])
                ->make(true);
        }

        // Get categories and locations for import modal
        $categories = Category::where('company_id', Auth::user()->company_id)->get();
        $locations = InventoryLocation::where('company_id', Auth::user()->company_id)->get();

        // Summary cards for login location (fast aggregates — avoid scanning all movements thrice)
        $loginLocationId = session('location_id');
        $loginLocationName = null;
        if ($loginLocationId) {
            $loginLocationName = InventoryLocation::where('id', $loginLocationId)->value('name');
        }

        $stockService = new InventoryStockService();
        $counts = $stockService->getLocationItemStockCounts(
            $loginLocationId,
            Auth::user()->company_id
        );

        $totalItems = $counts['total_items'];
        $inStock = $counts['in_stock'];
        $lowStock = $counts['low_stock'];
        $outOfStock = $counts['out_of_stock'];

        return view('inventory.items.index', compact('categories', 'locations', 'totalItems', 'inStock', 'lowStock', 'outOfStock', 'loginLocationName'));
    }

    /**
     * Fast Select2 search for inventory forms (movements, transfers, write-offs, opening balances).
     */
    public function searchForForms(Request $request)
    {
        $user = Auth::user();
        $term = trim((string) $request->get('q', ''));
        $locationId = $request->integer('location_id') ?: (session('location_id') ? (int) session('location_id') : null);
        $inStockOnly = $request->boolean('in_stock_only');
        $excludeOpeningBalance = $request->boolean('exclude_opening_balance');
        $trackStockOnly = $request->boolean('track_stock', true);

        $query = Item::query()
            ->where('company_id', $user->company_id)
            ->where('is_active', true)
            ->when($trackStockOnly, fn ($q) => $q->where('track_stock', true))
            ->orderBy('name')
            ->select(['id', 'name', 'code', 'unit_of_measure', 'cost_price', 'unit_cost', 'track_expiry']);

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', '%'.$term.'%')
                    ->orWhere('code', 'like', '%'.$term.'%');
            });
        }

        if ($excludeOpeningBalance && $locationId) {
            $existingIds = OpeningBalance::where('company_id', $user->company_id)
                ->where('inventory_location_id', $locationId)
                ->pluck('item_id');
            if ($existingIds->isNotEmpty()) {
                $query->whereNotIn('id', $existingIds);
            }
        }

        // Pull a bit more when filtering in-stock so we can trim after stock map.
        $limit = $inStockOnly ? 80 : 30;
        $items = $query->limit($limit)->get();
        Item::withResolvedPricesForContext($items);

        $stockMap = [];
        if ($locationId && $items->isNotEmpty()) {
            $stockMap = (new InventoryStockService())->getStockMapForItemsAtLocation(
                $locationId,
                $items->pluck('id')->all()
            );
        }

        if ($inStockOnly) {
            $items = $items->filter(fn ($item) => ((float) ($stockMap[$item->id] ?? 0)) > 0)->take(30)->values();
        }

        return response()->json([
            'results' => $items->map(function (Item $item) use ($stockMap) {
                $cost = (float) ($item->resolved_cost_price ?? $item->unit_cost ?? $item->cost_price ?? 0);
                $stock = (float) ($stockMap[$item->id] ?? 0);

                return [
                    'id' => $item->id,
                    'text' => $item->name.' ('.$item->code.') - Stock: '.$stock,
                    'name' => $item->name,
                    'code' => $item->code,
                    'cost' => $cost,
                    'stock' => $stock,
                    'unit' => $item->unit_of_measure ?? 'Unit',
                    'track_expiry' => (bool) $item->track_expiry,
                ];
            })->values(),
        ]);
    }

    public function create(Request $request)
    {
        $this->authorize('create', Item::class);
        $companyId = Auth::user()->company_id;
        $categories = Category::where('company_id', $companyId)->orderBy('name')->get(['id', 'name']);
        $locations = InventoryLocation::where('company_id', $companyId)->orderBy('name')->get(['id', 'name', 'branch_id']);

        $salesAccounts = ChartAccount::query()
            ->select('chart_accounts.id', 'chart_accounts.account_code', 'chart_accounts.account_name')
            ->join('account_class_groups', 'chart_accounts.account_class_group_id', '=', 'account_class_groups.id')
            ->join('account_class', 'account_class_groups.class_id', '=', 'account_class.id')
            ->where('account_class_groups.company_id', $companyId)
            ->whereIn('account_class.name', ['Revenue', 'Income'])
            ->orderBy('chart_accounts.account_code')
            ->get();

        // Keep empty collections for older compact() keys in the shared form.
        $inventoryAccounts = collect();
        $costAccounts = collect();
        $vatAccounts = collect();
        $withholdingTaxAccounts = collect();
        $discountAccounts = collect();
        $withholdingTaxExpenseAccounts = collect();
        $purchasePayableAccounts = collect();
        $discountIncomeAccounts = collect();

        $prefillCategoryId = null;
        if ($request->filled('category_id')) {
            $decoded = Hashids::decode($request->input('category_id'));
            $prefillCategoryId = $decoded[0] ?? null;
        }

        $pricingService = app(InventoryItemPricingService::class);
        $inventoryPricingSettings = [
            'auto_generate_item_code' => $pricingService->isAutoGenerateItemCodeEnabled(),
            'item_code_prefix' => $pricingService->getItemCodePrefix(),
            'default_profit_margin' => $pricingService->getDefaultProfitMargin($companyId),
        ];

        $defaultSalesAccountId = (int) (\App\Models\SystemSetting::getValue('inventory_default_sales_account') ?? 0);
        $defaultSalesAccount = $defaultSalesAccountId > 0
            ? ChartAccount::query()->select('id', 'account_code', 'account_name')->find($defaultSalesAccountId)
            : null;

        return view('inventory.items.create', compact(
            'categories',
            'locations',
            'inventoryAccounts',
            'salesAccounts',
            'costAccounts',
            'vatAccounts',
            'withholdingTaxAccounts',
            'withholdingTaxExpenseAccounts',
            'purchasePayableAccounts',
            'discountAccounts',
            'discountIncomeAccounts',
            'prefillCategoryId',
            'inventoryPricingSettings',
            'defaultSalesAccount'
        ));
    }

    public function store(StoreItemRequest $request)
    {
        $this->authorize('create', Item::class);

        try {
            DB::beginTransaction();

            $pricingService = app(InventoryItemPricingService::class);
            $attributes = $pricingService->prepareItemAttributes(
                $request->validated(),
                null,
                Auth::user()->company_id
            );

            $hasWholesale = $request->boolean('has_wholesale');
            $wholesaleUnitPrice = $hasWholesale ? ($request->wholesale_unit_price ?? 0) : null;

            $item = Item::create([
                'company_id' => Auth::user()->company_id,
                'category_id' => $attributes['category_id'] ?? null,
                'name' => $attributes['name'],
                'code' => $attributes['code'],
                'barcode' => inventory_barcode_enabled()
                    ? $this->normalizeOptionalBarcode($request->input('barcode'))
                    : null,
                'description' => $attributes['description'] ?? null,
                'item_type' => $attributes['item_type'],
                'unit_of_measure' => $attributes['unit_of_measure'] ?? null,
                'pack_size' => $attributes['pack_size'],
                'pack_cost' => $attributes['pack_cost'],
                'unit_cost' => $attributes['unit_cost'],
                'use_profit_margin' => $attributes['use_profit_margin'],
                'profit_margin' => $attributes['profit_margin'],
                'cost_price' => $attributes['cost_price'],
                'unit_price' => $attributes['unit_price'],
                'has_wholesale' => $hasWholesale,
                'wholesale_unit_price' => $wholesaleUnitPrice,
                'minimum_stock' => $request->minimum_stock,
                'maximum_stock' => $request->maximum_stock,
                'reorder_level' => $request->reorder_level,
                'is_active' => $request->has('is_active'),
                'track_stock' => $request->has('track_stock') || ((float) ($request->opening_balance_quantity ?? 0) > 0 && $attributes['item_type'] === 'product'),
                'track_expiry' => $request->has('track_expiry'),
                'has_opening_balance' => false,
                'opening_balance_quantity' => 0,
                'opening_balance_value' => 0,
                'has_different_sales_revenue_account' => $request->has('has_different_sales_revenue_account'),
                'sales_revenue_account_id' => $request->has('has_different_sales_revenue_account') ? $request->sales_revenue_account_id : null,
            ]);

            $openingQty = (float) ($request->opening_balance_quantity ?? 0);
            if ($attributes['item_type'] !== 'product') {
                $openingQty = 0;
            }
            if ($openingQty > 0) {
                $item->update([
                    'track_stock' => true,
                ]);
                app(InventoryOpeningBalanceService::class)->record(
                    $item,
                    $openingQty,
                    (float) $attributes['unit_cost'],
                    session('location_id'),
                    session('branch_id') ?? Auth::user()->branch_id,
                    Auth::id(),
                    'Opening Balance - ' . $item->code,
                    'Opening balance posted on item create',
                    null,
                    null,
                    $request->opening_balance_expiry_date,
                    $request->opening_balance_batch_number
                );
            }

            DB::commit();

            $message = 'Inventory item created successfully.';
            if ($openingQty > 0) {
                $message .= ' Opening balance of ' . number_format($openingQty, 2) . ' posted at current location.';
            }

            return redirect()->route('inventory.items.index')
                ->with('success', $message);

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->with('error', 'Failed to create inventory item: ' . $e->getMessage())
                ->withInput();
        }
    }

    public function show($encodedId)
    {
        $decoded = Hashids::decode($encodedId);
        $itemId = !empty($decoded) ? $decoded[0] : null;
        
        if (!$itemId) {
            return redirect()->route('inventory.items.index')
                ->with('error', 'Invalid item ID');
        }

        $item = Item::findOrFail($itemId);
        $this->authorize('view', $item);

        // Movements load via AJAX (items.movements) — avoid unbounded load here.
        $item->load(['category', 'stockLevels']);

        // Get cost layer information
        $costService = new InventoryCostService();
        $inventoryValue = $costService->getInventoryValue($item->id);
        
        // Get recent cost layers for display
        $costLayers = InventoryCostLayer::where('item_id', $item->id)
            ->where('remaining_quantity', '>', 0)
            ->where('is_consumed', false)
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->limit(10)
            ->get();

        // Get current stock for QR code (needed for POS scanning)
        $stockService = new \App\Services\InventoryStockService();
        $currentStock = 0;
        if ($item->item_type !== 'service' && $item->track_stock) {
            $loginLocationId = session('location_id');
            if ($loginLocationId) {
                $currentStock = $stockService->getItemStockAtLocation($item->id, $loginLocationId);
            } else {
                $currentStock = $stockService->getItemTotalStock($item->id);
            }
        }

        // Get VAT information (from item or defaults)
        $defaultVatRate = \App\Models\SystemSetting::where('key', 'inventory_default_vat_rate')->value('value') ?? 18.00;
        $defaultVatType = \App\Models\SystemSetting::where('key', 'inventory_default_vat_type')->value('value') ?? 'no_vat';
        
        $vatRate = $item->vat_rate ?? $defaultVatRate;
        $vatType = $item->vat_type ?? $defaultVatType;

        return view('inventory.items.show', compact('item', 'inventoryValue', 'costLayers', 'currentStock', 'vatRate', 'vatType'));
    }

    public function movements($encodedId, Request $request)
    {
        $decoded = Hashids::decode($encodedId);
        $itemId = !empty($decoded) ? $decoded[0] : null;
        
        if (!$itemId) {
            return response()->json(['error' => 'Invalid item ID'], 404);
        }

        $item = Item::findOrFail($itemId);
        $this->authorize('view', $item);

        if ($request->ajax()) {
            $loginLocationId = session('location_id');
            $movements = Movement::where('item_id', $item->id)
                ->when($loginLocationId, function ($q) use ($loginLocationId) {
                    $q->where('location_id', $loginLocationId);
                })
                ->with('user')
                ->orderBy('movement_date', 'desc')
                ->orderBy('id', 'desc');

            return DataTables::of($movements)
                ->addColumn('movement_date_formatted', function ($movement) {
                    return $movement->movement_date ? $movement->movement_date->format('M d, Y') : 'N/A';
                })
                ->addColumn('movement_type_badge', function ($movement) {
                    $typeClasses = [
                        'opening_balance' => 'bg-primary',
                        'transfer_in' => 'bg-success',
                        'transfer_out' => 'bg-info',
                        'sold' => 'bg-danger',
                        'purchased' => 'bg-success',
                        'adjustment_in' => 'bg-warning',
                        'adjustment_out' => 'bg-secondary'
                    ];
                    $typeLabels = [
                        'opening_balance' => 'Opening Balance',
                        'transfer_in' => 'Transfer In',
                        'transfer_out' => 'Transfer Out',
                        'sold' => 'Sold',
                        'purchased' => 'Purchased',
                        'adjustment_in' => 'Adjustment In',
                        'adjustment_out' => 'Adjustment Out'
                    ];
                    
                    $badgeClass = $typeClasses[$movement->movement_type] ?? 'bg-secondary';
                    $badgeText = $typeLabels[$movement->movement_type] ?? ucfirst($movement->movement_type);
                    
                    return '<span class="badge ' . $badgeClass . '">' . $badgeText . '</span>';
                })
                ->addColumn('location_name', function ($movement) {
                    return $movement->location ? $movement->location->name : 'N/A';
                })
                ->addColumn('quantity_formatted', function ($movement) {
                    return number_format($movement->quantity, 2);
                })
                ->addColumn('balance_after_formatted', function ($movement) {
                    return number_format($movement->balance_after, 2);
                })
                ->addColumn('reference_display', function ($movement) {
                    return $movement->reference ?: 'N/A';
                })
                ->addColumn('notes_display', function ($movement) {
                    return $movement->notes ?: 'N/A';
                })
                ->addColumn('user_name', function ($movement) {
                    return $movement->user->name ?? 'N/A';
                })
                ->rawColumns(['movement_type_badge'])
                ->make(true);
        }

        return response()->json(['error' => 'Invalid request'], 400);
    }

    public function edit($encodedId)
    {
        $decoded = Hashids::decode($encodedId);
        $itemId = !empty($decoded) ? $decoded[0] : null;
        
        if (!$itemId) {
            return redirect()->route('inventory.items.index')
                ->with('error', 'Invalid item ID');
        }

        $item = Item::findOrFail($itemId);
        $this->authorize('update', $item);
        
        $companyId = Auth::user()->company_id;
        $categories = Category::where('company_id', $companyId)->orderBy('name')->get(['id', 'name']);
        $sessionBranchId = session('branch_id') ? (int) session('branch_id') : (Auth::user()->branch_id ? (int) Auth::user()->branch_id : null);
        // Limit location pricing matrix to current branch (or company if no branch) for fast first paint.
        $locations = InventoryLocation::where('company_id', $companyId)
            ->with('branch:id,name')
            ->when($sessionBranchId, fn ($q) => $q->where('branch_id', $sessionBranchId))
            ->orderBy('name')
            ->get(['id', 'name', 'branch_id']);

        $salesAccounts = ChartAccount::query()
            ->select('chart_accounts.id', 'chart_accounts.account_code', 'chart_accounts.account_name')
            ->join('account_class_groups', 'chart_accounts.account_class_group_id', '=', 'account_class_groups.id')
            ->join('account_class', 'account_class_groups.class_id', '=', 'account_class.id')
            ->where('account_class_groups.company_id', $companyId)
            ->whereIn('account_class.name', ['Revenue', 'Income'])
            ->orderBy('chart_accounts.account_code')
            ->get();

        $inventoryAccounts = collect();
        $costAccounts = collect();
        $vatAccounts = collect();
        $withholdingTaxAccounts = collect();
        $discountAccounts = collect();
        $withholdingTaxExpenseAccounts = collect();
        $purchasePayableAccounts = collect();
        $discountIncomeAccounts = collect();

        $branches = Branch::where('company_id', $companyId)->active()->orderBy('name')->get(['id', 'name']);
        $branchPricesByBranch = $item->branchPrices()->get()->keyBy('branch_id');
        $locationPricesByLocation = $item->locationPrices()
            ->when($locations->isNotEmpty(), fn ($q) => $q->whereIn('location_id', $locations->pluck('id')))
            ->get()
            ->keyBy('location_id');

        $pricingService = app(InventoryItemPricingService::class);
        $inventoryPricingSettings = [
            'auto_generate_item_code' => $pricingService->isAutoGenerateItemCodeEnabled(),
            'item_code_prefix' => $pricingService->getItemCodePrefix(),
            'default_profit_margin' => $pricingService->getDefaultProfitMargin($companyId),
        ];

        $defaultSalesAccountId = (int) (\App\Models\SystemSetting::getValue('inventory_default_sales_account') ?? 0);
        $defaultSalesAccount = $defaultSalesAccountId > 0
            ? ChartAccount::query()->select('id', 'account_code', 'account_name')->find($defaultSalesAccountId)
            : null;

        return view('inventory.items.edit', compact(
            'item',
            'categories',
            'locations',
            'inventoryAccounts',
            'salesAccounts',
            'costAccounts',
            'vatAccounts',
            'withholdingTaxAccounts',
            'withholdingTaxExpenseAccounts',
            'purchasePayableAccounts',
            'discountAccounts',
            'discountIncomeAccounts',
            'branches',
            'branchPricesByBranch',
            'locationPricesByLocation',
            'inventoryPricingSettings',
            'defaultSalesAccount'
        ));
    }

    public function update(UpdateItemRequest $request, $encodedId)
    {
        $itemId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$itemId) {
            return redirect()->route('inventory.items.index')
                ->with('error', 'Invalid item ID');
        }

        $item = Item::findOrFail($itemId);
        $this->authorize('update', $item);

        // Detect if item already has an opening balance set or movement created
        $itemHasOpening = (bool) (
            ($item->has_opening_balance ?? false) ||
            ($item->opening_balance_quantity ?? 0) > 0 ||
            ($item->opening_balance_value ?? 0) > 0 ||
            OpeningBalance::where('item_id', $item->id)->exists() ||
            Movement::where('item_id', $item->id)
                ->where('movement_type', 'opening_balance')
                ->exists()
        );

        $openingQty = (float) ($request->opening_balance_quantity ?? 0);
        $isAddingOpeningBalance = !$itemHasOpening
            && $request->item_type === 'product'
            && $openingQty > 0;

        try {
            DB::beginTransaction();

            $pricingService = app(InventoryItemPricingService::class);
            $attributes = $pricingService->prepareItemAttributes(
                $request->validated(),
                $item,
                Auth::user()->company_id
            );

            if ($attributes['item_type'] === 'service') {
                $isAddingOpeningBalance = false;
            }

            $hasWholesale = $request->boolean('has_wholesale');
            $wholesaleUnitPrice = $hasWholesale ? ($request->wholesale_unit_price ?? 0) : null;

            $item->update([
                'name' => $attributes['name'],
                'code' => $attributes['code'],
                'barcode' => inventory_barcode_enabled()
                    ? $this->normalizeOptionalBarcode($request->input('barcode'))
                    : $item->barcode,
                'description' => $attributes['description'] ?? null,
                'category_id' => $attributes['category_id'] ?? null,
                'location_id' => $request->location_id,
                'item_type' => $attributes['item_type'],
                'unit_of_measure' => $attributes['unit_of_measure'] ?? null,
                'pack_size' => $attributes['pack_size'],
                'pack_cost' => $attributes['pack_cost'],
                'unit_cost' => $attributes['unit_cost'],
                'use_profit_margin' => $attributes['use_profit_margin'],
                'profit_margin' => $attributes['profit_margin'],
                'cost_price' => $attributes['cost_price'],
                'unit_price' => $attributes['unit_price'],
                'has_wholesale' => $hasWholesale,
                'wholesale_unit_price' => $wholesaleUnitPrice,
                'minimum_stock' => $request->minimum_stock,
                'maximum_stock' => $request->maximum_stock,
                'reorder_level' => $request->reorder_level,
                'is_active' => $request->has('is_active'),
                'track_stock' => $request->has('track_stock') || $isAddingOpeningBalance,
                'track_expiry' => $request->has('track_expiry'),
                'has_opening_balance' => $itemHasOpening,
                'has_different_sales_revenue_account' => $request->has('has_different_sales_revenue_account'),
                'sales_revenue_account_id' => $request->has('has_different_sales_revenue_account') ? $request->sales_revenue_account_id : null,
            ]);

            // Sync branch-specific prices (override per branch; empty = use item default)
            if (Schema::hasTable('inventory_item_prices')) {
                $branchPricesInput = $request->input('branch_prices', []);
                $branchIdsWithInput = array_keys($branchPricesInput);
                foreach ($branchIdsWithInput as $branchId) {
                    $branchId = (int) $branchId;
                    if ($branchId <= 0) continue;
                    $prices = $branchPricesInput[$branchId] ?? [];
                    $cost = isset($prices['cost_price']) && $prices['cost_price'] !== '' && $prices['cost_price'] !== null
                        ? (float) $prices['cost_price'] : null;
                    $unit = isset($prices['unit_price']) && $prices['unit_price'] !== '' && $prices['unit_price'] !== null
                        ? (float) $prices['unit_price'] : null;
                    $wholesale = isset($prices['wholesale_unit_price']) && $prices['wholesale_unit_price'] !== '' && $prices['wholesale_unit_price'] !== null
                        ? (float) $prices['wholesale_unit_price'] : null;
                    if ($cost === null && $unit === null && $wholesale === null) {
                        ItemBranchPrice::where('item_id', $item->id)->where('branch_id', $branchId)->delete();
                        continue;
                    }
                    ItemBranchPrice::updateOrCreate(
                        ['item_id' => $item->id, 'branch_id' => $branchId],
                        [
                            'cost_price' => $cost ?? $item->cost_price,
                            'unit_price' => $unit ?? $item->unit_price,
                            'wholesale_unit_price' => $wholesale,
                        ]
                    );
                }
            }

            // Sync location-specific prices
            if (Schema::hasTable('inventory_item_location_prices')) {
                $locationPricesInput = $request->input('location_prices', []);
                foreach ($locationPricesInput as $locationId => $prices) {
                    $locationId = (int) $locationId;
                    if ($locationId <= 0) continue;
                    $cost = isset($prices['cost_price']) && $prices['cost_price'] !== '' && $prices['cost_price'] !== null
                        ? (float) $prices['cost_price'] : null;
                    $unit = isset($prices['unit_price']) && $prices['unit_price'] !== '' && $prices['unit_price'] !== null
                        ? (float) $prices['unit_price'] : null;
                    $wholesale = isset($prices['wholesale_unit_price']) && $prices['wholesale_unit_price'] !== '' && $prices['wholesale_unit_price'] !== null
                        ? (float) $prices['wholesale_unit_price'] : null;
                    if ($cost === null && $unit === null && $wholesale === null) {
                        ItemLocationPrice::where('item_id', $item->id)->where('location_id', $locationId)->delete();
                        continue;
                    }
                    ItemLocationPrice::updateOrCreate(
                        ['item_id' => $item->id, 'location_id' => $locationId],
                        [
                            'cost_price' => $cost ?? $item->cost_price,
                            'unit_price' => $unit ?? $item->unit_price,
                            'wholesale_unit_price' => $wholesale,
                        ]
                    );
                }
            }

            if ($isAddingOpeningBalance) {
                app(InventoryOpeningBalanceService::class)->record(
                    $item->fresh(),
                    $openingQty,
                    (float) $attributes['unit_cost'],
                    session('location_id'),
                    session('branch_id') ?? Auth::user()->branch_id,
                    Auth::id(),
                    'Opening Balance - ' . $item->code,
                    'Opening balance posted on item update',
                    null,
                    null,
                    $request->opening_balance_expiry_date,
                    $request->opening_balance_batch_number
                );
            } elseif (
                $itemHasOpening
                && $request->has('track_expiry')
                && $request->filled('opening_balance_expiry_date')
                && !\App\Models\Inventory\ExpiryTracking::where('item_id', $item->id)->exists()
            ) {
                $movement = Movement::where('item_id', $item->id)
                    ->where('movement_type', 'opening_balance')
                    ->latest('id')
                    ->first();

                if ($movement) {
                    (new \App\Services\ExpiryStockService())->addStock(
                        $item->id,
                        $movement->location_id,
                        (float) $movement->quantity,
                        (float) $movement->unit_cost,
                        $request->opening_balance_expiry_date,
                        'opening_balance',
                        $movement->id,
                        $request->opening_balance_batch_number,
                        $movement->reference ?: ('Opening Balance - ' . $item->code)
                    );
                }
            }

            DB::commit();

            $message = 'Inventory item updated successfully.';
            if ($isAddingOpeningBalance) {
                $message .= ' Opening balance of ' . number_format($openingQty, 2) . ' posted at current location.';
            } elseif (
                $itemHasOpening
                && $request->has('track_expiry')
                && $request->filled('opening_balance_expiry_date')
            ) {
                $message .= ' Opening balance expiry date saved.';
            }

            return redirect()->route('inventory.items.index')
                ->with('success', $message);

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->with('error', 'Failed to update inventory item: ' . $e->getMessage())
                ->withInput();
        }
    }

    public function destroy($encodedId)
    {
        $itemId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$itemId) {
            if (request()->ajax()) {
                return response()->json(['success' => false, 'message' => 'Invalid item ID'], 422);
            }
            return redirect()->route('inventory.items.index')
                ->with('error', 'Invalid item ID');
        }

        $item = Item::findOrFail($itemId);
        $this->authorize('delete', $item);
        
        // Block deletion if item is referenced anywhere
        $hasReferences = false;
        $blockingReasons = [];

        if ($item->movements()->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'inventory movements';
        }
        if (SalesInvoiceItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'sales invoices';
        }
        if (SalesOrderItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'sales orders';
        }
        if (DeliveryItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'deliveries';
        }
        if (PosSaleItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'POS sales';
        }
        if (class_exists(CashSaleItem::class) && CashSaleItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'cash sales';
        }
        if (CreditNoteItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'credit notes';
        }
        if (PurchaseInvoiceItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'purchase invoices';
        }
        if (PurchaseOrderItem::where('item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'purchase orders';
        }
        if (PurchaseQuotationItem::where('item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'purchase quotations';
        }
        if (GoodsReceiptItem::where('inventory_item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'goods receipts';
        }
        if (class_exists(ItemBatch::class) && ItemBatch::where('item_id', $item->id)->exists()) {
            $hasReferences = true;
            $blockingReasons[] = 'production batches';
        }

        if ($hasReferences) {
            $message = 'Cannot delete item because it is referenced in: ' . implode(', ', $blockingReasons) . '.';
            if (request()->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }
            return back()->with('error', $message);
        }

        $item->delete();

        if (request()->ajax()) {
            return response()->json(['success' => true, 'message' => 'Inventory item deleted successfully.']);
        }

        return redirect()->route('inventory.items.index')
            ->with('success', 'Inventory item deleted successfully.');
    }

    public function import(Request $request)
    {
        $this->authorize('create', Item::class);
        
        $request->validate([
            'category_id' => 'required|exists:inventory_categories,id',
            'item_type' => 'required|in:product,service',
            'csv_file' => 'required|file|mimes:csv,txt|max:10240'
        ]);

        try {
            $file = $request->file('csv_file');
            
            // Store the file temporarily
            $filePath = $file->store('imports/inventory-items', 'local');
            $fullPath = storage_path('app/' . $filePath);
            
            \Log::info('Starting inventory import', [
                'file' => $fullPath,
                'company_id' => Auth::user()->company_id,
                'user_id' => Auth::id()
            ]);
            
            // Validate CSV header before queuing
            $csvData = array_map('str_getcsv', file($fullPath));
            $header = array_shift($csvData);

            // Validate CSV header
            $pricingService = app(InventoryItemPricingService::class);
            $requiredColumns = ['name', 'unit_price'];
            if (!$pricingService->isAutoGenerateItemCodeEnabled()) {
                $requiredColumns[] = 'code';
            }
            $missingColumns = array_diff($requiredColumns, $header);
            
            if (!empty($missingColumns)) {
                unlink($fullPath);
                return response()->json([
                    'success' => false,
                    'message' => 'Missing required columns: ' . implode(', ', $missingColumns)
                ], 422);
            }

            // Count rows for feedback
            $rowCount = count($csvData);

            // Create import batch record
            $batch = ImportBatch::create([
                'company_id' => Auth::user()->company_id,
                'user_id' => Auth::id(),
                'file_name' => $file->getClientOriginalName(),
                'total_rows' => $rowCount,
                'status' => 'pending'
            ]);

            \Log::info('Import batch created', [
                'batch_id' => $batch->id,
                'total_rows' => $rowCount
            ]);

            // Execute the import job directly (synchronously) instead of queuing
            $job = new ImportInventoryItems(
                $fullPath,
                $request->category_id,
                $request->item_type,
                Auth::user()->company_id,
                Auth::id(),
                $batch->id,
                session('location_id'),
                session('branch_id') ?? Auth::user()->branch_id
            );
            
            try {
                $job->handle();
            } catch (\Exception $jobException) {
                \Log::error('Job execution error: ' . $jobException->getMessage(), [
                    'trace' => $jobException->getTraceAsString()
                ]);
                throw $jobException;
            }
            
            // Refresh batch to get updated stats
            $batch->refresh();

            return response()->json([
                'success' => true,
                'message' => "Successfully imported {$batch->imported_rows} items.",
                'batchId' => $batch->id,
                'rowCount' => $rowCount,
                'imported' => $batch->imported_rows,
                'errors' => $batch->error_rows
            ]);

        } catch (\Exception $e) {
            \Log::error('Import failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Import failed: ' . $e->getMessage()
            ], 500);
        }
    }

    public function downloadTemplate(Request $request)
    {
        $variant = $request->query('variant', 'basic');
        if (! in_array($variant, ['basic', 'wholesale'], true)) {
            $variant = 'basic';
        }

        $pricingService = app(InventoryItemPricingService::class);
        $autoGenerateCode = $pricingService->isAutoGenerateItemCodeEnabled();

        $filename = $variant === 'wholesale'
            ? 'inventory_items_template_with_wholesale.csv'
            : 'inventory_items_template.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ];

        $columns = [
            'name',
            'code',
            'barcode',
            'description',
            'unit_of_measure',
            'pack_size',
            'pack_cost',
            'use_profit_margin',
            'profit_margin',
            'unit_price',
            'minimum_stock',
            'maximum_stock',
            'reorder_level',
            'track_expiry',
            'quantity',
            'expiry_date',
            'batch_number',
        ];

        $useBarcode = inventory_barcode_enabled();
        if (!$useBarcode) {
            $columns = array_values(array_filter($columns, fn ($column) => $column !== 'barcode'));
        }

        if ($autoGenerateCode) {
            $columns = array_values(array_filter($columns, fn ($column) => $column !== 'code'));
        }

        // Sample beverage products (TZS). pack_cost is per pack; unit_price is manual unless use_profit_margin is Yes.
        // barcode is optional — used by POS handheld scanners (matches barcode or item code).
        $baseSampleData = [
            ['Coca Cola 500ml', 'CC500', '6001234567001', 'Coca Cola soft drink 500ml bottle', 'bottles', '1', '800', 'No', '', '1200', '50', '500', '100', 'Yes'],
            ['Pepsi 500ml', 'PP500', '6001234567002', 'Pepsi soft drink 500ml bottle', 'bottles', '1', '750', 'No', '', '1150', '50', '500', '100', 'Yes'],
            ['Sprite 500ml', 'SP500', '6001234567003', 'Sprite lemon-lime drink 500ml bottle', 'bottles', '1', '750', 'No', '', '1150', '40', '400', '80', 'Yes'],
            ['Fanta Orange 500ml', 'FO500', '6001234567004', 'Fanta orange flavored drink 500ml bottle', 'bottles', '1', '750', 'No', '', '1150', '40', '400', '80', 'Yes'],
            ['Mountain Dew 500ml', 'MD500', '6001234567005', 'Mountain Dew citrus drink 500ml bottle', 'bottles', '1', '850', 'No', '', '1250', '30', '300', '60', 'Yes'],
            ['Red Bull Energy 250ml', 'RB250', '6001234567006', 'Red Bull energy drink 250ml can', 'cans', '1', '1500', 'No', '', '2500', '20', '200', '40', 'Yes'],
            ['Monster Energy 500ml', 'ME500', '6001234567007', 'Monster energy drink 500ml can', 'cans', '1', '1800', 'No', '', '2800', '15', '150', '30', 'Yes'],
            ['Aquafina Water 500ml', 'AQ500', '', 'Aquafina purified water 500ml bottle', 'bottles', '1', '300', 'No', '', '600', '100', '1000', '200', 'No'],
            ['Dasani Water 500ml', 'DS500', '', 'Dasani purified water 500ml bottle', 'bottles', '1', '300', 'No', '', '600', '100', '1000', '200', 'No'],
            ['7UP 500ml', 'SU500', '6001234567010', '7UP lemon-lime drink 500ml bottle', 'bottles', '1', '750', 'No', '', '1150', '40', '400', '80', 'Yes'],
            ['Dr Pepper 500ml', 'DP500', '6001234567011', 'Dr Pepper soft drink 500ml bottle', 'bottles', '1', '800', 'No', '', '1200', '30', '300', '60', 'Yes'],
            ['Gatorade Sports Drink 500ml', 'GT500', '6001234567012', 'Gatorade sports drink 500ml bottle', 'bottles', '1', '1000', 'No', '', '1800', '25', '250', '50', 'Yes'],
            ['Powerade Sports Drink 500ml', 'PW500', '6001234567013', 'Powerade sports drink 500ml bottle', 'bottles', '1', '950', 'No', '', '1750', '25', '250', '50', 'Yes'],
            ['Juice Orange 1L', 'JO1L', '6001234567014', 'Fresh orange juice 1 liter carton', 'cartons', '1', '2000', 'No', '', '3500', '20', '200', '40', 'Yes'],
            ['Juice Apple 1L', 'JA1L', '6001234567015', 'Fresh apple juice 1 liter carton', 'cartons', '1', '2200', 'No', '', '3700', '20', '200', '40', 'Yes'],
            ['Iced Tea Lemon 500ml', 'IT500', '6001234567016', 'Lemon flavored iced tea 500ml bottle', 'bottles', '1', '900', 'No', '', '1500', '35', '350', '70', 'Yes'],
            ['Coffee Frappuccino 500ml', 'CF500', '6001234567017', 'Coffee frappuccino drink 500ml bottle', 'bottles', '6', '6000', 'Yes', '25', '1250', '20', '200', '40', 'Yes'],
            ['Green Tea 500ml', 'GT500B', '6001234567018', 'Unsweetened green tea 500ml bottle', 'bottles', '1', '1000', 'No', '', '1600', '25', '250', '50', 'Yes'],
            ['Coconut Water 500ml', 'CW500', '6001234567019', 'Natural coconut water 500ml bottle', 'bottles', '1', '1500', 'No', '', '2500', '15', '150', '30', 'Yes'],
            ['Energy Shot 60ml', 'ES60', '6001234567020', 'High caffeine energy shot 60ml bottle', 'bottles', '12', '9600', 'Yes', '20', '960', '50', '500', '100', 'Yes'],
        ];

        $unitPriceIndex = 9;
        if (!$useBarcode) {
            $unitPriceIndex--;
        }
        if ($autoGenerateCode) {
            $unitPriceIndex--;
        }
        $sampleData = [];
        $rowIndex = 0;
        foreach ($baseSampleData as $row) {
            if (!$useBarcode) {
                array_splice($row, 2, 1);
            }
            if ($autoGenerateCode) {
                array_splice($row, 1, 1);
            }

            $trackExpiry = strtolower(trim((string) end($row))) === 'yes';
            $quantity = $rowIndex < 3 ? '20' : '0';
            $row[] = $quantity;
            // expiry_date required when track_expiry=Yes and quantity>0
            $row[] = ($trackExpiry && $quantity !== '0')
                ? now()->addMonths(6)->format('Y-m-d')
                : '';
            $row[] = ($trackExpiry && $quantity !== '0') ? 'BATCH-'.($rowIndex + 1) : '';

            if ($variant === 'wholesale') {
                $unitPrice = is_numeric($row[$unitPriceIndex] ?? null) ? (float) $row[$unitPriceIndex] : 0;
                // First rows: wholesale enabled with ~10% below retail; water rows: retail only
                if ($rowIndex < 12 && $unitPrice > 0) {
                    $wholesale = number_format(round($unitPrice * 0.9, 2), 2, '.', '');
                    $sampleData[] = array_merge($row, ['Yes', $wholesale]);
                } else {
                    $sampleData[] = array_merge($row, ['No', '']);
                }
            } else {
                $sampleData[] = $row;
            }
            $rowIndex++;
        }

        if ($variant === 'wholesale') {
            $columns[] = 'has_wholesale';
            $columns[] = 'wholesale_unit_price';
        }

        $callback = function () use ($columns, $sampleData) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $columns);

            foreach ($sampleData as $row) {
                fputcsv($file, $row);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Get stock quantities for a specific item across all locations
     */
    public function getItemStock($encodedId)
    {
        $decoded = Hashids::decode($encodedId);
        $itemId = !empty($decoded) ? $decoded[0] : null;
        
        if (!$itemId) {
            return response()->json(['error' => 'Invalid item ID'], 400);
        }

        $item = Item::findOrFail($itemId);
        $this->authorize('view', $item);

        $stockService = new InventoryStockService();
        
        return response()->json([
            'item' => [
                'id' => $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'unit_of_measure' => $item->unit_of_measure,
            ],
            'total_stock' => $stockService->getItemTotalStock($itemId),
            'stock_by_location' => $stockService->getItemStockByLocation($itemId)
        ]);
    }

    /**
     * Get comprehensive stock report for all items
     */
    public function getStockReport()
    {
        $this->authorize('viewAny', Item::class);
        
        $stockService = new InventoryStockService();
        $companyId = auth()->user()->company_id;
        
        return response()->json([
            'stock_report' => $stockService->getComprehensiveStockReport($companyId)
        ]);
    }

    /**
     * Get stock summary for a specific location
     */
    public function getLocationStock($locationId)
    {
        $this->authorize('viewAny', Item::class);
        
        $stockService = new InventoryStockService();
        
        return response()->json([
            'location_id' => $locationId,
            'stock_summary' => $stockService->getLocationStockSummary($locationId),
            'low_stock_items' => $stockService->getLowStockItemsAtLocation($locationId),
            'out_of_stock_items' => $stockService->getOutOfStockItemsAtLocation($locationId)
        ]);
    }



    /**
     * Create opening balance inventory movement with GL double-entry.
     */
    private function createOpeningBalanceMovement($item, $quantity)
    {
        app(InventoryOpeningBalanceService::class)->record(
            $item,
            (float) $quantity,
            (float) ($item->unit_cost ?? $item->cost_price ?? 0),
            session('location_id'),
            session('branch_id') ?? Auth::user()->branch_id,
            Auth::id(),
            'Opening Balance - ' . $item->code,
            'Opening balance stock entry'
        );
    }

    public function importStatus($batchId)
    {
        $batch = ImportBatch::find($batchId);
        
        if (!$batch || $batch->company_id !== Auth::user()->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Import batch not found'
            ], 404);
        }

        $percentage = 0;
        if ($batch->total_rows > 0) {
            $percentage = round(($batch->imported_rows + $batch->error_rows) / $batch->total_rows * 100, 2);
        }

        return response()->json([
            'success' => true,
            'batch_id' => $batch->id,
            'status' => $batch->status,
            'total_rows' => $batch->total_rows,
            'imported_rows' => $batch->imported_rows,
            'error_rows' => $batch->error_rows,
            'progress_percentage' => $percentage,
            'file_name' => $batch->file_name,
            'created_at' => $batch->created_at->format('M d, Y H:i'),
            'completed_at' => $batch->updated_at ? $batch->updated_at->format('M d, Y H:i') : null,
            'error_log' => $batch->error_log ? json_decode($batch->error_log, true) : [],
        ]);
    }

    /**
     * Export inventory items to CSV
     */
    public function export(Request $request)
    {
        $this->authorize('viewAny', Item::class);

        $companyId = Auth::user()->company_id;
        $stockService = new InventoryStockService();

        // Get all items for the company
        $items = Item::with('category')
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get();

        $filename = 'inventory_items_' . date('Y-m-d_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0'
        ];

        $callback = function() use ($items, $stockService) {
            $file = fopen('php://output', 'w');

            // Add BOM for UTF-8 to ensure Excel opens it correctly
            fwrite($file, "\xEF\xBB\xBF");

            // CSV Headers
            fputcsv($file, [
                'Name',
                'Code',
                'Category',
                'Cost Price',
                'Selling Price',
                'Min Stock',
                'Max Stock',
                'Reorder Level',
                'Current Stock',
                'Expiry Tracking'
            ]);

            // CSV Data
            foreach ($items as $item) {
                $currentStock = $stockService->getItemTotalStock($item->id);
                $expiryTracking = $item->track_expiry ? 'Yes' : 'No';

                fputcsv($file, [
                    $item->name ?? '',
                    $item->code ?? '',
                    $item->category ? $item->category->name : 'No Category',
                    number_format($item->cost_price ?? 0, 2),
                    number_format($item->unit_price ?? 0, 2),
                    $item->minimum_stock ?? 0,
                    $item->maximum_stock ?? 0,
                    $item->reorder_level ?? 0,
                    number_format($currentStock, 2),
                    $expiryTracking
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Empty barcode input is stored as null so uniqueness ignores blanks.
     */
    private function normalizeOptionalBarcode(?string $barcode): ?string
    {
        $barcode = trim((string) $barcode);

        return $barcode === '' ? null : $barcode;
    }
}
