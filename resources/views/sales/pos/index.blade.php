@extends('layouts.main')

@section('title', 'Point of Sale')

@push('head-meta')
<meta http-equiv="Permissions-Policy" content="camera=(self), microphone=(), geolocation=()">
@endpush

@push('styles')
<!-- SweetAlert2 CSS -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
<style>
.product-card {
    transition: all 0.3s ease;
    border: 2px solid transparent;
}

.product-card:hover {
    border-color: #007bff;
    transform: translateY(-2px);
    box-shadow: 0 4px 8px rgba(0,0,0,0.1);
}

.product-card-clickable {
    cursor: pointer;
}

.product-card-disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

.product-card-disabled:hover {
    border-color: transparent;
    transform: none;
    box-shadow: none;
}

.cart-item {
    transition: all 0.3s ease;
}

.cart-item:hover {
    background-color: #f8f9fa;
}

.card {
    border-radius: 10px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.btn {
    border-radius: 8px;
}

.form-control, .form-select {
    border-radius: 8px;
}

/* Custom scrollbar for products container */
.products-scroll-container::-webkit-scrollbar {
    width: 8px;
}

.products-scroll-container::-webkit-scrollbar-track {
    background: #f1f1f1;
    border-radius: 4px;
}

.products-scroll-container::-webkit-scrollbar-thumb {
    background: #c1c1c1;
    border-radius: 4px;
}

.products-scroll-container::-webkit-scrollbar-thumb:hover {
    background: #a8a8a8;
}

/* Firefox scrollbar */
.products-scroll-container {
    scrollbar-width: thin;
    scrollbar-color: #c1c1c1 #f1f1f1;
}

/* Custom scrollbar for customer modal */
.customer-scroll-container::-webkit-scrollbar {
    width: 8px;
}

.customer-scroll-container::-webkit-scrollbar-track {
    background: #f1f1f1;
    border-radius: 4px;
}

.customer-scroll-container::-webkit-scrollbar-thumb {
    background: #c1c1c1;
    border-radius: 4px;
}

.customer-scroll-container::-webkit-scrollbar-thumb:hover {
    background: #a8a8a8;
}

/* Firefox scrollbar for customer modal */
.customer-scroll-container {
    scrollbar-width: thin;
    scrollbar-color: #c1c1c1 #f1f1f1;
}

/* Customer item hover effect */
.customer-item:hover {
    background-color: #f8f9fa;
    border-radius: 4px;
}

/* QR Scanner Styles */
#qr-reader {
    border: 2px solid #dee2e6;
    border-radius: 8px;
    overflow: hidden;
}

#qr-reader video {
    width: 100%;
    height: auto;
}

#qr-reader__dashboard {
    padding: 10px;
    background-color: #f8f9fa;
}

/* POS responsive layout: avoid squeezed product cards beside sidebar */
.pos-products-header {
    flex-wrap: wrap;
    gap: 0.5rem;
}

.pos-products-toolbar {
    flex: 1 1 100%;
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    align-items: center;
    justify-content: flex-end;
}

.pos-products-toolbar .input-group,
.pos-products-toolbar .form-control,
.pos-products-toolbar .form-select {
    width: auto;
    min-width: 0;
    flex: 1 1 140px;
    max-width: 100%;
}

.pos-products-toolbar #btnScanQR {
    flex: 0 0 auto;
}

#productGrid.pos-product-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
    gap: 0.75rem;
}

#productGrid.pos-product-grid > .product-item {
    width: 100%;
    max-width: 100%;
    padding: 0;
    margin: 0;
}

#productGrid.pos-product-grid .product-card h6 {
    overflow-wrap: anywhere;
    word-break: normal;
}

@media (min-width: 1400px) {
    #productGrid.pos-product-grid {
        grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    }
}

