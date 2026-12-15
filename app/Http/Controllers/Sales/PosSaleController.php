<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Sales\Concerns\ProvidesSalesItemSearch;
use App\Models\Sales\PosSale;
use App\Models\Sales\PosSaleItem;
use App\Models\Inventory\Item as InventoryItem;
use App\Models\Customer;
use App\Models\Branch;
use App\Models\BankAccount;
use App\Models\Inventory\Movement;
use App\Models\Inventory\Item;
use App\Models\SystemSetting;
use App\Services\FxTransactionRateService;
use App\Services\Sales\SalePriceEditGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Vinkla\Hashids\Facades\Hashids;

class PosSaleController extends Controller
{
    use ProvidesSalesItemSearch;

    /**
     * Display POS interface
     */
    public function index()
    {
        $loginLocationId = session('location_id');
        
        // If no location is set, try to set default location
        if (!$loginLocationId) {
            $user = auth()->user();
            $defaultLocation = $user->defaultLocation()->first();
            
            if ($defaultLocation) {
                session(['location_id' => $defaultLocation->id, 'branch_id' => $defaultLocation->branch_id]);
                $loginLocationId = $defaultLocation->id;
            } else {
                $firstLocation = $user->locations()->first();
                if ($firstLocation) {
                    session(['location_id' => $firstLocation->id, 'branch_id' => $firstLocation->branch_id]);
                    $loginLocationId = $firstLocation->id;
                }
            }
        }
        
        // Fast open: do NOT hydrate ~2k product cards on first paint — grid loads via AJAX.
        $inventoryItems = collect();
        $stockMap = [];
        $expiryMap = [];

        // Create a virtual walk-in customer object (not saved to database)
        $walkInCustomer = (object) [
            'id' => 0, // Special ID for walk-in customer
            'name' => 'Walk-in Customer',
            'description' => 'Walk-in Sales Customer',
            'phone1' => 'N/A',
            'workAddress' => 'Walk-in Sales',
            'category' => 'retail',
        ];

        // Fetch bank accounts for payment method selection, respecting branch scope
        $user = auth()->user();
        $branchId = session('branch_id') ?? ($user->branch_id ?? null);
        $bankAccounts = \App\Models\BankAccount::query()
            ->select(['id', 'name', 'currency', 'account_number', 'branch_id', 'is_all_branches'])
            ->orderBy('name')
            ->where(function ($q) use ($branchId) {
                $q->where('is_all_branches', true);
                if ($branchId) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->get();

        // Get all categories for the filter dropdown
        $categories = \App\Models\Inventory\Category::where('company_id', auth()->user()->company_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        // POS default: start with No VAT unless user chooses otherwise
        $defaultVatRate = 0.00;
        $defaultVatType = 'no_vat';
        $posAutoPrintReceipt = (bool) SystemSetting::getValue('pos_auto_print_receipt', true);
        $posProductsUrl = route('sales.pos.products');

        return view('sales.pos.index', compact(
            'inventoryItems', 'stockMap', 'expiryMap', 'walkInCustomer', 'bankAccounts', 'categories', 'defaultVatRate', 'defaultVatType', 'posAutoPrintReceipt', 'posProductsUrl', 'loginLocationId'
        ));
    }

    /**
     * AJAX product grid for POS (paginated + search — keeps /pos-sales opening fast).
     */
    public function products(Request $request)
    {
        $user = Auth::user();
        $companyId = (int) $user->company_id;
        $locationId = session('location_id') ? (int) session('location_id') : null;
        $branchId = session('branch_id') ? (int) session('branch_id') : ($user->branch_id ? (int) $user->branch_id : null);
        $search = trim((string) $request->input('q', ''));
        $categoryId = $request->filled('category_id') ? (int) $request->category_id : null;
        $categoryName = trim((string) $request->input('category', ''));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = min(96, max(24, (int) $request->input('per_page', 48)));

        $stockService = new \App\Services\InventoryStockService();
        $query = InventoryItem::query()
            ->with(['category:id,name'])
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->select([
                'id', 'company_id', 'category_id', 'name', 'code',
                'unit_price', 'wholesale_unit_price', 'has_wholesale',
                'track_stock', 'track_expiry', 'item_type', 'unit_of_measure',
            ]);
        if (Schema::hasColumn('inventory_items', 'barcode')) {
            $query->addSelect('barcode');
        }

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        } elseif ($categoryName !== '') {
            $query->whereHas('category', fn ($q) => $q->where('name', $categoryName));
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like);
                if (Schema::hasColumn('inventory_items', 'barcode')) {
                    $q->orWhere('barcode', 'like', $like);
                }
            });
        }

        $paginator = $query->orderBy('name')->paginate($perPage, ['*'], 'page', $page);
        $pageItems = collect($paginator->items());
        InventoryItem::withResolvedPricesForContext($pageItems, $branchId, $locationId);
        $pageIds = $pageItems->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stockMap = $locationId
            ? $stockService->getStockMapForItemsAtLocation($locationId, $pageIds)
            : [];
        $expiryMap = $stockService->getEarliestExpiryMapForLocation($locationId, $pageIds);

