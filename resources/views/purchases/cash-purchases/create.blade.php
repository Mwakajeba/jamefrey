@extends('layouts.main')

@section('title', 'Create Cash Purchase')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Purchase Management', 'url' => route('purchases.index'), 'icon' => 'bx bx-purchase-tag'],
            ['label' => 'Cash Purchases', 'url' => route('purchases.cash-purchases.index'), 'icon' => 'bx bx-money'],
            ['label' => 'Create Cash Purchase', 'url' => '#', 'icon' => 'bx bx-plus']
        ]" />
        <h6 class="mb-0 text-uppercase">CREATE CASH PURCHASE</h6>
        <hr />

        <div class="card">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="bx bx-money me-2"></i>New Cash Purchase</h5>
            </div>
            <div class="card-body">
                @if($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <form method="POST" action="{{ route('purchases.cash-purchases.store') }}" id="cash-purchase-form" enctype="multipart/form-data">
                    @csrf

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="supplier_id" class="form-label">Supplier <span class="text-danger">*</span></label>
                                <div class="supplier-group d-flex align-items-stretch">
                                    <select class="form-select select2-single flex-grow-1" id="supplier_id" name="supplier_id" required>
                                        <option value="">Select Supplier</option>
                                        @foreach($suppliers as $supplier)
                                            <option value="{{ $supplier->id }}" {{ (string)old('supplier_id') === (string)$supplier->id ? 'selected' : '' }}>{{ $supplier->name }} - {{ $supplier->phone }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button" class="btn btn-outline-primary ms-2 btn-add-supplier" id="open-add-supplier" title="Add supplier">
                                        <i class="bx bx-plus"></i>
                                    </button>
                                </div>
                                @error('supplier_id')
                                    <div class="text-danger small">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="mb-3">
                                <label for="purchase_date" class="form-label">Purchase Date <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="purchase_date" name="purchase_date" value="{{ old('purchase_date', date('Y-m-d')) }}" required>
                                @error('purchase_date')
                                    <div class="text-danger small">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="mb-3">
                                <label for="payment_method" class="form-label">Payment Method <span class="text-danger">*</span></label>
                                <select class="form-select" id="payment_method" name="payment_method" required>
                                    <option value="bank" {{ old('payment_method', 'bank') === 'bank' ? 'selected' : '' }}>Bank</option>
                                </select>
                                @error('payment_method')
                                    <div class="text-danger small">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="currency" class="form-label">Currency</label>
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
                                <select class="form-select select2-single" id="currency" name="currency">
                                    @foreach($currencies as $currency)
                                        <option value="{{ $currency->currency_code }}" 
                                                {{ old('currency', $functionalCurrency) == $currency->currency_code ? 'selected' : '' }}>
                                            {{ $currency->currency_name ?? $currency->currency_code }} ({{ $currency->currency_code }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="exchange_rate" class="form-label">Exchange Rate</label>
                                <div class="input-group">
                                    <input type="number" class="form-control" id="exchange_rate" name="exchange_rate" value="{{ old('exchange_rate','1.000000') }}" step="0.000001" min="0.000001" placeholder="1.000000">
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
                        <div class="col-md-4">
                            <div class="mb-3" id="bank_account_section">
                                <label for="bank_account_id" class="form-label">Bank Account</label>
                                <select class="form-select select2-single" id="bank_account_id" name="bank_account_id">
                                    <option value="">Select Bank Account</option>
                                    @foreach($bankAccounts as $bankAccount)
                                        <option value="{{ $bankAccount->id }}" {{ (string)old('bank_account_id') === (string)$bankAccount->id ? 'selected' : '' }}>{{ $bankAccount->name }} ({{ $bankAccount->account_number }})</option>
                                    @endforeach
                                </select>
                                @error('bank_account_id')
                                    <div class="text-danger small">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>

                    <!-- Items Section -->
                    <div class="card mt-4">
                        <div class="card-header">
                            <div class="d-flex justify-content-between align-items-center">
                                <h6 class="mb-0">Items</h6>
                                <button type="button" class="btn btn-primary btn-sm" id="add-item">
                                    <i class="bx bx-plus me-1"></i>Add Item
                                </button>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table" id="items-table">
                                    <thead>
                                        <tr>
                                            <th width="22%">Item</th>
                                            <th width="10%">Pack Qty</th>
                                            <th width="12%">Pack Cost</th>
                                            <th width="10%">Units</th>
                                            <th width="10%">Unit Cost</th>
                                            <th width="12%">VAT</th>
                                            <th width="12%">Total</th>
                                            <th width="8%">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody id="items-tbody"></tbody>
                                    <tfoot>
                                        <tr>
                                            <td colspan="6" class="text-end"><strong>Subtotal (Without VAT):</strong></td>
                                            <td><strong id="subtotal">0.00</strong></td>
                                            <td></td>
                                        </tr>
                                        <input type="hidden" name="subtotal" id="subtotal-input" value="0">
                                        <tr id="vat-row" style="display: none;">
                                            <td colspan="6" class="text-end"><strong>VAT Amount:</strong></td>
                                            <td><strong id="vat-amount">0.00</strong></td>
                                            <td></td>
                                        </tr>
                                        <input type="hidden" name="vat_amount" id="vat-amount-input" value="0">
                                        <tr>
                                            <td colspan="6" class="text-end"><strong>Discount:</strong></td>
                                            <td>
                                                <input type="number" class="form-control" id="discount_amount" name="discount_amount" value="{{ old('discount_amount', 0) }}" step="0.01" min="0" placeholder="0.00">
                                                @error('discount_amount')
                                                    <div class="text-danger small">{{ $message }}</div>
                                                @enderror
                                            </td>
                                            <td></td>
                                        </tr>
                                        <tr class="table-info">
                                            <td colspan="6" class="text-end"><strong>Total Amount:</strong></td>
                                            <td><strong id="total-amount">0.00</strong></td>
                                            <td></td>
                                        </tr>
                                        <input type="hidden" name="total_amount" id="total-amount-input" value="0">
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Notes, Terms and Attachment -->
                    <div class="row mt-4">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="notes" class="form-label">Notes</label>
                                <textarea class="form-control" id="notes" name="notes" rows="4" placeholder="Additional notes for this cash purchase...">{{ old('notes') }}</textarea>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="terms_conditions" class="form-label">Terms & Conditions</label>
                                <textarea class="form-control" id="terms_conditions" name="terms_conditions" rows="4" placeholder="Terms and conditions...">{{ old('terms_conditions') }}</textarea>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="attachment" class="form-label">Attachment (optional)</label>
                                <input type="file" class="form-control @error('attachment') is-invalid @enderror"
                                       id="attachment" name="attachment"
                                       accept=".pdf,.jpg,.jpeg,.png">
                                @error('attachment')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <small class="text-muted">Upload a file (PDF or image, max 5MB).</small>
                            </div>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="d-flex gap-2 justify-content-end">
                        <a href="{{ route('purchases.cash-purchases.index') }}" class="btn btn-outline-secondary">
                            <i class="bx bx-x me-1"></i>Cancel
                        </a>
                        <button type="submit" class="btn btn-primary" id="submit-btn">
                            <i class="bx bx-check me-1"></i>Create Cash Purchase
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Item Selection Modal -->
<div class="modal fade" id="itemModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add Item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- Inventory Item Selection -->
                <div id="inventory-item-section" class="mb-3">
                    <label for="modal_item_id" class="form-label">Select Inventory Item</label>
                    <select class="form-select select2-modal" id="modal_item_id">
                        <option value="">Choose an item...</option>
                    </select>
                </div>
                <div class="row">
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="modal_pack_quantity" class="form-label">Pack Quantity</label>
                            <input type="number" class="form-control" id="modal_pack_quantity" value="1" step="0.01" min="0.01">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="modal_pack_cost" class="form-label">Pack Cost</label>
                            <input type="number" class="form-control" id="modal_pack_cost" step="0.01" min="0">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label class="form-label">Pack Size</label>
                            <input type="number" class="form-control" id="modal_pack_size" value="1" step="0.0001" min="0.0001" readonly>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label class="form-label">Received Units</label>
                            <input type="number" class="form-control" id="modal_received_units" value="1" step="0.01" readonly>
                            <input type="hidden" id="modal_quantity" value="1">
                            <input type="hidden" id="modal_unit_cost" value="0">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="modal_purchase_total_cost" class="form-label">Purchase Total Cost</label>
                            <input type="number" class="form-control" id="modal_purchase_total_cost" step="0.01" min="0" placeholder="Optional">
                            <small class="text-muted">If &gt; 0, calculates pack/unit cost from total ÷ pack qty</small>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="modal_vat_type" class="form-label">VAT Type</label>
                            <select class="form-select" id="modal_vat_type">
                                <option value="no_vat">No VAT</option>
                                <option value="inclusive">Inclusive</option>
                                <option value="exclusive">Exclusive</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="modal_vat_rate" class="form-label">VAT Rate (%)</label>
                            <input type="number" class="form-control" id="modal_vat_rate" value="0" step="0.01" min="0">
                        </div>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="modal_notes" class="form-label">Notes</label>
                    <textarea class="form-control" id="modal_notes" rows="2" placeholder="Optional notes for this item..."></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label">Line Total</label>
                    <div class="border rounded p-2 bg-light">
                        <span class="fw-bold" id="modal-line-total">0.00</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="add-item-btn">Add Item</button>
            </div>
        </div>
    </div>
</div>

<!-- Add Supplier Modal -->
<div class="modal fade" id="addSupplierModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add Supplier</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="add-supplier-errors" class="alert alert-danger d-none"></div>
                <div class="mb-3">
                    <label class="form-label" for="as_name">Name<span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="as_name" placeholder="Supplier name">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="as_phone">Phone</label>
                    <input type="text" class="form-control" id="as_phone" placeholder="07XXXXXXXXX">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="as_email">Email</label>
                    <input type="email" class="form-control" id="as_email" placeholder="email@example.com">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="as_address">Address</label>
                    <input type="text" class="form-control" id="as_address" placeholder="Address">
                </div>
                <input type="hidden" id="as_status" value="active">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="save-supplier-btn">
                    <i class="bx bx-save me-1"></i>Save Supplier
                </button>
            </div>
        </div>
    </div>
    </div>

@push('scripts')
<style>
    /* Scoped styling for supplier selector + button alignment */
    .supplier-group .select2-container--bootstrap-5 .select2-selection {
        min-height: 38px;
    }
    .supplier-group .btn-add-supplier {
        height: 38px;
        padding-left: 12px;
        padding-right: 12px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    @media (min-width: 768px){
        .supplier-group .select2-container {
            flex: 1 1 auto !important;
            width: 1% !important;
        }
    }
    @media (max-width: 767.98px){
        .supplier-group { flex-direction: row; }
    }
</style>
<x-large-items-form-script form="#cash-purchase-form" tbody="#items-tbody" :bind="false" />
<script nonce="{{ $cspNonce ?? '' }}">
@include('purchases.partials.ajax-item-modal-select2')
$(document).ready(function() {
    $('.select2-single').select2({ theme: 'bootstrap-5', width: '100%' });
    purchasesInitModalItemSelect2();

    $('#add-item').click(function() { $('#itemModal').modal('show'); resetModalForm(); });


    // Get functional currency for exchange rate calculations
    const functionalCurrency = '{{ \App\Models\SystemSetting::getValue("functional_currency", auth()->user()->company->functional_currency ?? "TZS") }}';
    
    // Function to convert item price from functional currency to purchase currency
    function convertItemPrice(basePrice, purchaseCurrency, exchangeRate) {
        if (!basePrice || !purchaseCurrency || !exchangeRate) {
            return basePrice;
        }
        
        // If purchase currency is functional currency, no conversion needed
        if (purchaseCurrency === functionalCurrency) {
            return parseFloat(basePrice);
        }
        
        // Convert: Price in FCY = Price in TZS / Exchange Rate
        // Example: 10,000 TZS / 2,500 = 4 USD
        const convertedPrice = parseFloat(basePrice) / parseFloat(exchangeRate);
        return parseFloat(convertedPrice.toFixed(2));
    }
    
    // Function to get current exchange rate
    function getCurrentExchangeRate() {
        const rate = parseFloat($('#exchange_rate').val()) || 1.000000;
        return rate;
    }
    
    // Function to get current purchase currency
    function getCurrentPurchaseCurrency() {
        return $('#currency').val() || functionalCurrency;
    }
    
    function calculateModalPackValues() {
        const packSize = Math.max(parseFloat($('#modal_pack_size').val()) || 1, 0.0001);
        const packQuantity = parseFloat($('#modal_pack_quantity').val()) || 0;
        const packCost = parseFloat($('#modal_pack_cost').val()) || 0;
        const receivedUnits = packQuantity * packSize;
        const unitCost = packSize > 0 ? (packCost / packSize) : 0;
        $('#modal_received_units').val(receivedUnits.toFixed(2));
        $('#modal_quantity').val(receivedUnits.toFixed(2));
        $('#modal_unit_cost').val(unitCost.toFixed(2));
        return { packSize, packQuantity, packCost, receivedUnits, unitCost };
    }

    $('#modal_item_id').on('select2:select', function() {
        const opt = purchasesModalItemOpt();
        if (opt.val()) {
            const packSize = Math.max(parseFloat(opt.data('pack-size')) || 1, 0.0001);
            const baseUnitCost = parseFloat(opt.data('cost')) || 0;
            const defaultPackCost = parseFloat(opt.data('pack-cost')) || (baseUnitCost * packSize);
            const purchaseCurrency = getCurrentPurchaseCurrency();
            const exchangeRate = getCurrentExchangeRate();
            const convertedPackCost = convertItemPrice(defaultPackCost, purchaseCurrency, exchangeRate);

            $('#modal_pack_size').val(packSize);
            $('#modal_pack_cost').val(convertedPackCost.toFixed(2));
            $('#modal_unit_cost').data('original-price', baseUnitCost);
            $('#modal_unit_cost').data('original-currency', functionalCurrency);
            calculateModalPackValues();
            calculateModalLineTotal();
        }
    });

    $('#modal_pack_quantity, #modal_pack_cost, #modal_vat_rate, #modal_vat_type').on('input change', function() {
        const purchaseTotalCost = parseFloat($('#modal_purchase_total_cost').val()) || 0;
        const fieldId = $(this).attr('id');

        if (fieldId === 'modal_pack_cost' && purchaseTotalCost > 0) {
            $('#modal_purchase_total_cost').val('');
        }

        if (fieldId === 'modal_pack_quantity' && purchaseTotalCost > 0) {
            calculateUnitCostFromPurchaseTotal();
            return;
        }

        calculateModalPackValues();
        calculateModalLineTotal();
    });

    function calculateUnitCostFromPurchaseTotal() {
        const purchaseTotalCost = parseFloat($('#modal_purchase_total_cost').val()) || 0;
        const packQuantity = parseFloat($('#modal_pack_quantity').val()) || 0;

        if (purchaseTotalCost > 0 && packQuantity > 0) {
            const calculatedPackCost = purchaseTotalCost / packQuantity;
            $('#modal_pack_cost').val(calculatedPackCost.toFixed(2));
            calculateModalPackValues();
            calculateModalLineTotal();
            return true;
        }
        return false;
    }

    let purchaseTotalCostTimeout;
    $(document).on('input', '#modal_purchase_total_cost', function() {
        clearTimeout(purchaseTotalCostTimeout);
        purchaseTotalCostTimeout = setTimeout(function() {
            calculateUnitCostFromPurchaseTotal();
        }, 500);
    });

    $(document).on('blur', '#modal_purchase_total_cost', function() {
        clearTimeout(purchaseTotalCostTimeout);
        calculateUnitCostFromPurchaseTotal();
    });

    $('#add-item-btn').click(function() { addItemToTable(); });
    $(document).on('click', '.remove-item', function() { $(this).closest('tr').remove(); calculateTotals(); });
    $(document).on('input change', '.item-pack-quantity, .item-pack-cost, .item-vat-rate, .item-vat-type, #discount_amount', function() {
        const $row = $(this).closest('tr');
        const packSize = Math.max(parseFloat($row.find('.item-pack-quantity').data('pack-size')) || 1, 0.0001);
        const packQuantity = parseFloat($row.find('.item-pack-quantity').val()) || 0;
        const packCost = parseFloat($row.find('.item-pack-cost').val()) || 0;
        const qty = packQuantity * packSize;
        const cost = packSize > 0 ? (packCost / packSize) : 0;
        $row.find('.item-quantity').val(qty.toFixed(2));
        $row.find('.item-cost').val(cost.toFixed(2));
        $row.find('.received-units-display').text(qty.toFixed(2));
        $row.find('.unit-cost-display').text(cost.toFixed(2));
        calculateTotals();
    });
    
    // Function to convert all item prices in the table when currency/exchange rate changes
    function convertAllItemPrices() {
        const purchaseCurrency = getCurrentPurchaseCurrency();
        const exchangeRate = getCurrentExchangeRate();
        
        // Convert prices in existing rows
        $('input.item-cost').each(function() {
            const $priceInput = $(this);
            const originalPrice = $priceInput.data('original-price');
            
            // If original price is stored, use it; otherwise use current value as base
            const basePrice = originalPrice || parseFloat($priceInput.val()) || 0;
            
            if (basePrice > 0) {
                const convertedPrice = convertItemPrice(basePrice, purchaseCurrency, exchangeRate);
                $priceInput.val(convertedPrice.toFixed(2));
                
                // Store original price if not already stored
                if (!originalPrice) {
                    $priceInput.data('original-price', basePrice);
                    $priceInput.data('original-currency', functionalCurrency);
                }
                
                // Update tooltip
                if (purchaseCurrency !== functionalCurrency && exchangeRate !== 1) {
                    $priceInput.attr('title', `Converted from ${basePrice.toFixed(2)} ${functionalCurrency} at rate ${exchangeRate}`);
                } else {
                    $priceInput.removeAttr('title');
                }
            }
        });
        
        // Convert price in modal if item is selected
        if ($('#modal_item_id').val()) {
            const selectedOption = purchasesModalItemOpt();
            if (selectedOption.val()) {
                const basePrice = parseFloat(selectedOption.data('cost')) || 0;
                if (basePrice > 0) {
                    const convertedPrice = convertItemPrice(basePrice, purchaseCurrency, exchangeRate);
                    $('#modal_unit_cost').val(convertedPrice.toFixed(2));
                    $('#modal_unit_cost').data('original-price', basePrice);
                    if (purchaseCurrency !== functionalCurrency && exchangeRate !== 1) {
                        $('#modal_unit_cost').attr('title', `Converted from ${basePrice.toFixed(2)} ${functionalCurrency} at rate ${exchangeRate}`);
                    } else {
                        $('#modal_unit_cost').removeAttr('title');
                    }
                }
            }
        }
        
        // Recalculate totals
        calculateTotals();
    }
    
    // Handle currency change - Use Select2 event for proper handling
    $('#currency').on('select2:select', function(e) {
        const selectedCurrency = $(this).val();
        handleCurrencyChange(selectedCurrency);
    }).on('change', function() {
        // Fallback for non-Select2 scenarios
        const selectedCurrency = $(this).val();
        handleCurrencyChange(selectedCurrency);
    });
    
    function handleCurrencyChange(selectedCurrency) {
        if (selectedCurrency && selectedCurrency !== functionalCurrency) {
            $('#exchange_rate').prop('required', true);
            // Auto-fetch exchange rate when currency changes
            fetchExchangeRate(selectedCurrency);
        } else {
            $('#exchange_rate').prop('required', false);
            $('#exchange_rate').val('1.000000');
        }
        
        // Convert all existing item prices when currency changes
        convertAllItemPrices();
    }
    
    // Convert prices when exchange rate changes
    $('#exchange_rate').on('input change', function() {
        // Only convert if currency is not functional currency
        const purchaseCurrency = getCurrentPurchaseCurrency();
        if (purchaseCurrency !== functionalCurrency) {
            convertAllItemPrices();
        }
    });
    
    // Fetch exchange rate button
    $('#fetch-rate-btn')?.on('click', function() {
        const currency = $('#currency').val();
        fetchExchangeRate(currency);
    });
    
    // Function to fetch exchange rate from API
    function fetchExchangeRate(currency = null) {
        currency = currency || $('#currency').val();
        if (!currency || currency === functionalCurrency) {
            $('#exchange_rate').val('1.000000');
            return;
        }

        const btn = $('#fetch-rate-btn');
        const originalHtml = btn.html();
        const rateInput = $('#exchange_rate');
        
        // Show loading state
        btn.prop('disabled', true).html('<i class="bx bx-loader bx-spin"></i>');
        rateInput.prop('disabled', true);
        
        // Use the FX rates API endpoint
        $.ajax({
            url: '{{ route("accounting.fx-rates.get-rate") }}',
            method: 'GET',
            data: {
                from_currency: currency,
                to_currency: functionalCurrency,
                date: new Date().toISOString().split('T')[0], // Today's date
                rate_type: 'spot'
            },
            success: function(response) {
                if (response.success && response.rate) {
                    const rate = parseFloat(response.rate);
                    rateInput.val(rate.toFixed(6));
                    
                    // Show success notification
                    const Toast = Swal.mixin({
                        toast: true,
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 2000,
                        timerProgressBar: true
                    });
                    Toast.fire({
                        icon: 'success',
                        title: `Rate updated: 1 ${currency} = ${rate.toFixed(6)} ${functionalCurrency}`
                    });
                } else {
                    console.warn('Exchange rate API returned unexpected format:', response);
                }
            },
            error: function(xhr) {
                console.error('Failed to fetch exchange rate:', xhr);
                // Try fallback API
                $.get('{{ route("api.exchange-rates.rate") }}', {
                    from: currency,
                    to: functionalCurrency
                })
                .done(function(response) {
                    if (response.success && response.data && response.data.rate) {
                        const rate = parseFloat(response.data.rate);
                        rateInput.val(rate.toFixed(6));
                    }
                })
                .fail(function() {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Rate Fetch Failed',
                        text: 'Please manually enter the exchange rate.',
                        timer: 3000,
                        showConfirmButton: false
                    });
                });
            },
            complete: function() {
                btn.prop('disabled', false).html(originalHtml);
                rateInput.prop('disabled', false);
            }
        });
    }

    function toggleBankRequirements(){
        const isBank = $('#payment_method').val()==='bank';
        $('#bank_account_section').toggle(isBank);
        $('#bank_account_id').prop('required', isBank);
    }
    $('#payment_method').change(function(){ toggleBankRequirements(); });
    toggleBankRequirements();

    let itemCounter = 0;

    function resetModalForm(){
        $('#modal_item_id').val('').trigger('change');
        $('#modal_pack_quantity').val(1);
        $('#modal_pack_size').val(1);
        $('#modal_pack_cost').val('');
        $('#modal_received_units').val(1);
        $('#modal_quantity').val(1);
        $('#modal_unit_cost').val('');
        $('#modal_purchase_total_cost').val('');
        $('#modal_vat_type').val('{{ get_default_vat_type() }}');
        $('#modal_vat_rate').val('{{ get_default_vat_rate() }}');
        $('#modal_notes').val('');
        $('#modal-line-total').text('0.00');
    }

    function calculateModalLineTotal(){
        const packValues = calculateModalPackValues();
        const qty = packValues.receivedUnits;
        const cost = packValues.unitCost;
        const rate = parseFloat($('#modal_vat_rate').val()) || 0;
        const type = $('#modal_vat_type').val();
        const base = packValues.packQuantity * packValues.packCost;
        let vat = 0, total = 0;
        if (type === 'exclusive') { vat = base * (rate/100); total = base + vat; }
        else if (type === 'inclusive' && rate > 0) { vat = base * (rate/(100+rate)); total = base; }
        else { total = base; }
        $('#modal-line-total').text(total.toFixed(2));
    }

    function addItemToTable(){
        const itemId = $('#modal_item_id').val();
        const opt = purchasesModalItemOpt();
        const itemName = opt.data('name');
        const purchaseTotalCost = parseFloat($('#modal_purchase_total_cost').val()) || 0;
        if (purchaseTotalCost > 0) {
            calculateUnitCostFromPurchaseTotal();
        }
        const packValues = calculateModalPackValues();
        let qty = packValues.receivedUnits;
        let cost = packValues.unitCost;
        let packQuantity = packValues.packQuantity;
        let packCost = packValues.packCost;
        const packSize = packValues.packSize;
        const rate = parseFloat($('#modal_vat_rate').val()) || 0;
        const type = $('#modal_vat_type').val();
        const notes = $('#modal_notes').val();

        if (purchaseTotalCost > 0 && packQuantity > 0) {
            packCost = purchaseTotalCost / packQuantity;
            cost = qty > 0 ? (purchaseTotalCost / qty) : cost;
        }

        let originalPrice = parseFloat($('#modal_unit_cost').data('original-price')) || parseFloat(opt.data('cost')) || cost;
        if (!originalPrice) originalPrice = cost;

        if (!itemId || packQuantity <= 0 || packCost < 0) { Swal.fire('Error','Fill item, pack quantity, and pack cost','error'); return; }
        const base = purchaseTotalCost > 0 ? purchaseTotalCost : (packQuantity * packCost);
        let vat = 0, total = 0;
        if (type === 'exclusive') { vat = base * (rate/100); total = base + vat; }
        else if (type === 'inclusive' && rate > 0) { vat = base * (rate/(100+rate)); total = base; }
        else { total = base; }
        const vatDisplay = (type === 'no_vat') ? 'No VAT' : (rate + '% ' + type);
        const row = `
            <tr>
                <td>
                    <input type="hidden" name="items[${itemCounter}][inventory_item_id]" value="${itemId}">
                    <input type="hidden" name="items[${itemCounter}][item_name]" value="${itemName}">
                    <input type="hidden" name="items[${itemCounter}][vat_type]" value="${type}">
                    <input type="hidden" name="items[${itemCounter}][vat_rate]" value="${rate}">
                    <input type="hidden" name="items[${itemCounter}][description]" value="${notes}">
                    <input type="hidden" name="items[${itemCounter}][purchase_total_cost]" value="${purchaseTotalCost > 0 ? purchaseTotalCost.toFixed(2) : base.toFixed(2)}">
                    <div class="fw-bold"><span class="badge bg-success me-1">Inventory</span>${itemName}</div>
                    <small class="text-muted">${notes || ''}</small>
                </td>
                <td><input type="number" class="form-control item-pack-quantity" name="items[${itemCounter}][pack_quantity]" value="${packQuantity.toFixed(2)}" step="0.01" min="0.01" data-pack-size="${packSize}"></td>
                <td>
                    <input type="number" class="form-control item-pack-cost" name="items[${itemCounter}][pack_cost]" value="${packCost.toFixed(2)}" step="0.01" min="0" data-pack-size="${packSize}">
                    <input type="hidden" class="item-quantity" name="items[${itemCounter}][quantity]" value="${qty.toFixed(2)}">
                    <input type="hidden" class="item-cost" name="items[${itemCounter}][unit_cost]" value="${cost.toFixed(2)}"
                           data-original-price="${originalPrice}" data-original-currency="${functionalCurrency}">
                </td>
                <td><span class="received-units-display">${qty.toFixed(2)}</span></td>
                <td><span class="unit-cost-display">${cost.toFixed(2)}</span></td>
                <td><small class="text-muted">${vatDisplay}</small></td>
                <td><span class="item-total">${total.toFixed(2)}</span></td>
                <td><button type="button" class="btn btn-outline-danger btn-sm remove-item"><i class="bx bx-trash"></i></button></td>
            </tr>`;
        $('#items-tbody').append(row);
        $('#itemModal').modal('hide');
        itemCounter++;
        calculateTotals();
    }

    function calculateTotals(){
        let subtotal = 0, vatAmount = 0;
        $('#items-tbody tr').each(function(){
            const qty = parseFloat($(this).find('.item-quantity').val()) || 0;
            const cost = parseFloat($(this).find('.item-cost').val()) || 0;
            const type = $(this).find('input[name*="[vat_type]"]').val();
            const rate = parseFloat($(this).find('input[name*="[vat_rate]"]').val()) || 0;
            const base = qty * cost;
            let vat = 0;
            let netAmount = 0;
            
            if (type === 'no_vat') {
                vat = 0;
                netAmount = base;
            } else if (type === 'exclusive') {
                vat = base * (rate/100);
                netAmount = base; // For exclusive, unit price is already net
            } else if (type === 'inclusive' && rate > 0) {
                vat = base * (rate/(100+rate));
                netAmount = base - vat; // Net amount = gross - VAT
            }
            
            subtotal += netAmount;
            vatAmount += vat;
        });
        const discount = parseFloat($('#discount_amount').val()) || 0;
        const total = Math.max(0, subtotal + vatAmount - discount);
        $('#subtotal').text(subtotal.toFixed(2));
        $('#subtotal-input').val(subtotal.toFixed(2));
        if (vatAmount > 0) { $('#vat-row').show(); $('#vat-amount').text(vatAmount.toFixed(2)); $('#vat-amount-input').val(vatAmount.toFixed(2)); }
        else { $('#vat-row').hide(); $('#vat-amount-input').val('0'); }
        $('#total-amount').text(total.toFixed(2));
        $('#total-amount-input').val(total.toFixed(2));
    }

    let cashPurchaseSubmitting = false;
    $('#cash-purchase-form').submit(async function(e){
        if (cashPurchaseSubmitting) return;
        e.preventDefault();
        if ($('#items-tbody tr').length === 0) {
            Swal.fire('Error','Please add at least one item','error');
            return;
        }
        if ($('#payment_method').val()==='bank' && !$('#bank_account_id').val()){
            Swal.fire('Error','Please select a bank account','error');
            return;
        }
        cashPurchaseSubmitting = true;
        await window.collapseLargeLineItems(this, $('#items-tbody'));
        this.submit();
    });

    // Add Supplier Modal logic
    $('#open-add-supplier').on('click', function(){
        $('#add-supplier-errors').addClass('d-none').empty();
        $('#as_name, #as_phone, #as_email, #as_address').val('');
        $('#addSupplierModal').modal('show');
    });

    $('#save-supplier-btn').on('click', function(){
        // Normalize phone input client-side before sending
        function normalizePhoneClient(phone){
            let p = (phone || '').replace(/[^0-9+]/g, '');
            if (p.startsWith('+255')) { p = '255' + p.slice(4); }
            else if (p.startsWith('0')) { p = '255' + p.slice(1); }
            else if (/^\d{9}$/.test(p)) { p = '255' + p; }
            return p;
        }
        const payload = {
            name: $('#as_name').val().trim(),
            phone: normalizePhoneClient($('#as_phone').val().trim()),
            email: $('#as_email').val().trim(),
            address: $('#as_address').val().trim(),
            status: $('#as_status').val(),
            _token: $('meta[name="csrf-token"]').attr('content') || $('input[name="_token"]').val()
        };
        if (!payload.name) {
            $('#add-supplier-errors').removeClass('d-none').html('<div>Name is required.</div>');
            return;
        }
        const btn = $(this);
        btn.prop('disabled', true).text('Saving...');
        $.ajax({
            url: '{{ route('accounting.suppliers.store') }}',
            method: 'POST',
            data: payload,
            headers: { 'Accept': 'application/json' },
        }).done(function(res){
            // Append and select the new supplier
            const id = res?.supplier?.id;
            const label = (res?.supplier?.name || 'Supplier') + (res?.supplier?.phone ? (' - ' + res.supplier.phone) : '');
            if (id) {
                const newOption = new Option(label, id, true, true);
                $('#supplier_id').append(newOption).trigger('change');
            }
            $('#addSupplierModal').modal('hide');
            Swal.fire('Success','Supplier created','success');
        }).fail(function(xhr){
            let msg = 'Failed to create supplier';
            if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                const errors = xhr.responseJSON.errors;
                const list = Object.values(errors).flat().map(e=>`<div>${e}</div>`).join('');
                $('#add-supplier-errors').removeClass('d-none').html(list);
            } else {
                $('#add-supplier-errors').removeClass('d-none').text((xhr.responseJSON && xhr.responseJSON.message) || msg);
            }
        }).always(function(){
            btn.prop('disabled', false).html('<i class="bx bx-save me-1"></i>Save Supplier');
        });
    });
});
</script>
@endpush
@endsection