@media (max-width: 1199.98px) {
    .pos-layout-row > [class*="col-"] {
        flex: 0 0 100%;
        max-width: 100%;
    }

    .pos-cart-column {
        margin-top: 1rem;
    }
}
</style>
@endpush

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Sales', 'url' => route('sales.index'), 'icon' => 'bx bx-store'],
            ['label' => 'Point of Sale', 'url' => '#', 'icon' => 'bx bx-cart']
        ]" />

        <div class="row mb-3">
            <div class="col-12">
                <div class="page-title-box d-flex align-items-center justify-content-between">
                    <h4 class="mb-0">Point of Sale</h4>
                    <div class="d-flex align-items-center gap-3">
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="posAutoPrintToggle"
                                   {{ ($posAutoPrintReceipt ?? true) ? 'checked' : '' }}>
                            <label class="form-check-label" for="posAutoPrintToggle">Auto-print receipt</label>
                        </div>
                        <a href="{{ route('sales.pos.list') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bx bx-list-ul me-1"></i> POS Sales List
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="row pos-layout-row">
            <!-- Product Grid -->
            <div class="col-12 col-xl-7">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center pos-products-header">
                        <h5 class="mb-0">Products</h5>
                        <div class="pos-products-toolbar">
                            <div class="position-relative">
                                <button type="button" class="btn btn-sm btn-primary" id="btnScanQR" title="Scan QR Code with Camera">
                                    <i class="bx bx-qr-scan me-1"></i> Scan QR
                                </button>
                                <input type="text" id="qrScannerInput" class="form-control form-control-sm d-none" placeholder="Or type/paste QR data..." style="width: 200px;" autocomplete="off">
                            </div>
                            @if(inventory_barcode_enabled())
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-white"><i class="bx bx-barcode"></i></span>
                                <input type="text" id="barcodeScannerInput" class="form-control" placeholder="Scan item code..." autocomplete="off" autofocus>
                            </div>
                            @endif
                            <input type="text" id="searchInput" class="form-control form-control-sm" placeholder="Search products..." @if(!inventory_barcode_enabled()) autofocus @endif>
                            <select id="categoryFilter" class="form-control form-control-sm">
                                <option value="">All Categories</option>
                                @foreach($categories as $category)
                                    <option value="{{ $category->name }}">{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="products-scroll-container" style="height: 500px; overflow-y: auto; border: 1px solid #e9ecef; border-radius: 8px; padding: 15px;">
                            <div class="pos-product-grid" id="productGrid">
                                <div class="text-center text-muted py-5 w-100" id="posProductsLoading">
                                    <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                                    Loading products…
                                </div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-2" id="posProductsPager" style="display:none !important;">
                                <small class="text-muted" id="posProductsMeta"></small>
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-outline-secondary" id="posProductsPrev" disabled>Prev</button>
                                    <button type="button" class="btn btn-outline-secondary" id="posProductsNext" disabled>Next</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Cart -->
            <div class="col-12 col-xl-5 pos-cart-column">
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">Cart</h5>
                    </div>
                    <div class="card-body">
                        <!-- Date Field -->
                        <div class="mb-3">
                            <label for="saleDate" class="form-label">Sale Date</label>
                            <input type="datetime-local" class="form-control" id="saleDate" value="{{ now()->format('Y-m-d\TH:i') }}">
                        </div>

                        <!-- Currency Fields -->
                        <div class="row mb-3">
                            <div class="col-md-6">
                                @php
                                    $functionalCurrency = \App\Models\SystemSetting::getValue('functional_currency', auth()->user()->company->functional_currency ?? 'TZS');
                                    $currencies = \App\Models\Currency::where('company_id', auth()->user()->company_id)
                                        ->where('is_active', true)
                                        ->orderBy('currency_code')
                                        ->get();
                                    
                                    // Fallback to API currencies if database is empty
                                    if ($currencies->isEmpty()) {
                                        $supportedCurrencies = app(\App\Services\ExchangeRateService::class)->getSupportedCurrencies();
                                        $currencies = collect($supportedCurrencies)->map(function($name, $code) {
                                            return (object)['currency_code' => $code, 'currency_name' => $name];
                                        });
                                    }
                                @endphp
                                <label for="currency" class="form-label">Currency</label>
                                <select class="form-select select2-single" id="currency">
                                    @foreach($currencies as $currency)
                                        <option value="{{ $currency->currency_code }}" 
                                                {{ $functionalCurrency == $currency->currency_code ? 'selected' : '' }}>
                                            {{ $currency->currency_name ?? $currency->currency_code }} ({{ $currency->currency_code }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="exchange_rate" class="form-label">Exchange Rate</label>
                                <div class="input-group">
                                    <input type="number" class="form-control" id="exchange_rate" value="1.000000" step="0.000001" min="0.000001" placeholder="1.000000">
                                    <button type="button" class="btn btn-outline-secondary" id="fetch-rate-btn">
                                        <i class="bx bx-refresh"></i>
                                    </button>
                                </div>
                                <small class="text-muted">Rate relative to functional currency</small>
                                <div id="rate-info" class="mt-1" style="display: none;">
                                    <small class="text-info">
                                        <i class="bx bx-info-circle"></i>
                                        <span id="rate-source">Rate fetched from API</span>
                                    </small>
                                </div>
                            </div>
                        </div>

                        <!-- Customer Selection -->
                        <div class="mb-3">
                            <label class="form-label">Customer</label>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-outline-primary btn-sm" onclick="selectCustomer(0, 'Walk-in Customer')">
                                    Walk-in Customer
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="showCustomerModal()">
                                    Select Customer
                                </button>
                            </div>
                            <div class="mt-2">
                                <div class="alert alert-info py-2" id="selectedCustomerDisplay">
                                    <small><strong>Selected:</strong> <span id="selectedCustomerText">Walk-in Customer</span></small>
                                </div>
                            </div>
                            <input type="hidden" id="selectedCustomerId" value="0">
                            <input type="hidden" id="selectedCustomerName" value="Walk-in Customer">
                        </div>

                        <!-- Cart Items -->
                        <div class="cart-items mb-3" id="cartItems">
                            <div class="text-muted text-center py-3">No items in cart</div>
                        </div>

                        <!-- Cart Totals -->
                        <div class="cart-totals mb-3">
                            <div class="d-flex justify-content-between">
                                <span>Subtotal:</span>
                                <span id="subtotal">0</span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span id="vatLabel">VAT:</span>
                                <span id="vatAmount">0</span>
                            </div>
                            
                            <!-- Cart Level Discount -->
                            <div class="mb-3">
                                <label for="cartDiscountType" class="form-label">Discount</label>
                                <div class="d-flex gap-2 mb-2">
                                    <select class="form-control form-control-sm" id="cartDiscountType" onchange="toggleCartDiscount()" style="width: 120px;">
                                        <option value="none">No Discount</option>
                                        <option value="percentage">Percentage</option>
                                        <option value="fixed">Fixed Amount</option>
                                    </select>
                                    <input type="number" class="form-control form-control-sm" id="cartDiscountRate" min="0" step="0.01" value="0" onchange="updateCartTotals()" style="width: 100px;" placeholder="Rate">
                                </div>
                            </div>
                            
                            <div class="d-flex justify-content-between">
                                <span>Discount:</span>
                                <span id="discountAmount">0</span>
                            </div>
                            <hr>
                            <div class="d-flex justify-content-between fw-bold">
                                <span>Total:</span>
                                <span id="totalAmount">0</span>
                            </div>
                        </div>

                        <!-- Payment Section -->
                        <div class="payment-section">
                            <h6>Payment</h6>
                            
                            <!-- Paid From -->
                            <div class="mb-3">
                                <label for="paymentMethod" class="form-label">Paid From <span class="text-danger">*</span></label>
                                <select class="form-select" id="paymentMethod" required>
                                    @foreach($bankAccounts as $bank)
                                        <option value="{{ $bank->id }}" data-account-id="{{ $bank->id }}">{{ $bank->name }}</option>
                                    @endforeach
                                </select>
                                <input type="hidden" id="bankAccountId" name="bank_account_id">
                            </div>

                            <!-- Amount -->
                            <div class="mb-3">
                                <label for="amountPaid" class="form-label">Amount Paid (TZS) <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" id="amountPaid" name="bank_amount" step="0.01" required>
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" id="roundToHundreds" onchange="updateAmountPaid()">
                                    <label class="form-check-label" for="roundToHundreds">
                                        Round to nearest hundred
                                    </label>
                                </div>
                            </div>

                            <!-- Notes -->
                            <div class="mb-3">
                                <label for="notes" class="form-label">Notes</label>
                                <textarea class="form-control" id="notes" rows="2"></textarea>
                            </div>

                            <!-- Action Buttons -->
                            <div class="d-grid gap-2">
                                <button type="button" class="btn btn-success" onclick="processSale()">
                                    <i class="bx bx-check"></i> Complete Sale
                                </button>
                                <button type="button" class="btn btn-outline-secondary" onclick="clearCart()">
                                    <i class="bx bx-refresh"></i> Clear Cart
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- QR Scanner Modal -->
<div class="modal fade" id="qrScannerModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bx bx-qr-scan me-2"></i>Scan QR Code
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" id="closeQrScanner"></button>
            </div>
            <div class="modal-body text-center">
                <div id="qr-reader" style="width: 100%; max-width: 500px; margin: 0 auto; min-height: 300px;"></div>
                <div id="qr-reader-results" class="mt-3"></div>
                <div id="camera-error-message" class="alert alert-warning d-none" role="alert">
                    <i class="bx bx-error-circle me-2"></i>
                    <div>
                        <strong>Camera not available.</strong>
                        <p class="mb-2 small">Camera access was denied or not available. Please:</p>
                        <ul class="small mb-2">
                            <li>Check browser permissions (click the lock icon in address bar)</li>
                            <li>Ensure you're using HTTPS or localhost</li>
                            <li>Refresh the page after granting permissions</li>
                        </ul>
                        <button type="button" class="btn btn-sm btn-primary" id="requestCameraPermission">
                            <i class="bx bx-camera me-1"></i> Request Camera Permission
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" id="stopQrScanner">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Item Modal -->
<div class="modal fade" id="itemModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add Item to Cart</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Item Name</label>
                    <input type="text" class="form-control" id="modalItemName" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label">Available Stock</label>
                    <input type="text" class="form-control" id="modalAvailableStock" readonly>
                </div>
                <div class="mb-3">
                    <label for="modalQuantity" class="form-label">Quantity</label>
                    <input type="number" class="form-control" id="modalQuantity" min="0.01" step="0.01" value="1" max="999999" oninput="validateQuantity()" onchange="validateQuantity()">
                    <small class="text-muted">Maximum available: <span id="maxQuantity">0</span> units</small>
                </div>
                <div class="mb-3">
                    <label for="modalUnitPrice" class="form-label">Unit Price (TZS)</label>
                    <input type="number" class="form-control" id="modalUnitPrice" min="0" step="100" oninput="updateVatCalculation()" onchange="updateVatCalculation()">
                </div>
                <div class="mb-3" id="modalPriceTierRow" style="display: none;">
                    <label for="modal_price_tier_pos" class="form-label">Price type</label>
                    <select class="form-control" id="modal_price_tier_pos">
                        <option value="retail">Retail</option>
                        <option value="wholesale">Wholesale</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="modalVatType" class="form-label">VAT Type</label>
                    <select class="form-control" id="modalVatType" onchange="updateVatCalculation()">
                        <option value="no_vat" selected>No VAT</option>
                        <option value="inclusive">Inclusive</option>
                        <option value="exclusive">Exclusive</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="modalVatRate" class="form-label">VAT Rate (%)</label>
                    <input type="number" class="form-control" id="modalVatRate" min="0" max="100" step="0.01" value="0" onchange="updateVatCalculation()">
                </div>
                <div class="mb-3">
                    <label class="form-label">Line Total</label>
                    <input type="text" class="form-control" id="modalLineTotal" readonly>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="addItemToCart()" data-processing-text="Adding...">Add to Cart</button>
            </div>
        </div>
    </div>
</div>

<!-- Customer Selection Modal -->
<div class="modal fade" id="customerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Select Customer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <input type="text" class="form-control" id="customerSearch" placeholder="Search customers...">
                </div>
                <div class="customer-scroll-container" style="height: 400px; overflow-y: auto; border: 1px solid #e9ecef; border-radius: 8px; padding: 10px;">
                    <div id="customerList">
                        <!-- Customer list will be loaded here -->
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<!-- SweetAlert2 JS -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<!-- HTML5 QR Code Scanner -->
<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script nonce="{{ $cspNonce ?? '' }}">
let cart = [];
let currentItem = null;
let posAutoPrintReceipt = @json((bool) ($posAutoPrintReceipt ?? true));
const posAutoPrintUpdateUrl = @json(route('sales.pos.auto-print'));
const posFindByCodeUrl = @json(route('sales.pos.products.by-code'));
const posScanVatType = @json($defaultVatType ?? 'no_vat');
const posScanVatRate = {{ $defaultVatRate ?? 0 }};
const posBarcodeEnabled = @json(inventory_barcode_enabled());

let barcodeScanBusy = false;
let hidScanBuffer = '';
let hidScanLastKeyAt = 0;
const HID_SCAN_INTERKEY_MS = 50;
const HID_SCAN_MIN_LENGTH = 3;

document.getElementById('posAutoPrintToggle')?.addEventListener('change', function() {
    const enabled = this.checked;
    posAutoPrintReceipt = enabled;
    fetch(posAutoPrintUpdateUrl, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify({ enabled })
    }).catch(() => {});
});

function focusBarcodeScannerInput() {
    const input = document.getElementById('barcodeScannerInput');
    if (!input) {
        return;
    }
    input.value = '';
    input.focus();
}

function isPosScanTypingTarget(el) {
    if (!el) {
        return false;
    }
    const id = el.id || '';
    const typingIds = [
        'amountPaid', 'notes', 'bankAccountId', 'currency', 'exchange_rate',
        'cartDiscountType', 'cartDiscountRate', 'customerSearch', 'saleDate',
        'modalQuantity', 'modalUnitPrice', 'modalVatType', 'modalVatRate',
        'modal_price_tier_pos', 'searchInput', 'billCustomerName'
    ];
    if (typingIds.includes(id)) {
        return true;
    }
    const tag = (el.tagName || '').toLowerCase();
    if (tag === 'textarea' || tag === 'select') {
        return true;
    }
    return false;
}

function addScannedProductToCart(product) {
    if (!product) {
        return false;
    }

    const itemType = product.item_type || 'product';
    const trackStock = product.track_stock !== false && itemType !== 'service';
    const stock = parseFloat(product.current_stock) || 0;

    if (product.is_out_of_stock || (trackStock && stock <= 0)) {
        Swal.fire({
            icon: 'error',
            title: 'Out of Stock',
            text: (product.name || 'This item') + ' is out of stock.',
            timer: 2000,
            showConfirmButton: false
        });
        return false;
    }

    const saleCurrency = getCurrentSaleCurrency();
    const exchangeRate = getCurrentExchangeRate();
    const retailBase = parseFloat(product.unit_price) || 0;
    const convertedPrice = convertItemPrice(retailBase, saleCurrency, exchangeRate);
    const vatType = product.vat_type || posScanVatType || 'no_vat';
    const vatRate = parseFloat(product.vat_rate ?? posScanVatRate) || 0;
    const wholesaleBase = product.has_wholesale ? (parseFloat(product.wholesale_unit_price) || 0) : 0;

    const existingIndex = cart.findIndex(
        (item) => item.id === product.id && (item.price_tier || 'retail') === 'retail'
    );

    if (existingIndex >= 0) {
        const newQuantity = cart[existingIndex].quantity + 1;
        if (trackStock && newQuantity > stock) {
            Swal.fire({
                icon: 'error',
                title: 'Insufficient Stock',
                text: `Available stock: ${stock} units`,
                timer: 2000,
                showConfirmButton: false
            });
            return false;
        }
        cart[existingIndex].quantity = newQuantity;
        cart[existingIndex].stock = stock;
    } else {
        cart.push({
            id: product.id,
            name: product.name,
            quantity: 1,
            unit_price: convertedPrice,
            originalPrice: retailBase,
            originalWholesalePrice: wholesaleBase,
            price_tier: 'retail',
            vat_type: vatType,
            vat_rate: vatRate,
            stock: stock,
            itemType: itemType,
            trackStock: trackStock
        });
    }

    updateCartDisplay();
    Swal.fire({
        icon: 'success',
        title: 'Added to Cart',
        text: product.name,
        timer: 900,
        showConfirmButton: false
    });
    return true;
}

async function lookupAndAddByCode(code) {
    const params = new URLSearchParams({ code });
    const response = await fetch(`${posFindByCodeUrl}?${params.toString()}`, {
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }
    });

    if (!response.ok) {
        return false;
    }

    const data = await response.json();
    return addScannedProductToCart(data.product);
}

async function handleBarcodeScan(rawCode) {
    const code = String(rawCode || '').trim();
    if (!code || barcodeScanBusy) {
        return;
    }

    barcodeScanBusy = true;
    try {
        if (code.startsWith('{')) {
            processQRCodeData(code);
            return;
        }

        const found = await lookupAndAddByCode(code);
        if (!found) {
            Swal.fire({
                icon: 'error',
                title: 'Item Not Found',
                text: 'No item found with code: ' + code,
                timer: 2200,
                showConfirmButton: false
            });
        }
    } catch (err) {
        console.error('Barcode scan failed:', err);
        Swal.fire({
            icon: 'error',
            title: 'Scan Failed',
            text: 'Could not look up this barcode. Please try again.',
            timer: 2200,
            showConfirmButton: false
        });
    } finally {
        barcodeScanBusy = false;
        hidScanBuffer = '';
        focusBarcodeScannerInput();
    }
}

document.addEventListener('keydown', function(e) {
    if (!posBarcodeEnabled) {
        return;
    }
    const target = e.target;
    const isBarcodeField = target && target.id === 'barcodeScannerInput';
    const now = Date.now();
    const gap = now - hidScanLastKeyAt;
    hidScanLastKeyAt = now;

    if (e.key === 'Enter') {
        if (isBarcodeField) {
            e.preventDefault();
            const typed = (target.value || hidScanBuffer).trim();
            hidScanBuffer = '';
            if (typed) {
                handleBarcodeScan(typed);
            }
            return;
        }

        if (hidScanBuffer.length >= HID_SCAN_MIN_LENGTH && gap <= HID_SCAN_INTERKEY_MS) {
            e.preventDefault();
            const scanned = hidScanBuffer;
            hidScanBuffer = '';
            handleBarcodeScan(scanned);
        } else {
            hidScanBuffer = '';
        }
        return;
    }

    if (e.key.length !== 1 || e.ctrlKey || e.altKey || e.metaKey) {
        if (e.key !== 'Shift') {
            hidScanBuffer = '';
        }
        return;
    }

    if (isBarcodeField) {
        return;
    }

    if (isPosScanTypingTarget(target) && gap > HID_SCAN_INTERKEY_MS) {
        hidScanBuffer = '';
        return;
    }

    if (gap > HID_SCAN_INTERKEY_MS) {
        hidScanBuffer = e.key;
    } else {
        hidScanBuffer += e.key;
        if (hidScanBuffer.length >= HID_SCAN_MIN_LENGTH && isPosScanTypingTarget(target)) {
            e.preventDefault();
        }
    }
}, true);

// Initialize
document.addEventListener('DOMContentLoaded', function() {
    updateCartDisplay();
    focusBarcodeScannerInput();
    
    // Initialize Select2 for currency dropdown
    if (typeof jQuery !== 'undefined' && typeof jQuery.fn.select2 !== 'undefined') {
        jQuery('#currency').select2({
            theme: 'bootstrap-5',
            width: '100%'
        });
    }
});

// Global variables for filtering
const posProductsUrl = @json($posProductsUrl ?? route('sales.pos.products'));
const posDefaultVatType = @json($defaultVatType ?? 'no_vat');
const posDefaultVatRate = @json($defaultVatRate ?? 0);
let posProductsPage = 1;
let posProductsLastPage = 1;
let posProductsSearchTimer = null;

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

const posProductsById = new Map();

function renderPosProducts(products) {
    const grid = document.getElementById('productGrid');
    if (!grid) return;
    posProductsById.clear();
    if (!products.length) {
        grid.innerHTML = '<div class="text-center text-muted py-5 w-100">No products found</div>';
        return;
    }
    grid.innerHTML = products.map((p) => {
        posProductsById.set(String(p.id), p);
        const out = !!p.out_of_stock;
        const cardClass = out ? 'product-card-disabled' : 'product-card-clickable';
        let stockHtml = '';
        if (p.item_type === 'service' || !p.track_stock) {
            stockHtml = '<small class="text-muted" style="font-size: 0.65rem;">Service</small>';
        } else if (out) {
            stockHtml = '<small class="text-danger fw-semibold" style="font-size: 0.65rem;">Out of stock</small>';
        } else {
            stockHtml = `<small class="text-muted" style="font-size: 0.65rem;">Stock: ${Number(p.stock)}</small>`;
        }
        const expiryHtml = p.expiry
            ? `<div class="mt-1"><span class="badge bg-info" style="font-size: 0.65rem;"><i class="bx bx-calendar me-1"></i>${escapeHtml(p.expiry)}</span></div>`
            : '';
        const catHtml = p.category
            ? `<div class="mt-1"><small class="text-muted" style="font-size: 0.65rem;">${escapeHtml(p.category)}</small></div>`
            : '';
        return `<div class="product-item" data-id="${p.id}" data-name="${escapeHtml(String(p.name).toLowerCase())}" data-code="${escapeHtml(String(p.code).toLowerCase())}" data-barcode="${escapeHtml(String(p.barcode || '').toLowerCase())}" data-category="${escapeHtml(String(p.category || ''))}">
            <div class="card h-100 product-card ${cardClass}">
                <div class="card-body text-center p-2">
                    <div class="mb-1"><i class="bx bx-package fs-4 text-primary"></i></div>
                    <h6 class="mb-1" style="font-size: 0.8rem; line-height: 1.2;">${escapeHtml(p.name)}</h6>
                    <small class="text-muted" style="font-size: 0.7rem;">${escapeHtml(p.code)}</small>
                    <div class="mt-1"><span class="badge bg-success" style="font-size: 0.7rem;">${Number(p.unit_price).toLocaleString(undefined,{maximumFractionDigits:0})} TZS</span></div>
                    <div class="mt-1">${stockHtml}</div>
                    ${expiryHtml}${catHtml}
                </div>
            </div>
        </div>`;
    }).join('');
}

document.getElementById('productGrid')?.addEventListener('click', function(e) {
    const card = e.target.closest('.product-card-clickable');
    if (!card) return;
    const itemEl = card.closest('.product-item');
    const p = itemEl ? posProductsById.get(String(itemEl.dataset.id)) : null;
    if (!p || p.out_of_stock) return;
    showItemModal(
        p.id,
        p.name,
        Number(p.unit_price),
        Number(p.stock),
        posDefaultVatType,
        Number(posDefaultVatRate),
        p.item_type,
        !!p.track_stock,
        !!p.has_wholesale,
        Number(p.wholesale_unit_price || 0)
    );
});

function loadPosProducts(page = 1) {
    const grid = document.getElementById('productGrid');
    const pager = document.getElementById('posProductsPager');
    const meta = document.getElementById('posProductsMeta');
    const prev = document.getElementById('posProductsPrev');
    const next = document.getElementById('posProductsNext');
    const q = document.getElementById('searchInput')?.value || '';
    const category = document.getElementById('categoryFilter')?.value || '';
    if (grid) {
        grid.innerHTML = '<div class="text-center text-muted py-4 w-100"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Loading…</div>';
    }
    const url = new URL(posProductsUrl, window.location.origin);
    url.searchParams.set('page', String(page));
    url.searchParams.set('per_page', '48');
    if (q) url.searchParams.set('q', q);
    if (category) url.searchParams.set('category', category);

    fetch(url.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then((r) => r.ok ? r.json() : Promise.reject(r))
        .then((data) => {
            posProductsPage = data.page || 1;
            posProductsLastPage = data.last_page || 1;
            renderPosProducts(data.products || []);
            if (pager) {
                pager.style.setProperty('display', 'flex', 'important');
            }
            if (meta) {
                meta.textContent = `Page ${posProductsPage} of ${posProductsLastPage} · ${Number(data.total || 0).toLocaleString()} products`;
            }
            if (prev) prev.disabled = posProductsPage <= 1;
            if (next) next.disabled = posProductsPage >= posProductsLastPage;
        })
        .catch(() => {
            if (grid) grid.innerHTML = '<div class="text-center text-danger py-4 w-100">Failed to load products</div>';
        });
}

document.addEventListener('DOMContentLoaded', function() {
    loadPosProducts(1);
    document.getElementById('posProductsPrev')?.addEventListener('click', () => {
        if (posProductsPage > 1) loadPosProducts(posProductsPage - 1);
    });
    document.getElementById('posProductsNext')?.addEventListener('click', () => {
        if (posProductsPage < posProductsLastPage) loadPosProducts(posProductsPage + 1);
    });
});

document.getElementById('searchInput').addEventListener('input', function() {
    clearTimeout(posProductsSearchTimer);
    posProductsSearchTimer = setTimeout(() => loadPosProducts(1), 250);
});

document.getElementById('categoryFilter').addEventListener('change', function() {
    loadPosProducts(1);
});

// QR Code Scanner Variables
let qrScanTimeout;
let html5QrcodeScanner = null;
let isScanning = false;
let qrLibraryLoaded = false;

// Check if QR library is loaded
function checkQRLibrary() {
    if (typeof Html5Qrcode !== 'undefined') {
        qrLibraryLoaded = true;
        return true;
    }
    return false;
}

// Try to load QR library if not already loaded
function ensureQRLibrary() {
    if (checkQRLibrary()) {
        return Promise.resolve();
    }
    
    return new Promise((resolve, reject) => {
        // Try loading from alternative CDN
        const script = document.createElement('script');
        script.src = 'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js';
        script.onload = () => {
            if (checkQRLibrary()) {
                resolve();
            } else {
                reject(new Error('Library loaded but Html5Qrcode not defined'));
            }
        };
        script.onerror = () => reject(new Error('Failed to load QR library'));
        document.head.appendChild(script);
    });
}

// Process scanned QR code data
function processQRCodeData(qrData) {
    try {
        // Try to parse as JSON
        const data = JSON.parse(qrData);
        
        // Check if it's an inventory item QR code
        if (data.t === 'inventory_item' && data.id) {
            // Extract data from QR code
            const itemId = data.id;
            const itemName = data.n || 'Unknown Item';
            const unitPrice = parseFloat(data.p) || 0;
            const stock = parseFloat(data.s) || 0;
            const vatType = data.vt || 'no_vat';
            const vatRate = parseFloat(data.vr) || 18.00;
            const itemType = data.it || 'product';
            const trackStock = data.ts === true || data.ts === 'true' || data.ts === 1;
            
            // Close scanner modal
            const scannerModal = bootstrap.Modal.getInstance(document.getElementById('qrScannerModal'));
            if (scannerModal) {
                scannerModal.hide();
            }
            
            addScannedProductToCart({
                id: itemId,
                name: itemName,
                unit_price: unitPrice,
                current_stock: stock,
                vat_type: vatType,
                vat_rate: vatRate,
                item_type: itemType,
                track_stock: trackStock,
                has_wholesale: false,
                wholesale_unit_price: 0,
                is_out_of_stock: trackStock && itemType !== 'service' && stock <= 0
            });
            
            return true;
        } else {
            // Not a valid inventory item QR code
            Swal.fire({
                icon: 'warning',
                title: 'Invalid QR Code',
                text: 'This QR code is not for an inventory item.',
                timer: 2000,
                showConfirmButton: false
            });
            return false;
        }
    } catch (e) {
        // Not valid JSON — treat as item code / barcode from handheld scanner
        lookupAndAddByCode(qrData).then((found) => {
            if (found) {
                const scannerModal = bootstrap.Modal.getInstance(document.getElementById('qrScannerModal'));
                if (scannerModal) {
                    scannerModal.hide();
                }
                return;
            }

            Swal.fire({
                icon: 'error',
                title: 'Item Not Found',
                text: 'No item found with this code.',
                timer: 2000,
                showConfirmButton: false
            });
        });
        return false;
    }
}

// QR Code Scanner Button Click
document.getElementById('btnScanQR').addEventListener('click', function() {
    const scannerModal = new bootstrap.Modal(document.getElementById('qrScannerModal'));
    scannerModal.show();
});

// Initialize QR Scanner when modal opens
document.getElementById('qrScannerModal').addEventListener('shown.bs.modal', function() {
    if (!isScanning) {
        // Check if library is loaded
        if (!checkQRLibrary()) {
            // Show loading message
            const qrReader = document.getElementById('qr-reader');
            if (qrReader) {
                qrReader.innerHTML = '<div class="text-center p-4"><i class="bx bx-loader-alt bx-spin fs-1 text-primary"></i><p class="mt-2">Loading QR scanner...</p></div>';
            }
            
            // Try to load library
            ensureQRLibrary()
                .then(() => {
                    startQRScanner();
                })
                .catch((err) => {
                    console.error('Failed to load QR library:', err);
                    showCameraError('QR Scanner library failed to load. Please use manual input below.');
                });
        } else {
            startQRScanner();
        }
    }
});

// Stop QR Scanner when modal closes
document.getElementById('qrScannerModal').addEventListener('hidden.bs.modal', function() {
    stopQRScanner();
    focusBarcodeScannerInput();
});

const itemModalEl = document.getElementById('itemModal');
if (itemModalEl) {
    itemModalEl.addEventListener('hidden.bs.modal', function() {
        focusBarcodeScannerInput();
    });
}

// Start QR Scanner
function startQRScanner() {
    if (isScanning) return;
    
    const qrReader = document.getElementById('qr-reader');
    const errorMessage = document.getElementById('camera-error-message');
    if (!qrReader) return;
    
    // Check if Html5Qrcode library is loaded
    if (typeof Html5Qrcode === 'undefined') {
        showCameraError('QR Scanner library not loaded. Please refresh the page or use manual input.');
        console.error('Html5Qrcode library is not defined. Check if the script loaded correctly.');
        return;
    }
    
    qrReader.innerHTML = '<div class="text-center p-4"><i class="bx bx-loader-alt bx-spin fs-1 text-primary"></i><p class="mt-2">Initializing camera...</p></div>';
    errorMessage.classList.add('d-none');
    
    // Check if we're in a secure context (HTTPS or localhost)
    if (!window.isSecureContext) {
        showCameraError('Camera requires a secure connection (HTTPS). Please use HTTPS or localhost.');
        return;
    }
    
    // Check if camera is available
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        showCameraError('Camera API not supported in this browser.');
        return;
    }
    
    try {
        html5QrcodeScanner = new Html5Qrcode("qr-reader");
        
        // Try different camera configurations
        const cameraConfigs = [
            { facingMode: "environment" }, // Back camera (mobile)
            { facingMode: "user" }, // Front camera
            { deviceId: { exact: undefined } } // Any available camera
        ];
        
        let configIndex = 0;
        
        function tryNextConfig() {
            if (configIndex >= cameraConfigs.length) {
                // Check if it's a permission error
                const lastError = arguments[0]?.message || '';
                if (lastError.includes('Permission') || lastError.includes('NotAllowedError') || lastError.includes('NotReadableError')) {
                    showCameraError('Camera permission denied. Please grant camera access in your browser settings or use manual input.');
                } else {
                    showCameraError('No camera found or camera is in use. Please use manual input.');
                }
                return;
            }
            
            const config = cameraConfigs[configIndex];
            
            html5QrcodeScanner.start(
                config,
                {
                    fps: 10,
                    qrbox: { width: 250, height: 250 },
                    aspectRatio: 1.0
                },
                (decodedText, decodedResult) => {
                    // Successfully scanned
                    if (processQRCodeData(decodedText)) {
                        stopQRScanner();
                    }
                },
                (errorMessage) => {
                    // Error ignored for continuous scanning
                }
            ).then(() => {
                isScanning = true;
                errorMessage.classList.add('d-none');
            }).catch((err) => {
                console.error('Camera config failed:', config, err);
                const errorMsg = err.message || err.toString() || '';
                
                // If it's a permission error, show helpful message
                if (errorMsg.includes('Permission') || errorMsg.includes('NotAllowedError') || errorMsg.includes('NotReadableError')) {
                    showCameraError('Camera permission denied. Please grant camera access in your browser settings or use manual input.');
                    return; // Don't try other configs if permission is denied
                }
                
                configIndex++;
                tryNextConfig();
            });
        }
        
        tryNextConfig();
        
    } catch (err) {
        console.error('Error starting QR scanner:', err);
        showCameraError('Unable to access camera. Please check browser permissions or use manual input.');
    }
}

// Show camera error with fallback option
function showCameraError(message) {
    const qrReader = document.getElementById('qr-reader');
    const errorMessage = document.getElementById('camera-error-message');
    
    if (qrReader) {
        qrReader.innerHTML = '<div class="text-center p-4 text-muted"><i class="bx bx-camera-off fs-1"></i><p class="mt-2">' + message + '</p></div>';
    }
    
    if (errorMessage) {
        errorMessage.classList.remove('d-none');
    }
}

// Stop QR Scanner
function stopQRScanner() {
    if (html5QrcodeScanner && isScanning) {
        html5QrcodeScanner.stop().then(() => {
            isScanning = false;
            html5QrcodeScanner.clear();
        }).catch((err) => {
            console.error('Error stopping QR scanner:', err);
            isScanning = false;
        });
    }
}

// Manual QR Code Input (for barcode scanners that type into input)
document.getElementById('qrScannerInput').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        const qrData = this.value.trim();
        this.value = '';
        if (qrData) {
            handleBarcodeScan(qrData);
        }
    }
});
document.getElementById('qrScannerInput').addEventListener('input', function() {
    const qrData = this.value.trim();
    
    // Clear previous timeout
    if (qrScanTimeout) {
        clearTimeout(qrScanTimeout);
    }
    
    // Wait for complete scan (QR scanners usually input data quickly)
    qrScanTimeout = setTimeout(() => {
        if (!qrData) return;
        handleBarcodeScan(qrData);
        this.value = '';
    }, 300);
});