        $products = $pageItems->map(function (InventoryItem $item) use ($stockMap, $expiryMap) {
            $itemType = $item->item_type ?? 'product';
            $trackStock = (bool) ($item->track_stock ?? true);
            $stock = ($itemType !== 'service' && $trackStock)
                ? (float) ($stockMap[$item->id] ?? 0)
                : 0.0;
            $outOfStock = $itemType !== 'service' && $trackStock && $stock <= 0;
            $expiry = ($item->track_expiry && ! empty($expiryMap[$item->id]))
                ? $expiryMap[$item->id]
                : null;

            return [
                'id' => (int) $item->id,
                'name' => (string) $item->name,
                'code' => (string) $item->code,
                'barcode' => (string) ($item->barcode ?? ''),
                'category' => (string) ($item->category->name ?? ''),
                'unit_price' => (float) ($item->resolved_unit_price ?? $item->unit_price ?? 0),
                'has_wholesale' => (bool) $item->has_wholesale,
                'wholesale_unit_price' => $item->has_wholesale
                    ? (float) ($item->resolved_wholesale_unit_price ?? $item->wholesale_unit_price ?? 0)
                    : 0.0,
                'stock' => $stock,
                'out_of_stock' => $outOfStock,
                'item_type' => $itemType,
                'track_stock' => $trackStock,
                'expiry' => $expiry,
            ];
        })->values();