// Request camera permission explicitly
document.getElementById('requestCameraPermission').addEventListener('click', function() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        Swal.fire({
            icon: 'error',
            title: 'Not Supported',
            text: 'Camera API is not supported in this browser.',
            timer: 3000,
            showConfirmButton: false
        });
        return;
    }
    
    // Request permission
    navigator.mediaDevices.getUserMedia({ video: true })
        .then((stream) => {
            // Permission granted, stop the stream and restart scanner
            stream.getTracks().forEach(track => track.stop());
            Swal.fire({
                icon: 'success',
                title: 'Permission Granted',
                text: 'Camera permission granted. Restarting scanner...',
                timer: 2000,
                showConfirmButton: false
            }).then(() => {
                stopQRScanner();
                setTimeout(() => {
                    startQRScanner();
                }, 500);
            });
        })
        .catch((err) => {
            console.error('Permission request failed:', err);
            let errorMsg = 'Unable to access camera. ';
            if (err.name === 'NotAllowedError') {
                errorMsg += 'Please grant camera permission in your browser settings.';
            } else if (err.name === 'NotFoundError') {
                errorMsg += 'No camera found on this device.';
            } else {
                errorMsg += err.message || 'Unknown error.';
            }
            
            Swal.fire({
                icon: 'error',
                title: 'Camera Access Denied',
                text: errorMsg,
                footer: '<small>You can still use the manual input option below.</small>'
            });
        });
});

// Stop scanner when close button is clicked
document.getElementById('closeQrScanner').addEventListener('click', function() {
    stopQRScanner();
});

document.getElementById('stopQrScanner').addEventListener('click', function() {
    stopQRScanner();
});

// Focus QR scanner on page load for quick scanning
document.addEventListener('DOMContentLoaded', function() {
    // Optional: Auto-focus QR scanner (uncomment if desired)
    // document.getElementById('qrScannerInput').focus();
});

// Show item modal
function showItemModal(itemId, itemName, unitPrice, stock, vatType, vatRate, itemType = 'product', trackStock = true, hasWholesale = false, wholesaleUnitPrice = 0) {
    const retailBase = unitPrice;
    const wholesaleBase = hasWholesale ? parseFloat(wholesaleUnitPrice) || 0 : 0;
    const saleCurrency = getCurrentSaleCurrency();
    const exchangeRate = getCurrentExchangeRate();

    const tierRow = document.getElementById('modalPriceTierRow');
    const tierSelect = document.getElementById('modal_price_tier_pos');
    if (hasWholesale && wholesaleBase > 0) {
        tierRow.style.display = 'block';
        tierSelect.value = 'retail';
    } else {
        tierRow.style.display = 'none';
        tierSelect.value = 'retail';
    }

    const basePrice = (hasWholesale && tierSelect.value === 'wholesale' && wholesaleBase > 0) ? wholesaleBase : retailBase;
    const convertedPrice = convertItemPrice(basePrice, saleCurrency, exchangeRate);

    currentItem = {
        id: itemId,
        name: itemName,
        unitPrice: retailBase,
        originalPrice: retailBase,
        originalWholesalePrice: wholesaleBase,
        hasWholesale: !!(hasWholesale && wholesaleBase > 0),
        stock: stock,
        itemType: itemType,
        trackStock: trackStock
    };

    document.getElementById('modalItemName').value = itemName;
    
    // For service items or items that don't track stock, show "N/A" instead of stock
    if (itemType === 'service' || !trackStock) {
        document.getElementById('modalAvailableStock').value = 'N/A';
        document.getElementById('maxQuantity').textContent = 'N/A';
        document.getElementById('modalQuantity').value = 1;
        document.getElementById('modalQuantity').removeAttribute('max');
    } else {
        document.getElementById('modalAvailableStock').value = stock + ' units';
        document.getElementById('maxQuantity').textContent = stock + ' units';
        document.getElementById('modalQuantity').value = 1;
        document.getElementById('modalQuantity').max = stock;
    }
    document.getElementById('modalUnitPrice').value = convertedPrice.toFixed(2);
    document.getElementById('modalUnitPrice').setAttribute('data-original-price', basePrice);

    const syncPosModalPriceFromTier = () => {
        if (!currentItem) return;
        const t = document.getElementById('modal_price_tier_pos').value;
        const sc = getCurrentSaleCurrency();
        const er = getCurrentExchangeRate();
        const fcBase = (currentItem.hasWholesale && t === 'wholesale') ? currentItem.originalWholesalePrice : currentItem.originalPrice;
        const conv = convertItemPrice(fcBase, sc, er);
        document.getElementById('modalUnitPrice').value = conv.toFixed(2);
        document.getElementById('modalUnitPrice').setAttribute('data-original-price', fcBase);
        if (sc !== functionalCurrency && er !== 1) {
            document.getElementById('modalUnitPrice').setAttribute('title', `Converted from ${fcBase.toFixed(2)} ${functionalCurrency} at rate ${er}`);
        } else {
            document.getElementById('modalUnitPrice').removeAttribute('title');
        }
        updateVatCalculation();
    };
    document.getElementById('modal_price_tier_pos').onchange = syncPosModalPriceFromTier;
    document.getElementById('modalVatType').value = vatType;
    document.getElementById('modalVatRate').value = vatRate;
    
    // Add tooltip if converted
    if (saleCurrency !== functionalCurrency && exchangeRate !== 1) {
        document.getElementById('modalUnitPrice').setAttribute('title', `Converted from ${basePrice.toFixed(2)} ${functionalCurrency} at rate ${exchangeRate}`);
    } else {
        document.getElementById('modalUnitPrice').removeAttribute('title');
    }
    
    updateVatCalculation();
    
    new bootstrap.Modal(document.getElementById('itemModal')).show();
}