        return response()->json([
            'products' => $products,
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ]);
    }

    /**
     * Persist POS auto-print preference.
     */
    public function updateAutoPrint(Request $request)
    {
        $enabled = $request->boolean('enabled');

        SystemSetting::setValue(
            'pos_auto_print_receipt',
            $enabled,
            'boolean',
            'sales',
            'Auto Print POS Receipt',
            'Automatically open the thermal receipt print dialog after completing a POS sale.'
        );
        SystemSetting::clearCache();

        return response()->json([
            'success' => true,
            'enabled' => $enabled,
        ]);
    }

    /**
     * Get inventory item details for POS
     */
    public function getItemDetails(Request $request)
    {
        $itemId = $request->input('item_id');
        $item = InventoryItem::find($itemId);

        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        // For service items, don't check stock - return 0 or null
        $currentStock = 0;
        if ($item->item_type !== 'service' && $item->track_stock) {
            $stockService = new \App\Services\InventoryStockService();
            $currentStock = $stockService->getItemStockAtLocation($item->id, session('location_id'));
        }

        $branchId = session('branch_id') ?? (Auth::user()->branch_id ?? null);
        $locationId = session('location_id');

        Item::withResolvedPricesForContext(collect([$item]), $branchId, $locationId);

        return response()->json([
            'id' => $item->id,
            'name' => $item->name,
            'code' => $item->code,
            'description' => $item->description,
            'unit_of_measure' => $item->unit_of_measure,
            'unit_price' => $item->getUnitPriceForBranchOrLocation($branchId, $locationId),
            'has_wholesale' => (bool) $item->has_wholesale,
            'wholesale_unit_price' => $item->has_wholesale
                ? (float) ($item->resolved_wholesale_unit_price ?? $item->getWholesaleUnitPriceForBranchOrLocation($branchId, $locationId))
                : null,
            'current_stock' => $currentStock,
            'cost_price' => $item->getCostPriceForBranchOrLocation($branchId, $locationId),
            'vat_rate' => $item->vat_rate ?? 18.00,
            'vat_type' => $item->vat_type ?? 'inclusive',
            'item_type' => $item->item_type ?? 'product',
            'track_stock' => (bool) $item->track_stock,
        ]);
    }

    /**
     * Find a POS product by exact item code or barcode (handheld scanner / QR fallback).
     */
    public function findProductByCode(Request $request)
    {
        $code = trim((string) $request->input('code', ''));
        if ($code === '') {
            return response()->json(['error' => 'Code is required'], 422);
        }

        $companyId = Auth::user()->company_id;
        $locationId = session('location_id');
        $branchId = session('branch_id') ?? (Auth::user()->branch_id ?? null);
        $normalized = mb_strtolower($code);

        $query = InventoryItem::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where(function ($q) use ($normalized) {
                $q->whereRaw('LOWER(code) = ?', [$normalized]);
                if (inventory_barcode_enabled() && Schema::hasColumn('inventory_items', 'barcode')) {
                    $q->orWhereRaw('LOWER(barcode) = ?', [$normalized]);
                }
            });

        $item = $query->first();

        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        $itemType = $item->item_type ?? 'product';
        $trackStock = (bool) ($item->track_stock ?? true);
        $currentStock = 0;
        if ($itemType !== 'service' && $trackStock) {
            $stockService = new \App\Services\InventoryStockService();
            $currentStock = $locationId
                ? $stockService->getItemStockAtLocation($item->id, $locationId)
                : $stockService->getItemTotalStock($item->id);
        }

        Item::withResolvedPricesForContext(collect([$item]), $branchId, $locationId);

        $isOutOfStock = $itemType !== 'service' && $trackStock && $currentStock <= 0;

        return response()->json([
            'product' => [
                'id' => $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'barcode' => $item->barcode ?? null,
                'item_type' => $itemType,
                'track_stock' => $trackStock,
                'unit_price' => $item->getUnitPriceForBranchOrLocation($branchId, $locationId),
                'has_wholesale' => (bool) $item->has_wholesale,
                'wholesale_unit_price' => $item->has_wholesale
                    ? (float) ($item->resolved_wholesale_unit_price ?? $item->getWholesaleUnitPriceForBranchOrLocation($branchId, $locationId))
                    : 0,
                'current_stock' => $currentStock,
                'is_out_of_stock' => $isOutOfStock,
                'vat_type' => 'no_vat',
                'vat_rate' => 0,
            ],
        ]);
    }

    /**
     * Store a new POS sale
     */
    public function store(Request $request)
    {
        // Check for branch ID first
        $branchId = session('branch_id') ?? (Auth::user()->branch_id ?? null);
        if (!$branchId) {
            return response()->json([
                'success' => false,
                'message' => 'Please select a branch before creating POS sale.'
            ], 400);
        }

        $request->validate([
            'customer_id' => 'required|integer',
            'payment_method' => 'required|in:bank',
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'bank_amount' => 'required|numeric|min:0.01',
            'sale_date' => 'required|date',
            'currency' => 'nullable|string|max:3',
            'exchange_rate' => 'nullable|numeric|min:0.000001',
            'discount_type' => 'nullable|in:none,percentage,fixed',
            'discount_rate' => 'nullable|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.inventory_item_id' => 'required|exists:inventory_items,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.vat_type' => 'required|in:inclusive,exclusive,no_vat',
            'items.*.vat_rate' => 'required|numeric|min:0',
            'items.*.price_tier' => 'nullable|in:retail,wholesale',
            'withholding_tax_type' => 'nullable|in:percentage,fixed',
            'withholding_tax_rate' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        $tierErrors = InventoryItem::priceTierValidationErrors($request);
        if ($tierErrors !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $tierErrors,
            ], 422);
        }

        SalePriceEditGuard::enforceCatalogPricesOnRequest(
            $request,
            $branchId ? (int) $branchId : null,
            session('location_id') ? (int) session('location_id') : null
        );
        
        // Additional validation: if discount_type is percentage or fixed, discount_rate must be greater than 0
        if (in_array($request->discount_type, ['percentage', 'fixed']) && ($request->discount_rate == 0 || $request->discount_rate == null)) {
            return response()->json([
                'success' => false,
                'message' => 'Discount rate is required when discount type is ' . $request->discount_type
            ], 422);
        }

        DB::beginTransaction();

        try {
            $stockService = new \App\Services\InventoryStockService();
            
            // Handle walk-in customer (customer_id = 0) - no database insertion
            $customerId = $request->customer_id;
            $customerName = null;
            
            if ($customerId == 0) {
                // For walk-in customers, set customer_id to null and use customer_name
                $customerId = null;
                $customerName = 'Walk-in Customer';
            }

            // Get functional currency
            $functionalCurrency = SystemSetting::getValue('functional_currency', Auth::user()->company->functional_currency ?? 'TZS');
            $saleCurrency = $request->currency ?? $functionalCurrency;
            $companyId = Auth::user()->company_id;

            // Get exchange rate using FxTransactionRateService
            $fxTransactionRateService = app(FxTransactionRateService::class);
            $userProvidedRate = $request->filled('exchange_rate') ? (float) $request->exchange_rate : null;
            $rateResult = $fxTransactionRateService->getTransactionRate(
                $saleCurrency,
                $functionalCurrency,
                $request->sale_date,
                $companyId,
                $userProvidedRate
            );
            $exchangeRate = $rateResult['rate'];
            $fxRateUsed = $exchangeRate; // Store the rate used for fx_rate_used field
            
            // Create POS sale
            $posSale = PosSale::create([
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'sale_date' => $request->sale_date,
                'terminal_id' => $request->terminal_id ?? 'POS-' . Auth::id(),
                'operator_id' => Auth::id(),
                'payment_method' => 'bank',
                'cash_amount' => 0,
                'card_amount' => 0,
                'mobile_money_amount' => 0,
                'bank_amount' => $request->bank_amount,
                'bank_account_id' => $request->bank_account_id,
                'currency' => $saleCurrency,
                'exchange_rate' => $exchangeRate,
                'fx_rate_used' => $fxRateUsed,
                'vat_rate' => $request->vat_rate ?? 18.00,
                'vat_type' => $request->vat_type ?? 'inclusive',
                'discount_type' => $request->discount_type ?? 'none',
                'discount_rate' => $request->discount_rate ?? 0,
                'withholding_tax_type' => $request->withholding_tax_type ?? 'percentage',
                'withholding_tax_rate' => $request->withholding_tax_rate ?? 0,
                'notes' => $request->notes,
                'branch_id' => $branchId,
                'company_id' => Auth::user()->company_id,
                'created_by' => Auth::id(),
            ]);

            $inventoryItemsById = InventoryItem::whereIn(
                'id',
                collect($request->items)->pluck('inventory_item_id')->unique()
            )->get()->keyBy('id');
            $stockMap = $stockService->getStockMapForItemsAtLocation(
                session('location_id'),
                $inventoryItemsById->keys()->all()
            );

            foreach ($request->items as $itemData) {
                $inventoryItem = $inventoryItemsById->get($itemData['inventory_item_id']);
                if (!$inventoryItem) {
                    throw new \Exception('Inventory item not found: ' . $itemData['inventory_item_id']);
                }

                $requestedQuantity = $itemData['quantity'];

                if ($inventoryItem->item_type !== 'service' && $inventoryItem->track_stock) {
                    $availableStock = $stockMap[$inventoryItem->id] ?? 0.0;
                    if ($availableStock < $requestedQuantity) {
                        throw new \Exception("Insufficient stock for {$inventoryItem->name}. Available: {$availableStock}, Requested: {$requestedQuantity}");
                    }
                }

                $posSaleItem = PosSaleItem::create([
                    'pos_sale_id' => $posSale->id,
                    'inventory_item_id' => $inventoryItem->id,
                    'item_name' => $inventoryItem->name,
                    'quantity' => $requestedQuantity,
                    'unit_price' => $itemData['unit_price'],
                    'price_tier' => InventoryItem::normalizedPriceTier($itemData['price_tier'] ?? null),
                    'vat_type' => $itemData['vat_type'],
                    'vat_rate' => $itemData['vat_rate'],
                    'vat_amount' => 0,
                    'discount_type' => 'none',
                    'discount_rate' => 0,
                    'discount_amount' => 0,
                    'line_total' => 0,
                ]);

                $posSaleItem->calculateLineTotal();
                $posSaleItem->save();
            }

            $posSale->load('items');
            $posSale->updateTotals();
            $posSale->processPayment();
            $posSale->createDoubleEntryTransactions();

            DB::commit();

            $autoPrint = (bool) SystemSetting::getValue('pos_auto_print_receipt', true);

            return response()->json([
                'success' => true,
                'message' => 'POS sale completed successfully!',
                'pos_sale_id' => $posSale->id,
                'pos_number' => $posSale->pos_number,
                'receipt_url' => $autoPrint ? route('sales.pos.receipt', $posSale->encoded_id) : null,
                'redirect_url' => route('sales.pos.index')
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to complete POS sale: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * Display POS sale details
     */
    public function show($encodedId)
    {
        $posSaleId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$posSaleId) {
            return redirect()->route('sales.pos.index')
                ->with('error', 'Invalid POS sale ID');
        }

        $posSale = PosSale::with([
            'customer', 
            'items.inventoryItem', 
            'branch', 
            'company', 
            'createdBy', 
            'updatedBy',
            'operator',
            'glTransactions.chartAccount',
            'bankAccount'
        ])->findOrFail($posSaleId);

        return view('sales.pos.show', compact('posSale'));
    }

    /**
     * Edit POS sale
     */
    public function edit($encodedId)
    {
        $posSaleId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$posSaleId) {
            return redirect()->route('sales.pos.index')
                ->with('error', 'Invalid POS sale ID');
        }

        $posSale = PosSale::with(['items.inventoryItem', 'customer', 'operator', 'branch'])
            ->findOrFail($posSaleId);

        $loginLocationId = session('location_id');
        $posInventory = $this->preparePosInventoryContext($loginLocationId);
        extract($posInventory);

        // Create a map of original quantities by item_id for frontend validation
        $originalQuantities = [];
        foreach ($posSale->items as $item) {
            $itemId = $item->inventory_item_id;
            if (!isset($originalQuantities[$itemId])) {
                $originalQuantities[$itemId] = 0;
            }
            $originalQuantities[$itemId] += $item->quantity;
        }

        // Fetch bank accounts for payment method selection, respecting branch scope
        $user = auth()->user();
        $branchId = session('branch_id') ?? ($user->branch_id ?? null);
        $bankAccounts = BankAccount::orderBy('name')
            ->where(function ($q) use ($branchId) {
                $q->where('is_all_branches', true);
                if ($branchId) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->get();

        return view('sales.pos.edit', compact(
            'posSale', 'inventoryItems', 'itemOptionsForSelect', 'bankAccounts', 'originalQuantities', 'itemSearchUrl'
        ));
    }

    /**
     * Update POS sale
     */
    public function update(Request $request, $encodedId)
    {
        $posSaleId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$posSaleId) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid POS sale ID'
            ], 404);
        }

        $posSale = PosSale::findOrFail($posSaleId);

        $request->validate([
            'sale_date' => 'required|date',
            'customer_id' => 'nullable|exists:customers,id',
            'customer_name' => 'nullable|string|max:255',
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'bank_amount' => 'required|numeric|min:0',
            'discount_type' => 'required|in:none,percentage,fixed',
            'discount_rate' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|exists:inventory_items,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.vat_rate' => 'nullable|numeric|min:0',
            'items.*.vat_type' => 'required|in:inclusive,exclusive,no_vat',
            'items.*.price_tier' => 'nullable|in:retail,wholesale',
        ]);

        $tierErrors = InventoryItem::priceTierValidationErrors($request);
        if ($tierErrors !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $tierErrors,
            ], 422);
        }

        SalePriceEditGuard::enforceCatalogPricesOnRequest(
            $request,
            session('branch_id') ? (int) session('branch_id') : (Auth::user()->branch_id ? (int) Auth::user()->branch_id : null),
            session('location_id') ? (int) session('location_id') : null
        );
        
        // Additional validation: if discount_type is percentage or fixed, discount_rate must be greater than 0
        if (in_array($request->discount_type, ['percentage', 'fixed']) && ($request->discount_rate == 0 || $request->discount_rate == null)) {
            return response()->json([
                'success' => false,
                'message' => 'Discount rate is required when discount type is ' . $request->discount_type
            ], 422);
        }

        DB::beginTransaction();

        try {
            // Update POS sale
            $posSale->update([
                'sale_date' => $request->sale_date,
                'customer_id' => $request->customer_id,
                'customer_name' => $request->customer_name,
                'payment_method' => 'bank', // Always bank for POS sales
                'bank_account_id' => $request->bank_account_id,
                'bank_amount' => $request->bank_amount,
                'discount_type' => $request->discount_type,
                'discount_rate' => $request->discount_rate ?? 0,
                'notes' => $request->notes,
            ]);

            // Stock is now tracked via movements, no need to restore directly

            // Get old items and create a map of original quantities by item_id
            // This is needed to add back original quantities when checking stock availability
            $oldItems = $posSale->items()->with('inventoryItem')->get();
            $originalQuantities = [];
            foreach ($oldItems as $oldItem) {
                $itemId = $oldItem->inventory_item_id;
                if (!isset($originalQuantities[$itemId])) {
                    $originalQuantities[$itemId] = 0;
                }
                $originalQuantities[$itemId] += $oldItem->quantity;
            }

            // Restore expiry tracking for old items before deleting them
            foreach ($oldItems as $oldItem) {
                if ($oldItem->inventoryItem && 
                    $oldItem->inventoryItem->track_expiry && 
                    $oldItem->expiry_date && 
                    $oldItem->batch_number && 
                    session('location_id')) {
                    
                    // Restore expiry tracking by adding back the consumed quantity
                    // We'll restore to layers matching the batch number and expiry date
                    $expiryService = new \App\Services\ExpiryStockService();
                    
                    // Find matching expiry tracking layers (may be empty if layers were fully consumed)
                    $matchingLayers = \App\Models\Inventory\ExpiryTracking::forItem($oldItem->inventory_item_id)
                        ->forLocation(session('location_id'))
                        ->where('batch_number', $oldItem->batch_number)
                        ->whereDate('expiry_date', $oldItem->expiry_date)
                        ->get();
                    
                    // Restore quantity to matching layers if they exist
                    $quantityToRestore = $oldItem->quantity;
                    if ($matchingLayers->isNotEmpty()) {
                        // Restore to the first matching layer
                        $firstLayer = $matchingLayers->first();
                        $firstLayer->add($quantityToRestore, $firstLayer->unit_cost);
                    } else {
                        // No matching layers found, create a new layer with the restored stock
                        // Use resolved cost price (location → branch → default)
                        $restoreCost = $oldItem->inventoryItem 
                            ? $oldItem->inventoryItem->getCostPriceForBranchOrLocation($posSale->branch_id, session('location_id')) 
                            : 0;
                        $expiryService->addStock(
                            $oldItem->inventory_item_id,
                            session('location_id'),
                            $quantityToRestore,
                            $restoreCost,
                            $oldItem->expiry_date,
                            'pos_sale_restore',
                            $posSale->id,
                            $oldItem->batch_number,
                            $posSale->pos_number
                        );
                    }
                }
            }

            // Delete existing inventory movements for this sale
            // This restores the stock that was deducted when the sale was created
            Movement::where('reference_type', 'pos_sale')
                ->where('reference_id', $posSale->id)
                ->delete();

            // Delete existing items
            $posSale->items()->delete();

            $stockService = new \App\Services\InventoryStockService();
            $inventoryItemsById = InventoryItem::whereIn(
                'id',
                collect($request->items)->pluck('item_id')->unique()
            )->get()->keyBy('id');
            $stockMap = $stockService->getStockMapForItemsAtLocation(
                session('location_id'),
                $inventoryItemsById->keys()->all()
            );

            foreach ($request->items as $itemData) {
                $inventoryItem = $inventoryItemsById->get($itemData['item_id']);

                if (!$inventoryItem) {
                    throw new \Exception('Inventory item not found: ' . $itemData['item_id']);
                }

                if ($inventoryItem->item_type !== 'service' && $inventoryItem->track_stock) {
                    $availableStock = $stockMap[$inventoryItem->id] ?? 0.0;
                    $requestedQuantity = $itemData['quantity'];
                    $originalQuantity = $originalQuantities[$inventoryItem->id] ?? 0;
                    $adjustedAvailableStock = $availableStock + $originalQuantity;

                    if ($adjustedAvailableStock < $requestedQuantity) {
                        throw new \Exception("Insufficient stock for {$inventoryItem->name}. Available: {$adjustedAvailableStock}, Requested: {$requestedQuantity}");
                    }
                }

                // Calculate line total before creating
                $quantity = $itemData['quantity'];
                $unitPrice = $itemData['unit_price'];
                $vatRate = $itemData['vat_rate'] ?? 0;
                // Normalize VAT type to handle case variations
                $vatType = strtolower(trim($itemData['vat_type'] ?? 'no_vat'));
                
                $baseAmount = $quantity * $unitPrice;
                
                // Calculate VAT
                $vatAmount = 0;
                if ($vatType === 'inclusive') {
                    $vatAmount = $baseAmount * ($vatRate / (100 + $vatRate));
                } elseif ($vatType === 'exclusive') {
                    $vatAmount = $baseAmount * ($vatRate / 100);
                }
                
                // Calculate line total
                $lineTotal = 0;
                if ($vatType === 'inclusive') {
                    $lineTotal = $baseAmount; // For inclusive, line total is baseAmount (includes VAT)
                } else {
                    $lineTotal = $baseAmount + $vatAmount; // For exclusive, add VAT to base
                }

                // Create POS sale item
                $posSaleItem = $posSale->items()->create([
                    'inventory_item_id' => $itemData['item_id'],
                    'item_name' => $inventoryItem->name,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'price_tier' => InventoryItem::normalizedPriceTier($itemData['price_tier'] ?? null),
                    'vat_rate' => $vatRate,
                    'vat_amount' => $vatAmount,
                    'vat_type' => $vatType,
                    'discount_type' => 'none',
                    'discount_rate' => 0,
                    'discount_amount' => 0,
                    'line_total' => $lineTotal,
                ]);
            }

            $posSale->load('items');
            $posSale->updateTotals();
            $posSale->glTransactions()->delete();
            $posSale->createDoubleEntryTransactions();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'POS sale updated successfully',
                'redirect_url' => route('sales.pos.show', $encodedId)
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to update POS sale: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Print POS receipt
     */
    public function printReceipt($encodedId)
    {
        $posSaleId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$posSaleId) {
            return redirect()->route('sales.pos.index')
                ->with('error', 'Invalid POS sale ID');
        }

        $posSale = PosSale::with([
            'customer',
            'items.inventoryItem',
            'branch',
            'company',
            'operator',
            'bankAccount',
        ])->findOrFail($posSaleId);

        // Mark as printed
        $posSale->update(['receipt_printed' => true]);

        return view('sales.pos.receipt', compact('posSale'));
    }

    /**
     * Legacy print route alias.
     */
    public function print($encodedId)
    {
        return $this->printReceipt($encodedId);
    }

    /**
     * Get POS sales list
     */
    public function list(Request $request)
    {
        $branchId = session('branch_id') ?? (Auth::user()->branch_id ?? null);
        $companyId = Auth::user()->company_id;

        if ($request->ajax()) {
            $baseQuery = PosSale::query()
                ->where('pos_sales.company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('pos_sales.branch_id', $branchId));

            $applyFilters = function ($query) use ($request) {
                if ($request->filled('start_date')) {
                    $query->where('pos_sales.sale_date', '>=', Carbon::parse($request->start_date)->startOfDay());
                }
                if ($request->filled('end_date')) {
                    $query->where('pos_sales.sale_date', '<=', Carbon::parse($request->end_date)->endOfDay());
                }
                if ($request->filled('operator_id')) {
                    $query->where('pos_sales.operator_id', $request->operator_id);
                }
                if ($request->filled('payment_method')) {
                    $query->where('pos_sales.payment_method', $request->payment_method);
                }

                $searchValue = trim((string) $request->input('search.value', ''));
                if ($searchValue !== '') {
                    $like = $searchValue . '%';
                    $contains = '%' . $searchValue . '%';
                    $query->where(function ($q) use ($like, $contains) {
                        $q->where('pos_sales.pos_number', 'like', $like)
                            ->orWhere('pos_sales.customer_name', 'like', $contains);
                    });
                }

                return $query;
            };

            $query = $applyFilters(clone $baseQuery)
                ->select([
                    'pos_sales.id',
                    'pos_sales.pos_number',
                    'pos_sales.customer_name',
                    'pos_sales.sale_date',
                    'pos_sales.total_amount',
                    'pos_sales.payment_method',
                    'pos_sales.operator_id',
                ]);

            $orderColumn = (int) $request->input('order.0.column', 2);
            $orderDir = $request->input('order.0.dir', 'desc') === 'asc' ? 'asc' : 'desc';

            match ($orderColumn) {
                0 => $query->orderBy('pos_sales.pos_number', $orderDir),
                1 => $query->orderBy('pos_sales.customer_name', $orderDir),
                2 => $query->orderBy('pos_sales.sale_date', $orderDir)->orderBy('pos_sales.id', $orderDir),
                4 => $query->orderBy('pos_sales.total_amount', $orderDir),
                5 => $query->orderBy('pos_sales.payment_method', $orderDir),
                default => $query->orderBy('pos_sales.sale_date', 'desc')->orderBy('pos_sales.id', 'desc'),
            };

            $start = max(0, (int) $request->input('start', 0));
            $length = (int) $request->input('length', 25);
            if ($length < 1 || $length > 100) {
                $length = 25;
            }

            $rows = $query->toBase()->skip($start)->take($length + 1)->get();
            $hasMore = $rows->count() > $length;
            $posSales = $rows->take($length)->values();

            $recordsFiltered = $start + $posSales->count() + ($hasMore ? 1 : 0);
            $recordsTotal = $recordsFiltered;

            $saleIds = $posSales->pluck('id');
            $operatorIds = $posSales->pluck('operator_id')->filter()->unique()->values();
            $operatorNames = $operatorIds->isEmpty()
                ? collect()
                : DB::table('users')->whereIn('id', $operatorIds)->pluck('name', 'id');

            $itemStats = $saleIds->isEmpty()
                ? collect()
                : PosSaleItem::query()
                    ->whereIn('pos_sale_id', $saleIds)
                    ->selectRaw('pos_sale_id, COUNT(*) as items_count, MIN(expiry_date) as earliest_expiry')
                    ->groupBy('pos_sale_id')
                    ->get()
                    ->keyBy(fn ($row) => (int) $row->pos_sale_id);

            $data = $posSales->map(function ($posSale) use ($itemStats, $operatorNames) {
                $encodedId = Hashids::encode($posSale->id);
                $stats = $itemStats->get((int) $posSale->id);
                $expiryDateDisplay = '-';
                if (!empty($stats?->earliest_expiry)) {
                    $expiryDateDisplay = '<span class="badge bg-info"><i class="bx bx-calendar me-1"></i>'
                        . Carbon::parse($stats->earliest_expiry)->format('M d, Y')
                        . '</span>';
                }

                $paymentBadge = match ($posSale->payment_method) {
                    'cash' => 'success',
                    'card' => 'info',
                    'bank' => 'primary',
                    default => 'warning',
                };

                $saleDate = $posSale->sale_date
                    ? Carbon::parse($posSale->sale_date)->format('M d, Y h:i A')
                    : '';

                return [
                    'sale_number' => '<a href="' . route('sales.pos.show', $encodedId) . '" class="text-primary fw-bold">' . e($posSale->pos_number) . '</a>',
                    'customer_name' => e($posSale->customer_name ?: 'Walk-in Customer'),
                    'sale_date_formatted' => $saleDate,
                    'items_count' => number_format((int) ($stats?->items_count ?? 0)) . ' items',
                    'total_amount_formatted' => 'TZS ' . number_format($posSale->total_amount, 2),
                    'payment_method_text' => '<span class="badge bg-' . $paymentBadge . '">' . ucfirst(str_replace('_', ' ', $posSale->payment_method)) . '</span>',
                    'operator_name' => e($operatorNames[$posSale->operator_id] ?? 'N/A'),
                    'expiry_date' => $expiryDateDisplay,
                    'actions' => '<div class="d-flex gap-1 flex-nowrap">' .
                        '<a href="' . route('sales.pos.show', $encodedId) . '" class="btn btn-sm btn-outline-info" title="View"><i class="bx bx-show"></i></a>' .
                        '<a href="' . route('sales.pos.receipt', $encodedId) . '" class="btn btn-sm btn-outline-secondary" title="Print Receipt" target="_blank"><i class="bx bx-printer"></i></a>' .
                        '<a href="' . route('sales.pos.edit', $encodedId) . '" class="btn btn-sm btn-outline-warning" title="Edit"><i class="bx bx-edit"></i></a>' .
                        '<button type="button" class="btn btn-sm btn-outline-danger" onclick="deletePosSale(\'' . $encodedId . '\')" title="Delete"><i class="bx bx-trash"></i></button>' .
                        '</div>',
                ];
            })->all();

            return response()->json([
                'draw' => (int) $request->input('draw'),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $data,
            ]);
        }

        // Shell only — summary cards load via AJAX so large POS history does not block first paint.
        return view('sales.pos.list');
    }

    /**
     * Summary cards for POS list (async).
     */
    public function listSummary(Request $request)
    {
        $branchId = session('branch_id') ?? (Auth::user()->branch_id ?? null);
        $companyId = Auth::user()->company_id;

        $cacheKey = 'pos_list_summary:' . $companyId . ':' . ($branchId ?: 'all') . ':' . now()->toDateString();

        $data = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($companyId, $branchId) {
            $todayStart = now()->startOfDay();
            $todayEnd = now()->endOfDay();
            $monthStart = now()->startOfMonth();
            $monthEnd = now()->endOfMonth();

            $row = PosSale::query()
                ->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->toBase()
                ->selectRaw('
                    COUNT(*) as total_sales,
                    COALESCE(SUM(total_amount), 0) as total_amount,
                    SUM(CASE WHEN sale_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as today_sales,
                    COALESCE(SUM(CASE WHEN sale_date BETWEEN ? AND ? THEN total_amount ELSE 0 END), 0) as today_amount,
                    SUM(CASE WHEN sale_date BETWEEN ? AND ? THEN 1 ELSE 0 END) as month_sales,
                    COALESCE(SUM(CASE WHEN sale_date BETWEEN ? AND ? THEN total_amount ELSE 0 END), 0) as month_amount
                ', [
                    $todayStart, $todayEnd,
                    $todayStart, $todayEnd,
                    $monthStart, $monthEnd,
                    $monthStart, $monthEnd,
                ])
                ->first();

            return [
                'totalSales' => (int) ($row->total_sales ?? 0),
                'totalAmount' => (float) ($row->total_amount ?? 0),
                'todaySales' => (int) ($row->today_sales ?? 0),
                'todayAmount' => (float) ($row->today_amount ?? 0),
                'thisMonthSales' => (int) ($row->month_sales ?? 0),
                'thisMonthAmount' => (float) ($row->month_amount ?? 0),
            ];
        });

        return response()->json($data);
    }

    /**
     * Get POS sales statistics
     */
    public function statistics(Request $request)
    {
        $branchId = Auth::user()->branch_id;
        $date = $request->get('date', today());

        $stats = [
            'total_sales' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->count(),
            'total_amount' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->sum('total_amount'),
            'cash_amount' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->sum('cash_amount'),
            'card_amount' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->sum('card_amount'),
            'mobile_money_amount' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->sum('mobile_money_amount'),
            'vat_amount' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->sum('vat_amount'),
            'discount_amount' => PosSale::where('branch_id', $branchId)
                ->whereDate('sale_date', $date)
                ->sum('discount_amount'),
        ];

        return response()->json($stats);
    }

    /**
     * Void/Cancel POS sale
     */
    public function void($encodedId)
    {
        $posSaleId = Hashids::decode($encodedId)[0] ?? null;
        
        if (!$posSaleId) {
            return response()->json(['error' => 'Invalid POS sale ID'], 404);
        }

        $posSale = PosSale::findOrFail($posSaleId);

        // Check if sale can be voided (within time limit, not already voided, etc.)
        // Admins and users with 'edit all pos sales' permission can bypass this restriction
        $canBypassRestriction = auth()->user()->hasRole('admin') || 
                               auth()->user()->can('edit all pos sales') ||
                               auth()->user()->can('bypass pos time restrictions');
        
        if (!$canBypassRestriction) {
            // Get configurable time limit from system settings (default 24 hours)
            // Set to 0 to disable the restriction entirely
            $editTimeLimitHours = SystemSetting::getValue('pos_edit_time_limit_hours', 24);
            
            if ($editTimeLimitHours > 0) {
                $saleDate = $posSale->sale_date ?? $posSale->created_at;
                if ($saleDate->diffInHours(now()) > $editTimeLimitHours) {
                    return response()->json([
                        'error' => "Sale cannot be voided after {$editTimeLimitHours} hours from the sale date. Please contact an administrator if you need to void this sale."
                    ], 422);
                }
            }
        }

        DB::beginTransaction();

        try {
            // Restore cost layers before deleting movements (reverse the cost consumption)
            $costService = new \App\Services\InventoryCostService();
            $oldMovements = Movement::where('reference_type', 'pos_sale')
                ->where('reference_id', $posSale->id)
                ->get();
            
            foreach ($oldMovements as $oldMovement) {
                // Restore the cost layers that were consumed for this movement
                $costService->restoreInventoryCostLayers(
                    $oldMovement->item_id,
                    $oldMovement->quantity,
                    $oldMovement->unit_cost,
                    'POS Sale Void: ' . $posSale->pos_number
                );
            }

            // Delete inventory movements for this POS sale (movement-based stock)
            // Since stock is calculated from movements, deleting the "sold" movements automatically restores stock
            // No need to create reversal movements - just delete the original movements like cash sales do
            Movement::where('reference_type', 'pos_sale')
                ->where('reference_id', $posSale->id)
                ->delete();

            // Delete GL transactions
            $posSale->glTransactions()->delete();

            // Delete the POS sale
            $posSale->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'POS sale voided successfully!'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Failed to void POS sale: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * Shared inventory payload for POS screens (bulk stock + prices, no per-item queries in views).
     */
    private function preparePosInventoryContext(?int $locationId): array
    {
        $picker = $this->emptySalesItemPickerContext();
        $inventoryItems = $picker['inventoryItems'];
        $itemSearchUrl = $picker['itemSearchUrl'];

        return [
            'inventoryItems' => $inventoryItems,
            'stockMap' => [],
            'expiryMap' => [],
            'itemOptionsForSelect' => collect(),
            'itemSearchUrl' => $itemSearchUrl,
        ];
    }
}