// Update VAT calculation
function updateVatCalculation() {
    const quantity = parseFloat(document.getElementById('modalQuantity').value) || 0;
    const unitPrice = parseFloat(document.getElementById('modalUnitPrice').value) || 0;
    const vatType = document.getElementById('modalVatType').value;
    const vatRate = parseFloat(document.getElementById('modalVatRate').value) || 0;
    
    const baseAmount = quantity * unitPrice;
    let vatAmount = 0;
    let lineTotal = baseAmount;
    
    if (vatType === 'inclusive') {
        vatAmount = baseAmount * (vatRate / (100 + vatRate));
    } else if (vatType === 'exclusive') {
        vatAmount = baseAmount * (vatRate / 100);
        lineTotal += vatAmount;
    }
    
    const saleCurrency = getCurrentSaleCurrency();
    document.getElementById('modalLineTotal').value = lineTotal.toFixed(2) + ' ' + saleCurrency;
    
    // Store original price if manually edited
    if (currentItem && !document.getElementById('modalUnitPrice').getAttribute('data-original-price')) {
        const basePrice = currentItem.originalPrice || currentItem.unitPrice;
        if (basePrice) {
            document.getElementById('modalUnitPrice').setAttribute('data-original-price', basePrice);
        }
    }
}

// Get functional currency
const functionalCurrency = '{{ \App\Models\SystemSetting::getValue("functional_currency", auth()->user()->company->functional_currency ?? "TZS") }}';

// Function to convert item price from functional currency to sale currency
function convertItemPrice(basePrice, saleCurrency, exchangeRate) {
    if (!basePrice || !saleCurrency || !exchangeRate) {
        return basePrice;
    }
    
    // If sale currency is functional currency, no conversion needed
    if (saleCurrency === functionalCurrency) {
        return parseFloat(basePrice);
    }
    
    // Convert: Price in FCY = Price in TZS / Exchange Rate
    // Example: 10,000 TZS / 2,500 = 4 USD
    const convertedPrice = parseFloat(basePrice) / parseFloat(exchangeRate);
    return parseFloat(convertedPrice.toFixed(2));
}

// Function to get current exchange rate
function getCurrentExchangeRate() {
    const rate = parseFloat(document.getElementById('exchange_rate').value) || 1.000000;
    return rate;
}

// Function to get current sale currency
function getCurrentSaleCurrency() {
    const currencySelect = document.getElementById('currency');
    if (typeof jQuery !== 'undefined' && currencySelect && jQuery(currencySelect).data('select2')) {
        return jQuery(currencySelect).val() || functionalCurrency;
    }
    return currencySelect ? currencySelect.value || functionalCurrency : functionalCurrency;
}

// Function to convert all cart item prices when currency/exchange rate changes
function convertAllCartPrices() {
    const saleCurrency = getCurrentSaleCurrency();
    const exchangeRate = getCurrentExchangeRate();
    
    // Convert prices in cart items (per retail vs wholesale)
    cart.forEach(item => {
        const tier = item.price_tier || 'retail';
        let fcBase = item.originalPrice;
        if (tier === 'wholesale' && item.originalWholesalePrice) {
            fcBase = item.originalWholesalePrice;
        }
        if (fcBase != null && fcBase !== '') {
            item.unit_price = convertItemPrice(parseFloat(fcBase), saleCurrency, exchangeRate);
        } else if (item.unitPrice) {
            item.originalPrice = item.unitPrice;
            fcBase = item.unitPrice;
            if (tier === 'wholesale' && item.originalWholesalePrice) {
                fcBase = item.originalWholesalePrice;
            }
            item.unit_price = convertItemPrice(parseFloat(fcBase), saleCurrency, exchangeRate);
        }
    });
    
    if (currentItem && document.getElementById('modalUnitPrice')) {
        const tierEl = document.getElementById('modal_price_tier_pos');
        const t = tierEl ? tierEl.value : 'retail';
        const fcBase = (currentItem.hasWholesale && t === 'wholesale')
            ? (currentItem.originalWholesalePrice || currentItem.originalPrice)
            : currentItem.originalPrice;
        if (fcBase > 0) {
            const convertedPrice = convertItemPrice(fcBase, saleCurrency, exchangeRate);
            document.getElementById('modalUnitPrice').value = convertedPrice.toFixed(2);
            document.getElementById('modalUnitPrice').setAttribute('data-original-price', fcBase);
            if (saleCurrency !== functionalCurrency && exchangeRate !== 1) {
                document.getElementById('modalUnitPrice').setAttribute('title', `Converted from ${fcBase.toFixed(2)} ${functionalCurrency} at rate ${exchangeRate}`);
            } else {
                document.getElementById('modalUnitPrice').removeAttribute('title');
            }
            updateVatCalculation();
        }
    }
    
    // Update cart display
    updateCartDisplay();
}

// Handle currency change
function handleCurrencyChange(selectedCurrency) {
    if (selectedCurrency && selectedCurrency !== functionalCurrency) {
        document.getElementById('exchange_rate').required = true;
        fetchExchangeRate(selectedCurrency);
    } else {
        document.getElementById('exchange_rate').required = false;
        document.getElementById('exchange_rate').value = '1.000000';
        document.getElementById('rate-info').style.display = 'none';
    }
    
    // Convert all cart item prices when currency changes
    convertAllCartPrices();
}

// Initialize currency change handlers
document.addEventListener('DOMContentLoaded', function() {
    const currencySelect = document.getElementById('currency');
    
    // Use Select2 event if available, otherwise use change event
    if (typeof jQuery !== 'undefined' && currencySelect) {
        jQuery(currencySelect).on('select2:select', function(e) {
            handleCurrencyChange(jQuery(this).val());
        }).on('change', function() {
            handleCurrencyChange(this.value);
        });
    } else {
        currencySelect.addEventListener('change', function() {
            handleCurrencyChange(this.value);
        });
    }
    
    // Handle exchange rate changes
    document.getElementById('exchange_rate').addEventListener('input', function() {
        const saleCurrency = getCurrentSaleCurrency();
        if (saleCurrency !== functionalCurrency) {
            convertAllCartPrices();
        }
    });
    
    document.getElementById('exchange_rate').addEventListener('change', function() {
        const saleCurrency = getCurrentSaleCurrency();
        if (saleCurrency !== functionalCurrency) {
            convertAllCartPrices();
        }
    });
    
    // Fetch exchange rate button
    const fetchBtn = document.getElementById('fetch-rate-btn');
    if (fetchBtn) {
        fetchBtn.addEventListener('click', function() {
            const currency = getCurrentSaleCurrency();
            fetchExchangeRate(currency);
        });
    }
});

// Function to fetch exchange rate from API
function fetchExchangeRate(currency) {
    if (!currency || currency === functionalCurrency) {
        document.getElementById('exchange_rate').value = '1.000000';
        return;
    }

    const btn = document.getElementById('fetch-rate-btn');
    const rateInput = document.getElementById('exchange_rate');
    const originalBtnHtml = btn.innerHTML;
    
    btn.disabled = true;
    btn.innerHTML = '<i class="bx bx-loader bx-spin"></i>';
    rateInput.disabled = true;
    
    fetch(`{{ route("accounting.fx-rates.get-rate") }}?from_currency=${currency}&to_currency=${functionalCurrency}&date=${new Date().toISOString().split('T')[0]}&rate_type=spot`)
        .then(response => response.json())
        .then(data => {
            if (data.success && data.rate) {
                const rate = parseFloat(data.rate);
                rateInput.value = rate.toFixed(6);
                document.getElementById('rate-source').textContent = `Rate fetched: 1 ${currency} = ${rate.toFixed(6)} ${functionalCurrency}`;
                document.getElementById('rate-info').style.display = 'block';
            }
        })
        .catch(error => {
            console.error('Failed to fetch exchange rate:', error);
            // Try fallback API
            fetch(`{{ route("api.exchange-rates.rate") }}?from=${currency}&to=${functionalCurrency}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.data && data.data.rate) {
                        const rate = parseFloat(data.data.rate);
                        rateInput.value = rate.toFixed(6);
                        document.getElementById('rate-source').textContent = `Rate fetched (fallback): 1 ${currency} = ${rate.toFixed(6)} ${functionalCurrency}`;
                        document.getElementById('rate-info').style.display = 'block';
                    }
                })
                .catch(err => {
                    console.error('Fallback API also failed:', err);
                });
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = originalBtnHtml;
            rateInput.disabled = false;
        });
}

// Add item to cart
function addItemToCart() {
    if (!currentItem) return;
    
    const quantity = parseFloat(document.getElementById('modalQuantity').value);
    const unitPrice = parseFloat(document.getElementById('modalUnitPrice').value);
    const vatType = document.getElementById('modalVatType').value;
    const vatRate = parseFloat(document.getElementById('modalVatRate').value);
    
    if (quantity <= 0 || unitPrice <= 0) {
        Swal.fire({
            icon: 'warning',
            title: 'Invalid Input',
            text: 'Please enter valid quantity and unit price',
            confirmButtonColor: '#3085d6'
        });
        return;
    }
    
    // Skip stock validation for service items or items that don't track stock
    const itemType = currentItem.itemType || currentItem.item_type;
    const trackStock = currentItem.trackStock !== undefined ? currentItem.trackStock : (currentItem.track_stock !== undefined ? currentItem.track_stock : true);
    
    if ((itemType !== 'service' && trackStock) && quantity > currentItem.stock) {
        Swal.fire({
            icon: 'error',
            title: 'Insufficient Stock',
            text: `Available stock: ${currentItem.stock} units`,
            confirmButtonColor: '#d33'
        });
        return;
    }
    
    const priceTier = (currentItem.hasWholesale && document.getElementById('modal_price_tier_pos').value === 'wholesale')
        ? 'wholesale'
        : 'retail';

    const cartItem = {
        id: currentItem.id,
        name: currentItem.name,
        quantity: quantity,
        unit_price: unitPrice,
        originalPrice: currentItem.originalPrice,
        originalWholesalePrice: currentItem.originalWholesalePrice || 0,
        price_tier: priceTier,
        vat_type: vatType,
        vat_rate: vatRate,
        stock: currentItem.stock
    };
    
    console.log('Adding item to cart:', {
        name: cartItem.name,
        vat_type: cartItem.vat_type,
        vat_rate: cartItem.vat_rate,
        unit_price: cartItem.unit_price,
        quantity: cartItem.quantity
    });
    
    // Merge only when same item, price tier, unit price, and VAT settings.
    // Different unit prices get a separate cart line.
    const priceKey = (value) => parseFloat(value || 0).toFixed(2);
    const existingIndex = cart.findIndex(item =>
        item.id === cartItem.id
        && (item.price_tier || 'retail') === cartItem.price_tier
        && priceKey(item.unit_price) === priceKey(cartItem.unit_price)
        && String(item.vat_type || '').toLowerCase() === String(cartItem.vat_type || '').toLowerCase()
        && priceKey(item.vat_rate) === priceKey(cartItem.vat_rate)
    );
    if (existingIndex >= 0) {
        cart[existingIndex].quantity += quantity;
        Swal.fire({
            icon: 'info',
            title: 'Item Updated',
            text: `Quantity updated for ${cartItem.name}`,
            timer: 1500,
            showConfirmButton: false
        });
    } else {
        cart.push(cartItem);
        Swal.fire({
            icon: 'success',
            title: 'Item Added',
            text: `${cartItem.name} added to cart`,
            timer: 1500,
            showConfirmButton: false
        });
    }
    
    updateCartDisplay();
    bootstrap.Modal.getInstance(document.getElementById('itemModal')).hide();
}

// Update cart display
function updateCartDisplay() {
    const cartContainer = document.getElementById('cartItems');
    cartContainer.innerHTML = '';
    
    if (cart.length === 0) {
        cartContainer.innerHTML = '<div class="text-muted text-center py-3">No items in cart</div>';
        updateCartTotals();
        return;
    }
    
    cart.forEach((item, index) => {
        // Calculate line total
        const baseAmount = item.quantity * item.unit_price;
        let vatAmount = 0;
        
        // Calculate VAT and line total
        // Normalize vat_type to handle case variations
        const displayVatType = String(item.vat_type || '').toLowerCase().trim();
        let lineTotal = 0;
        
        if (displayVatType === 'inclusive') {
            vatAmount = baseAmount * (item.vat_rate / (100 + item.vat_rate));
            lineTotal = baseAmount; // For inclusive, baseAmount already includes VAT
        } else if (displayVatType === 'exclusive') {
            vatAmount = baseAmount * (item.vat_rate / 100);
            lineTotal = baseAmount + vatAmount; // For exclusive, add VAT to base amount
        } else {
            vatAmount = 0;
            lineTotal = baseAmount; // For no VAT, line total is just base amount
        }
        
        const cartItem = document.createElement('div');
        cartItem.className = 'd-flex justify-content-between align-items-center border-bottom py-2';
        const saleCurrency = getCurrentSaleCurrency();
        const currencyDisplay = saleCurrency;
        
        const tierBadge = (item.price_tier === 'wholesale') ? '<span class="badge bg-secondary ms-1">Wholesale</span>' : '';
        cartItem.innerHTML = `
            <div class="flex-grow-1">
                <h6 class="mb-1">${item.name}${tierBadge}</h6>
                <small class="text-muted">
                    ${item.quantity} x ${parseFloat(item.unit_price).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',')} ${currencyDisplay}
                </small>
                <br>
                <small class="text-muted">
                    VAT: ${displayVatType === 'inclusive' ? 'Inclusive' : displayVatType === 'exclusive' ? 'Exclusive' : 'No VAT'} 
                    (${item.vat_rate}%)
                </small>
            </div>
            <div class="text-end">
                <div class="fw-bold">${parseFloat(lineTotal).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',')} ${currencyDisplay}</div>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeFromCart(${index})">
                    <i class="bx bx-trash"></i>
                </button>
            </div>
        `;
        cartContainer.appendChild(cartItem);
    });
    
    updateCartTotals();
}

// Remove item from cart
function removeFromCart(index) {
    const itemName = cart[index].name;
    cart.splice(index, 1);
    
    Swal.fire({
        icon: 'success',
        title: 'Item Removed',
        text: `${itemName} removed from cart`,
        timer: 1500,
        showConfirmButton: false
    });
    
    updateCartDisplay();
}

// Toggle cart discount fields
function toggleCartDiscount() {
    const discountType = document.getElementById('cartDiscountType').value;
    const discountRateInput = document.getElementById('cartDiscountRate');
    
    if (discountType === 'none') {
        discountRateInput.style.display = 'none';
        discountRateInput.value = 0;
    } else {
        discountRateInput.style.display = 'block';
        if (discountType === 'percentage') {
            discountRateInput.placeholder = 'Percentage %';
        } else {
            discountRateInput.placeholder = 'Amount TZS';
        }
    }
    
    updateCartTotals();
}

// Update cart totals
function updateCartTotals() {
    let subtotal = 0;
    let vatTotal = 0;
    let totalLineTotals = 0; // Sum of all line totals (for VAT inclusive, this already includes VAT)
    
    cart.forEach(item => {
        const baseAmount = item.quantity * item.unit_price;
        let vatAmount = 0;
        let netAmount = 0;
        let lineTotal = 0;
        
        // Calculate VAT and net amount
        // Normalize vat_type to handle case variations and trim whitespace
        const vatType = String(item.vat_type || '').toLowerCase().trim();
        
        console.log(`Processing item: ${item.name}, vat_type: "${item.vat_type}" (normalized: "${vatType}"), vat_rate: ${item.vat_rate}, baseAmount: ${baseAmount}`);
        
        if (vatType === 'inclusive') {
            // VAT is included in the base amount
            vatAmount = baseAmount * (item.vat_rate / (100 + item.vat_rate));
            netAmount = baseAmount - vatAmount; // Net amount = gross - VAT
            lineTotal = baseAmount; // For inclusive, line total is baseAmount (includes VAT)
            console.log(`✓ VAT Inclusive - vatAmount: ${vatAmount.toFixed(2)}, netAmount: ${netAmount.toFixed(2)}, lineTotal: ${lineTotal.toFixed(2)}`);
        } else if (vatType === 'exclusive') {
            // VAT is added on top of the base amount
            vatAmount = baseAmount * (item.vat_rate / 100);
            netAmount = baseAmount; // For exclusive, unit price is already net
            lineTotal = baseAmount + vatAmount; // For exclusive, line total = base + VAT
            console.log(`✓ VAT Exclusive - vatAmount: ${vatAmount.toFixed(2)}, netAmount: ${netAmount.toFixed(2)}, lineTotal: ${lineTotal.toFixed(2)}`);
        } else {
            // No VAT
            vatAmount = 0;
            netAmount = baseAmount;
            lineTotal = baseAmount; // No VAT, line total = base amount
            console.log(`✓ No VAT - netAmount: ${netAmount.toFixed(2)}, lineTotal: ${lineTotal.toFixed(2)}`);
        }
        
        subtotal += netAmount; // Add net amount to subtotal
        vatTotal += vatAmount;
        totalLineTotals += lineTotal; // Sum of all line totals
    });
    
    console.log(`Cart Totals - subtotal: ${subtotal.toFixed(2)}, vatTotal: ${vatTotal.toFixed(2)}, totalLineTotals: ${totalLineTotals.toFixed(2)}`);
    
    // Calculate cart-level discount
    const discountType = document.getElementById('cartDiscountType').value;
    const discountRate = parseFloat(document.getElementById('cartDiscountRate').value) || 0;
    let discountTotal = 0;
    
    if (discountType === 'percentage') {
        discountTotal = subtotal * (discountRate / 100);
    } else if (discountType === 'fixed') {
        discountTotal = discountRate;
    }
    
    // For VAT inclusive items, total should be sum of line totals minus discount
    // For VAT exclusive items, total should be subtotal + VAT minus discount
    // Since we have mixed items, use the sum of line totals (which already accounts for VAT type)
    const total = totalLineTotals - discountTotal;
    
    console.log(`Final Calculation - subtotal: ${subtotal.toFixed(2)}, vatTotal: ${vatTotal.toFixed(2)}, discountTotal: ${discountTotal.toFixed(2)}, totalLineTotals: ${totalLineTotals.toFixed(2)}, finalTotal: ${total.toFixed(2)}`);
    
    // Determine VAT label (show rate if all items have same rate, otherwise show "Mixed")
    let vatRates = [];
    cart.forEach(item => {
        if (item.vat_type !== 'no_vat' && item.vat_rate > 0) {
            if (!vatRates.includes(item.vat_rate)) {
                vatRates.push(item.vat_rate);
            }
        }
    });
    
    let vatLabel = 'VAT:';
    if (vatRates.length === 1) {
        vatLabel = `VAT (${vatRates[0].toFixed(2)}%):`;
    } else if (vatRates.length > 1) {
        vatLabel = 'VAT (Mixed):';
    }
    
    // Update display with calculated values
    const formattedSubtotal = parseFloat(subtotal).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const formattedVat = parseFloat(vatTotal).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const formattedDiscount = parseFloat(discountTotal).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const formattedTotal = parseFloat(total).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    
    console.log(`Display Values - Subtotal: ${formattedSubtotal}, VAT: ${formattedVat}, Discount: ${formattedDiscount}, Total: ${formattedTotal}`);
    
    const saleCurrency = getCurrentSaleCurrency();
    const currencyDisplay = saleCurrency;
    
    document.getElementById('subtotal').textContent = formattedSubtotal + ' ' + currencyDisplay;
    document.getElementById('vatLabel').textContent = vatLabel;
    document.getElementById('vatAmount').textContent = formattedVat + ' ' + currencyDisplay;
    document.getElementById('discountAmount').textContent = formattedDiscount + ' ' + currencyDisplay;
    document.getElementById('totalAmount').textContent = formattedTotal + ' ' + currencyDisplay;
    
    // Update amount paid to match total (especially when items are removed)
    const amountPaidInput = document.getElementById('amountPaid');
    const currentAmountPaid = parseFloat(amountPaidInput.value) || 0;
    
    if (cart.length === 0) {
        // If cart is empty, reset amount paid to 0
        amountPaidInput.value = 0;
        console.log('Cart empty, amount paid reset to 0');
    } else {
        // Always update amount paid to match total when items change
        // This ensures it updates when items are removed
        amountPaidInput.value = parseFloat(total).toFixed(2);
        console.log('Amount paid updated from', currentAmountPaid, 'to', total);
        // Check if rounding to hundreds is enabled
        updateAmountPaid();
    }
}

// Update amount paid with rounding to hundreds if checkbox is checked
function updateAmountPaid() {
    console.log('updateAmountPaid function called');
    const roundToHundreds = document.getElementById('roundToHundreds').checked;
    const amountPaidInput = document.getElementById('amountPaid');
    let currentAmount = parseFloat(amountPaidInput.value) || 0;
    
    // If no amount is set, get the total from the display
    if (currentAmount === 0) {
        const totalText = document.getElementById('totalAmount').textContent;
        const totalMatch = totalText.match(/[\d,]+\.\d+/);
        if (totalMatch) {
            currentAmount = parseFloat(totalMatch[0].replace(/,/g, ''));
        }
    }
    
    console.log('roundToHundreds:', roundToHundreds, 'currentAmount:', currentAmount);
    
    if (roundToHundreds && currentAmount > 0) {
        // Round to nearest hundred
        const roundedAmount = Math.round(currentAmount / 100) * 100;
        amountPaidInput.value = roundedAmount.toFixed(2);
        console.log('Rounded amount:', currentAmount, 'to', roundedAmount);
    }
}

// Toggle payment fields based on payment method
function togglePaymentFields() {
    const paymentMethod = document.getElementById('paymentMethod').value;
    const bankAccountId = document.getElementById('bankAccountId');
    
    if (paymentMethod) {
        bankAccountId.value = paymentMethod;
    } else {
        bankAccountId.value = '';
    }
}

// Add event listener for payment method change
document.addEventListener('DOMContentLoaded', function() {
    const paymentMethodSelect = document.getElementById('paymentMethod');
    const bankAccountIdInput = document.getElementById('bankAccountId');

    if (paymentMethodSelect) {
        paymentMethodSelect.addEventListener('change', togglePaymentFields);

        // Set default to the first bank account and sync hidden input
        if (paymentMethodSelect.options.length > 0) {
            paymentMethodSelect.selectedIndex = 0;
            if (bankAccountIdInput) {
                bankAccountIdInput.value = paymentMethodSelect.value;
            }
        }
    }
    
    // Format amount paid to 2 decimal places and apply rounding if needed
    document.getElementById('amountPaid').addEventListener('blur', function() {
        const value = parseFloat(this.value) || 0;
        this.value = value.toFixed(2);
        // Check if rounding to hundreds is enabled
        updateAmountPaid();
    });
});

// Select customer
function selectCustomer(customerId, customerName) {
    document.getElementById('selectedCustomerId').value = customerId;
    document.getElementById('selectedCustomerName').value = customerName;
    
    // Update visual display
    document.getElementById('selectedCustomerText').textContent = customerName;
    
    // Close the modal
    const customerModal = bootstrap.Modal.getInstance(document.getElementById('customerModal'));
    if (customerModal) {
        customerModal.hide();
    }
    
    // Show success message
    Swal.fire({
        icon: 'success',
        title: 'Customer Selected',
        text: `Selected: ${customerName}`,
        timer: 1500,
        showConfirmButton: false
    });
}

// Show customer modal
function showCustomerModal() {
    // Load all customers initially
    loadCustomers('');
    new bootstrap.Modal(document.getElementById('customerModal')).show();
}

// Load customers function
function loadCustomers(searchTerm) {
    fetch('/customers/search?term=' + encodeURIComponent(searchTerm))
        .then(response => {
            if (!response.ok) {
                throw new Error('Network response was not ok');
            }
            return response.json();
        })
        .then(data => {
            let html = '';
            if (data.length === 0) {
                html = '<div class="text-center text-muted p-3">No customers found</div>';
            } else {
                data.forEach(customer => {
                    html += `
                        <div class="customer-item p-2 border-bottom" onclick="selectCustomer(${customer.id}, '${customer.name.replace(/'/g, "\\'")}')" style="cursor: pointer;">
                            <div class="fw-bold">${customer.name}</div>
                            <small class="text-muted">${customer.phone || 'No phone'}</small>
                        </div>
                    `;
                });
            }
            document.getElementById('customerList').innerHTML = html;
        })
        .catch(error => {
            console.error('Error loading customers:', error);
            document.getElementById('customerList').innerHTML = '<div class="text-center text-danger p-3">Error loading customers</div>';
        });
}

// Add event listener for customer search
document.addEventListener('DOMContentLoaded', function() {
    const customerSearchInput = document.getElementById('customerSearch');
    if (customerSearchInput) {
        customerSearchInput.addEventListener('input', function() {
            loadCustomers(this.value);
        });
    }
    
    // Initialize discount input visibility
    toggleCartDiscount();
});

// Validate quantity input
function validateQuantity() {
    const quantityInput = document.getElementById('modalQuantity');
    const currentQuantity = parseFloat(quantityInput.value) || 0;
    const currentStock = currentItem ? currentItem.stock : 0;
    const itemType = currentItem ? currentItem.itemType : null;
    const trackStock = currentItem ? currentItem.trackStock : true;

    // Skip stock validation for service items or items that don't track stock
    if (itemType === 'service' || !trackStock) {
        updateVatCalculation();
        return;
    }

    if (currentQuantity > currentStock) {
        quantityInput.value = currentStock;
        Swal.fire({
            icon: 'warning',
            title: 'Quantity Exceeds Stock',
            text: `Quantity cannot exceed available stock of ${currentStock} units.`,
            confirmButtonColor: '#f39c12'
        });
    }
    
    updateVatCalculation();
}

// Process sale
function processSale() {
    if (cart.length === 0) {
        Swal.fire({
            icon: 'warning',
            title: 'Empty Cart',
            text: 'Please add items to cart before processing sale',
            confirmButtonColor: '#3085d6'
        });
        return;
    }

    const customerId = document.getElementById('selectedCustomerId').value;
    const bankAccountId = document.getElementById('bankAccountId').value;
    const amountPaid = parseFloat(document.getElementById('amountPaid').value) || 0;
    const saleDate = document.getElementById('saleDate').value;

    if (!bankAccountId) {
        Swal.fire({
            icon: 'warning',
            title: 'Payment Method Required',
            text: 'Please select a bank account',
            confirmButtonColor: '#3085d6'
        });
        return;
    }

    if (amountPaid <= 0) {
        Swal.fire({
            icon: 'warning',
            title: 'Invalid Amount',
            text: 'Please enter a valid amount',
            confirmButtonColor: '#3085d6'
        });
        return;
    }
    
    const discountType = document.getElementById('cartDiscountType').value;
    const discountRate = parseFloat(document.getElementById('cartDiscountRate').value) || 0;
    
    // Debug: Log discount values
    console.log('Discount Type:', discountType);
    console.log('Discount Rate:', discountRate);
    
    const saleData = {
        customer_id: parseInt(document.getElementById('selectedCustomerId').value),
        payment_method: 'bank',
        bank_account_id: bankAccountId,
        cash_amount: 0,
        bank_amount: parseFloat(document.getElementById('amountPaid').value) || 0,
        mobile_money_amount: 0,
        sale_date: document.getElementById('saleDate').value,
        currency: document.getElementById('currency').value,
        exchange_rate: parseFloat(document.getElementById('exchange_rate').value) || 1.000000,
        discount_type: discountType,
        discount_rate: discountRate,
        notes: document.getElementById('notes').value,
        items: cart.map(item => ({
            inventory_item_id: item.id,
            quantity: item.quantity,
            unit_price: item.unit_price,
            vat_type: item.vat_type,
            vat_rate: item.vat_rate,
            price_tier: item.price_tier || 'retail'
        }))
    };
    

    
    // Open the receipt window during the user click so the browser does not block auto-print.
    let receiptWindow = null;
    if (posAutoPrintReceipt) {
        receiptWindow = window.open('about:blank', 'pos-receipt', 'width=400,height=600');
    }

    // Show loading
    Swal.fire({
        title: 'Processing Sale...',
        text: 'Please wait while we process your sale',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
        }
    });
    
    // Send request
    fetch('{{ route("sales.pos.store") }}', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify(saleData)
    })
    .then(async response => {
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const message = data.message || data.error || Object.values(data.errors || {})[0]?.[0] || `Request failed (${response.status})`;
            throw new Error(message);
        }
        return data;
    })
    .then(data => {
        if (data.success) {
            if (data.receipt_url && posAutoPrintReceipt) {
                if (receiptWindow && !receiptWindow.closed) {
                    receiptWindow.location.href = data.receipt_url;
                } else {
                    window.open(data.receipt_url, '_blank', 'width=400,height=600');
                }
            } else if (receiptWindow && !receiptWindow.closed) {
                receiptWindow.close();
            }

            Swal.fire({
                icon: 'success',
                title: 'Sale Completed!',
                text: 'POS Sale #' + data.pos_number + ' has been processed successfully',
                confirmButtonColor: '#28a745',
                timer: 2000,
                showConfirmButton: true
            }).then((result) => {
                // Clear the cart and reset form
                cart = [];
                document.getElementById('amountPaid').value = 0;
                document.getElementById('cartDiscountType').value = 'none';
                document.getElementById('cartDiscountRate').value = 0;
                toggleCartDiscount();
                updateCartDisplay();
                focusBarcodeScannerInput();
            });
        } else {
            if (receiptWindow && !receiptWindow.closed) {
                receiptWindow.close();
            }
            Swal.fire({
                icon: 'error',
                title: 'Sale Failed',
                text: data.message || 'An error occurred while processing the sale',
                confirmButtonColor: '#d33'
            });
        }
    })
    .catch(error => {
        console.error('Error:', error);
        if (receiptWindow && !receiptWindow.closed) {
            receiptWindow.close();
        }
        Swal.fire({
            icon: 'error',
            title: 'Network Error',
            text: error.message || 'Failed to process sale. Please check your connection and try again.',
            confirmButtonColor: '#d33'
        });
    });
}

// Clear cart
function clearCart() {
    Swal.fire({
        title: 'Clear Cart?',
        text: 'Are you sure you want to clear all items from the cart?',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#3085d6',
        cancelButtonColor: '#d33',
        confirmButtonText: 'Yes, clear it!',
        cancelButtonText: 'Cancel'
    }).then((result) => {
        if (result.isConfirmed) {
            cart = [];
            document.getElementById('amountPaid').value = 0;
            document.getElementById('cartDiscountType').value = 'none';
            document.getElementById('cartDiscountRate').value = 0;
            toggleCartDiscount();
            updateCartDisplay();
            
            Swal.fire({
                icon: 'success',
                title: 'Cart Cleared!',
                text: 'All items have been removed from the cart',
                timer: 1500,
                showConfirmButton: false
            });
        }
    });
}
</script>
@endpush 