@extends('layouts.main')

@section('title', isset($prefill) ? ('Create Purchase Invoice — From ' . ($prefill->grn_number ?? ('GRN-' . str_pad($prefill->id ?? 0, 6, '0', STR_PAD_LEFT)))) : 'Create Purchase Invoice')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Purchase Management', 'url' => route('purchases.index'), 'icon' => 'bx bx-purchase-tag'],
            ['label' => 'Purchase Invoices', 'url' => route('purchases.purchase-invoices.index'), 'icon' => 'bx bx-receipt'],
            ['label' => isset($prefill) ? ('From ' . ($prefill->grn_number ?? ('GRN-' . str_pad($prefill->id ?? 0, 6, '0', STR_PAD_LEFT)))) : 'Create', 'url' => '#', 'icon' => 'bx bx-plus']
        ]" />
 <h6 class="mb-0 text-uppercase">CREATE PURCHASE INVOICE {{ isset($prefill) ? ('FROM ' . ($prefill->grn_number ?? ('GRN-' . str_pad($prefill->id ?? 0, 6, '0', STR_PAD_LEFT)))) : 'Create' }}</h6>
 <hr />
        <div class="card">
            <div class="card-body">
                <form id="invoice-form" method="POST" action="{{ route('purchases.purchase-invoices.store') }}" enctype="multipart/form-data">
                    @csrf
                    @if(isset($prefill))
                        <input type="hidden" name="grn_id" value="{{ request('grn_id') }}">
                    @endif
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Supplier <span class="text-danger">*</span></label>
                            <select name="supplier_id" class="form-select select2-single" required>
                                <option value="">Select supplier</option>
                                @foreach($suppliers as $s)
                                <option value="{{ $s->id }}" {{ (string)old('supplier_id', optional(optional($prefill->purchaseOrder ?? null)->supplier ?? null)->id ?? '') === (string)$s->id ? 'selected' : '' }}>{{ $s->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Invoice # <span class="text-danger">*</span></label>
                            <input type="text" name="invoice_number" class="form-control" value="{{ old('invoice_number', $suggestedInvoiceNumber ?? '') }}" required>
                        </div>
                        @php
                            $defaultInvoiceDueDays = (int) \App\Models\SystemSetting::getValue('inventory_default_invoice_due_days', 30);
                        @endphp
                        <div class="col-md-3">
                            <label class="form-label">Invoice Date <span class="text-danger">*</span></label>
                            <input type="date" name="invoice_date" id="invoice_date" class="form-control" value="{{ old('invoice_date', now()->toDateString()) }}" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Due Date</label>
                            <input type="date" name="due_date" id="due_date" class="form-control" value="{{ old('due_date', now()->addDays($defaultInvoiceDueDays)->toDateString()) }}">
                            <input type="hidden" name="payment_days" id="payment_days" value="{{ $defaultInvoiceDueDays }}">
                        </div>
                    </div>


                       <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="grn_id" class="form-label">GRN Selection</label>
                                <select class="form-select select2-single" id="grn_id" name="grn_id">
                                    <option value="">Select GRN (Optional)</option>
                                    {{-- GRN selection removed to avoid undefined $grns. Use prefill via ?grn_id=... --}}
                                </select>
                                <small class="text-muted">Only unconverted GRNs are shown</small>
                                <div id="order-loading" class="mt-2" style="display: none;">
                                    <small class="text-info"><i class="bx bx-loader bx-spin me-1"></i>Loading GRN details...</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            @php
                                $functionalCurrency = \App\Models\SystemSetting::getValue('functional_currency', auth()->user()->company->functional_currency ?? 'TZS');
                            @endphp
                            <div class="mb-3">
                                <label for="currency" class="form-label">Currency</label>
                                <select class="form-select select2-single" id="currency" name="currency">
                                    @if(isset($currencies) && $currencies->isNotEmpty())
                                        @foreach($currencies as $currency)
                                            <option value="{{ $currency->currency_code }}" 
                                                    {{ old('currency', $functionalCurrency) == $currency->currency_code ? 'selected' : '' }}>
                                                {{ $currency->currency_name ?? $currency->currency_code }} ({{ $currency->currency_code }})
                                            </option>
                                        @endforeach
                                    @else
                                        <option value="{{ $functionalCurrency }}" selected>{{ $functionalCurrency }}</option>
                                    @endif
                                </select>
                                <small class="text-muted">Currencies from FX RATES MANAGEMENT</small>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="exchange_rate" class="form-label">Exchange Rate</label>
                                <div class="input-group">
                                    <input type="number" class="form-control" id="exchange_rate" name="exchange_rate" 
                                           value="1.000000" step="0.000001" min="0.000001" placeholder="1.000000">
                                    <button type="button" class="btn btn-outline-secondary" id="fetch-rate-btn">
                                        <i class="bx bx-refresh"></i>
                                    </button>
                                </div>
                                <small class="text-muted">Rate relative to TZS</small>
                                <div id="rate-info" class="mt-1" style="display: none;">
                                    <small class="text-info">
                                        <i class="bx bx-info-circle"></i>
                                        <span id="rate-source">Rate fetched from API</span>
                                    </small>
                                </div>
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
                                            <th width="25%">Item</th>
                                            <th width="12%">Pack Qty</th>
                                            <th width="12%">Pack Cost</th>
                                            <th width="10%">Units</th>
                                            <th width="10%">Unit Cost</th>
                                            <th width="12%">VAT</th>
                                            <th width="10%">Total</th>
                                            <th width="10%">Action</th>
                                            <th width="5%"></th>
                                </tr>
                            </thead>
                                    <tbody id="items-tbody">
                                        @php $rowIndex = 0; @endphp
                                        @if(isset($prefill) && $prefill->items && $prefill->items->count())
                                            @foreach($prefill->items as $pi)
                                                @php
                                                    $rowIndex++;
                                                    $invItem = $pi->inventoryItem;
                                                    $packSize = max((float)($invItem->pack_size ?? 1), 0.0001);
                                                    $itemName = optional($invItem)->name ?? '-';
                                                    $itemCode = optional($invItem)->code ?? '';
                                                    $unitsReceived = (float)($pi->quantity_received ?? 0);
                                                    $unitCostVal = (float)($pi->unit_cost ?? 0);
                                                    $packQtyVal = $packSize > 0 ? $unitsReceived / $packSize : $unitsReceived;
                                                    $packCostVal = $unitCostVal * $packSize;
                                                    $qtyVal = number_format($unitsReceived, 2, '.', '');
                                                    $packQtyDisplay = number_format($packQtyVal, 2, '.', '');
                                                    $packCostDisplay = number_format($packCostVal, 2, '.', '');
                                                    $priceVal = number_format($unitCostVal, 2, '.', '');
                                                    $vatType = $pi->vat_type ?? 'no_vat';
                                                    $vatRate = (float)($pi->vat_rate ?? 0);
                                                    $subtotal = (float)$qtyVal * (float)$priceVal;
                                                    if ($vatType === 'inclusive') {
                                                        $vatAmount = $vatRate > 0 ? $subtotal * ($vatRate / (100 + $vatRate)) : 0;
                                                        $lineTotal = $subtotal;
                                                    } elseif ($vatType === 'exclusive') {
                                                        $vatAmount = $vatRate > 0 ? $subtotal * ($vatRate / 100) : 0;
                                                        $lineTotal = $subtotal + $vatAmount;
                                                    } else { $vatAmount = 0; $lineTotal = $subtotal; }
                                                @endphp
                                                <tr data-row-id="{{ $rowIndex }}">
                                                    <td>
                                                        <strong>{{ $itemName }}</strong><br>
                                                        <small class="text-muted">{{ $itemCode }}</small>
                                                        <input type="hidden" name="items[{{ $rowIndex }}][inventory_item_id]" value="{{ $pi->inventory_item_id }}">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][grn_item_id]" value="{{ $pi->id }}">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][vat_type]" value="{{ $vatType }}">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][vat_rate]" value="{{ $vatRate }}">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][vat_amount]" value="{{ number_format($vatAmount, 2, '.', '') }}">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][discount_type]" value="">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][discount_rate]" value="0">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][discount_amount]" value="0">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][line_total]" value="{{ number_format($lineTotal, 2, '.', '') }}">
                                                        <input type="hidden" name="items[{{ $rowIndex }}][notes]" value="">
                                                    </td>
                                                    <td>
                                                        <input type="number" class="form-control item-pack-quantity" name="items[{{ $rowIndex }}][pack_quantity]" value="{{ $packQtyDisplay }}" step="0.01" min="0.01" data-row="{{ $rowIndex }}" data-pack-size="{{ $packSize }}">
                                                    </td>
                                                    <td>
                                                        <input type="number" class="form-control item-pack-cost" name="items[{{ $rowIndex }}][pack_cost]" value="{{ $packCostDisplay }}" step="0.01" min="0" data-row="{{ $rowIndex }}" data-pack-size="{{ $packSize }}">
                                                        <input type="hidden" class="item-quantity" name="items[{{ $rowIndex }}][quantity]" value="{{ $qtyVal }}" data-row="{{ $rowIndex }}">
                                                        <input type="hidden" class="item-price" name="items[{{ $rowIndex }}][unit_cost]" value="{{ $priceVal }}" data-row="{{ $rowIndex }}">
                                                    </td>
                                                    <td><span class="received-units-display">{{ $qtyVal }}</span></td>
                                                    <td><span class="unit-cost-display">{{ $priceVal }}</span></td>
                                                    <td>
                                                        <small class="text-muted vat-display">{{ $vatType === 'no_vat' ? 'No VAT' : (($vatType === 'exclusive' ? 'Exclusive' : 'Inclusive') . ' (' . $vatRate . '%) - ' . number_format($vatAmount, 2)) }}</small>
                                                    </td>
                                                    <td>
                                                        <span class="item-total">{{ number_format($lineTotal, 2) }}</span>
                                                    </td>
                                                    <td>
                                                        <button type="button" class="btn btn-outline-danger btn-sm remove-item"><i class="bx bx-trash"></i></button>
                                                    </td>
                                                    <td></td>
                                                </tr>
                                            @endforeach
                                        @endif
                            </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colspan="6" class="text-end"><strong>Subtotal (Without VAT):</strong></td>
                                            <td><strong id="subtotal">0.00</strong></td>
                                            <td></td>
                                            <td></td>
                                        </tr>
                                        <input type="hidden" name="subtotal" id="subtotal-input" value="0">
                                        <tr id="vat-row" style="display: none;">
                                            <td colspan="6" class="text-end"><strong>VAT Amount:</strong></td>
                                            <td><strong id="vat-amount">0.00</strong></td>
                                            <td></td>
                                    <td></td>
                                </tr>
                                        <input type="hidden" name="vat_amount" id="vat-amount-input" value="0">
                                        <input type="hidden" name="withholding_tax_amount" id="withholding-tax-amount-input" value="0">
                                        <tr>
                                            <td colspan="6" class="text-end"><strong>Discount:</strong></td>
                                            <td>
                                                <input type="number" class="form-control" id="discount_amount" name="discount_amount" 
                                                       value="0" step="0.01" min="0" placeholder="0.00">
                                            </td>
                                            <td></td>
                                            <td></td>
                                        </tr>
                                        <tr class="table-info">
                                            <td colspan="6" class="text-end"><strong>Total Amount:</strong></td>
                                            <td><strong id="total-amount">0.00</strong></td>
                                            <td></td>
                                    <td></td>
                                </tr>
                                        <input type="hidden" name="total_amount" id="total-amount-input" value="0">
                                    </tfoot>
                        </table>
                            </div>
                        </div>
                    </div>

                    <!-- Notes, Terms, Attachment -->
                    <div class="row mt-4">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="notes" class="form-label">Notes</label>
                                <textarea class="form-control" id="notes" name="notes" rows="4" 
                                          placeholder="Additional notes for this invoice..."></textarea>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="terms_conditions" class="form-label">Terms & Conditions</label>
                                <textarea class="form-control" id="terms_conditions" name="terms_conditions" rows="4" 
                                          placeholder="Terms and conditions..."></textarea>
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
                                <small class="text-muted">Upload supplier invoice, receipt, or related document (PDF or image, max 5MB).</small>
                            </div>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="d-flex gap-2 justify-content-end">
                        <a href="{{ route('purchases.purchase-invoices.index') }}" class="btn btn-outline-secondary">
                            <i class="bx bx-x me-1"></i>Cancel
                        </a>
                        <button type="submit" class="btn btn-primary" id="submit-btn">
                            <i class="bx bx-check me-1"></i>Create Purchase Invoice
                        </button>
                        <!-- Optional CSV helpers for very large invoices -->
                        <button type="button" class="btn btn-outline-success" id="export-csv-btn" style="display: none;">
                            <i class="bx bx-download me-1"></i>Export CSV
                        </button>
                        <a href="#" class="btn btn-outline-primary" id="import-csv-btn" style="display: none;">
                            <i class="bx bx-upload me-1"></i>Import CSV
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
                                        @error('payment_terms') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>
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
                <input type="hidden" id="modal_item_type" value="inventory">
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
                            <input type="hidden" id="modal_unit_price" value="0">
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
                                <option value="no_vat" {{ get_default_vat_type() == 'no_vat' ? 'selected' : '' }}>No VAT</option>
                                <option value="inclusive" {{ get_default_vat_type() == 'inclusive' ? 'selected' : '' }}>Inclusive</option>
                                <option value="exclusive" {{ get_default_vat_type() == 'exclusive' ? 'selected' : '' }}>Exclusive</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="modal_vat_rate" class="form-label">VAT Rate (%)</label>
                            <input type="number" class="form-control" id="modal_vat_rate" value="{{ get_default_vat_rate() }}" step="0.01" min="0">
                        </div>
                    </div>
                </div>
                
                <!-- Expiry Date Fields (shown only for items that track expiry) -->
                <div id="expiry-fields" class="row" style="display: none;">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="modal_expiry_date" class="form-label">Expiry Date</label>
                            <input type="date" class="form-control" id="modal_expiry_date">
                            <small class="text-muted">Required for items that track expiry</small>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="modal_batch_number" class="form-label">Batch Number</label>
                            <input type="text" class="form-control" id="modal_batch_number" placeholder="Optional batch number">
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

<!-- Import CSV Modal -->
<div class="modal fade" id="importCsvModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Import Purchase Invoice Items from CSV</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="csv_file" class="form-label">CSV File <span class="text-danger">*</span></label>
                    <input type="file" class="form-control" id="csv_file" name="csv_file" accept=".csv,.txt" required>
                    <small class="text-muted">Upload the CSV file containing purchase invoice items</small>
                </div>
                <div class="alert alert-info">
                    <strong>Note:</strong> The invoice will be created first, then items will be imported in the background. You will be redirected to the invoice page once processing starts.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="start-import-btn">
                    <i class="bx bx-upload me-1"></i>Start Import
                </button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
@include('purchases.partials.ajax-item-modal-select2')
$(function(){
    if (window.jQuery) {
        $('#invoice-form').off('submit');
    }
});
$(document).ready(function() {
    let selectedModalItem = null;
    let isAddingItem = false;
    let itemCounter = {{ isset($prefill) && $prefill->items ? $prefill->items->count() : 0 }};

    // Initialize Select2
    $('.select2-single').select2({
        theme: 'bootstrap-5',
        width: '100%'
    });

    purchasesInitModalItemSelect2();

    function calculateModalPackValues() {
        const packSize = Math.max(parseFloat($('#modal_pack_size').val()) || 1, 0.0001);
        const packQuantity = parseFloat($('#modal_pack_quantity').val()) || 0;
        const packCost = parseFloat($('#modal_pack_cost').val()) || 0;
        const receivedUnits = packQuantity * packSize;
        const unitCost = packSize > 0 ? (packCost / packSize) : 0;

        $('#modal_received_units').val(receivedUnits.toFixed(2));
        $('#modal_quantity').val(receivedUnits.toFixed(2));
        $('#modal_unit_price').val(unitCost.toFixed(2));

        return { packSize, packQuantity, packCost, receivedUnits, unitCost };
    }

    function applyModalItemData(data) {
        selectedModalItem = data || null;
        if (!data || !data.id) {
            return;
        }

        const packSize = Math.max(parseFloat(data.pack_size) || 1, 0.0001);
        const baseUnitCost = parseFloat(data.price) || 0;
        const defaultPackCost = parseFloat(data.pack_cost) || (baseUnitCost * packSize);

        $('#modal_pack_size').val(packSize);
        $('#modal_pack_cost').val(defaultPackCost.toFixed(2));
        calculateModalPackValues();

        const invoiceCurrency = getCurrentInvoiceCurrency();
        const exchangeRate = getCurrentExchangeRate();
        const convertedPackCost = convertItemPrice(defaultPackCost, invoiceCurrency, exchangeRate);
        $('#modal_pack_cost').val(convertedPackCost.toFixed(2));
        calculateModalPackValues();

        $('#modal_unit_price').data('original-price', baseUnitCost);
        $('#modal_unit_price').data('original-currency', functionalCurrency);

        $('#modal_vat_rate').val(data.vat_rate);
        $('#modal_vat_type').val(data.vat_type);

        if (data.track_expiry) {
            $('#expiry-fields').show();
            $('#modal_expiry_date').prop('required', true);
        } else {
            $('#expiry-fields').hide();
            $('#modal_expiry_date').prop('required', false);
            $('#modal_expiry_date').val('');
            $('#modal_batch_number').val('');
        }

        $('#modal_quantity').removeAttr('max');
        calculateModalLineTotal();
    }

    // Add item button click
    $('#add-item').click(function() {
        $('#itemModal').modal('show');
        resetModalForm();
    });

    $('#modal_item_id').on('select2:select', function(e) {
        applyModalItemData(e.params.data);
    });

    $('#modal_item_id').on('select2:clear', function() {
        selectedModalItem = null;
        $('#expiry-fields').hide();
        $('#modal_expiry_date').prop('required', false);
    });


    // For purchasing, no validation against current stock
    // Note: Quantity change handler is now handled above to support purchase total cost calculation

    $('#modal_pack_quantity, #modal_pack_cost').on('input change', function() {
        const purchaseTotalCost = parseFloat($('#modal_purchase_total_cost').val()) || 0;
        const fieldId = $(this).attr('id');

        // Manual pack cost entry clears purchase total so the two don't fight
        if (fieldId === 'modal_pack_cost' && purchaseTotalCost > 0) {
            $('#modal_purchase_total_cost').val('');
        }

        // Pack qty change with a purchase total set → re-derive pack cost
        if (fieldId === 'modal_pack_quantity' && purchaseTotalCost > 0) {
            calculateUnitCostFromPurchaseTotal();
            return;
        }

        calculateModalPackValues();
        calculateModalLineTotal();
    });

    // Calculate modal line total on input change
    $('#modal_vat_rate, #modal_vat_type').on('input change', function() {
        calculateModalLineTotal();
    });

    // Handle discount type change
    // Removed discount type change handler

    // Add item button in modal
    $('#add-item-btn').on('click', function() {
        addItemToTable();
    });

    // Remove item
    $(document).on('click', '.remove-item', function() {
        $(this).closest('tr').remove();
        calculateTotals();
        updateButtonsBasedOnItemCount();
    });

    // Recalculate on input change
    $(document).on('input', '.item-pack-quantity, .item-pack-cost, #discount_amount', function() {
        const row = $(this).data('row');
        if (row) {
            updateRowTotal(row);
        }
        calculateTotals();
    });

    // Handle payment terms change
    $('#payment_terms').change(function() {
        const terms = $(this).val();
        let days = 30;
        
        switch(terms) {
            case 'immediate':
                days = 0;
                break;
            case 'net_15':
                days = 15;
                break;
            case 'net_30':
                days = 30;
                break;
            case 'net_45':
                days = 45;
                break;
            case 'net_60':
                days = 60;
                break;
            case 'custom':
                // Keep current value for custom
                return;
        }
        
        $('#payment_days').val(days);
        updateDueDate();
    });

    // Update due date when invoice date or payment days change
    $('#invoice_date, #payment_days').change(function() {
        updateDueDate();
    });


    // Form submission
    // Removed custom AJAX submit to allow normal form submit
    // $('#invoice-form').submit(function(e) {
    //         e.preventDefault();
        
    //     if ($('#items-tbody tr').length === 0) {
    //         Swal.fire('Error', 'Please add at least one item to the invoice', 'error');
    //         return;
    //     }

    //     const formData = new FormData(this);
    //     const submitBtn = $('#submit-btn');
        
    //     // Debug: Log form data
    //     console.log('Form data being sent:');
    //     console.log('Form action:', this.action);
    //     console.log('Form method:', this.method);
    //     console.log('Items count:', $('#items-tbody tr').length);
        
    //     for (let [key, value] of formData.entries()) {
    //         console.log(key + ': ' + value);
    //     }
        
    //     submitBtn.prop('disabled', true).html('<i class="spinner-border spinner-border-sm me-1"></i>Creating...');

    //     $.ajax({
    //         url: '{{ route("purchases.purchase-invoices.store") }}',
    //         type: 'POST',
    //         data: formData,
    //         processData: false,
    //         contentType: false,
    //         success: function(response) {
    //             console.log('Success response:', response);
    //             if (response.success) {
    //                 Swal.fire({
    //                     title: 'Success!',
    //                     text: response.message,
    //                     icon: 'success',
    //                     confirmButtonText: 'OK'
    //                 }).then(() => {
    //                     if (response.redirect_url) {
    //                         window.location.href = response.redirect_url;
    //                     } else {
    //                         window.location.href = '{{ route("purchases.purchase-invoices.index") }}';
    //                     }
    //                 });
    //             } else {
    //                 Swal.fire('Error', response.message, 'error');
    //             }
    //         },
    //         error: function(xhr) {
    //             console.log('Error response:', xhr);
    //             console.log('Status:', xhr.status);
    //             console.log('Response:', xhr.responseText);
                
    //             if (xhr.status === 422) {
    //                 const errors = xhr.responseJSON?.errors;
    //                 console.log('Validation errors:', errors);
    //                 displayValidationErrors(errors);
    //                 Swal.fire('Validation Error', 'Please check the form for errors', 'error');
    //             } else if (xhr.status === 500) {
    //                 console.error('Server error:', xhr.responseText);
    //                 Swal.fire('Server Error', 'An internal server error occurred. Please try again later.', 'error');
    //             } else {
    //                 console.error('Unexpected error:', xhr.status, xhr.responseText);
    //                 Swal.fire('Error', 'Something went wrong. Please try again.', 'error');
    //             }
    //         },
    //         complete: function() {
    //             submitBtn.prop('disabled', false).html('<i class="bx bx-check me-1"></i>Create Invoice');
    //         }
    //     });
    // });

function updateDueDate() {
        const invoiceDate = $('#invoice_date').val();
        const paymentDays = parseInt($('#payment_days').val()) || 0;
    
    if (invoiceDate) {
            const dueDate = new Date(invoiceDate);
        dueDate.setDate(dueDate.getDate() + paymentDays);
        $('#due_date').val(dueDate.toISOString().split('T')[0]);
    }
}

    function resetModalForm() {
        selectedModalItem = null;
        $('#modal_item_type').val('inventory').trigger('change');
        $('#modal_item_id').val(null).trigger('change');
        $('#modal_pack_quantity').val(1);
        $('#modal_pack_size').val(1);
        $('#modal_pack_cost').val('');
        $('#modal_received_units').val(1);
        $('#modal_quantity').val(1);
        $('#modal_unit_price').val('');
        $('#modal_purchase_total_cost').val('');
        $('#modal_vat_rate').val('{{ get_default_vat_rate() }}');
        $('#modal_vat_type').val('{{ get_default_vat_type() }}');
        $('#modal_notes').val('');
        $('#modal_expiry_date').val('');
        $('#modal_batch_number').val('');
        $('#expiry-fields').hide();
        $('#modal-capitalize-threshold-info').hide();
        $('#modal-capitalize-details').hide();
        $('#modal-line-total').text('0.00');
    }

    function calculateModalLineTotal() {
        const packValues = calculateModalPackValues();
        const quantity = packValues.receivedUnits;
        const unitPrice = packValues.unitCost;
        const vatRate = parseFloat($('#modal_vat_rate').val()) || 0;
        const vatType = $('#modal_vat_type').val();

        let subtotal = quantity * unitPrice;
        let vatAmount = 0;
        let lineTotal = 0;

        if (vatType === 'no_vat') {
            vatAmount = 0;
            lineTotal = subtotal;
        } else if (vatType === 'exclusive') {
            vatAmount = subtotal * (vatRate / 100);
            lineTotal = subtotal + vatAmount;
        } else {
            // VAT inclusive
            vatAmount = subtotal * (vatRate / (100 + vatRate));
            lineTotal = subtotal;
        }
    
        // Update modal display
        $('#modal-line-total').text(lineTotal.toFixed(2));
    }
    
    // Derive pack cost (and unit cost) from purchase total cost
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

    // Handle purchase total cost change - calculate pack/unit cost (with debounce)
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

function addItemToTable() {
        if (isAddingItem) {
            return;
        }

        isAddingItem = true;
        const $addBtn = $('#add-item-btn');
        $addBtn.prop('disabled', true);

        const finishAddingItem = function() {
            isAddingItem = false;
            $addBtn.prop('disabled', false);
        };

        const itemType = 'inventory';
        const itemId = $('#modal_item_id').val();

        const itemName = selectedModalItem ? selectedModalItem.name : $('#modal_item_id option:selected').text();
        if (!itemId || !itemName) {
            Swal.fire('Error', 'Please select an inventory item', 'error');
            finishAddingItem();
            return;
        }
        
        const purchaseTotalCost = parseFloat($('#modal_purchase_total_cost').val()) || 0;
        // If purchase total is set, refresh pack/unit costs from it before reading values
        if (purchaseTotalCost > 0) {
            calculateUnitCostFromPurchaseTotal();
        }

        const packValues = calculateModalPackValues();
        const quantity = packValues.receivedUnits;
        let unitPrice = packValues.unitCost;
        let packQuantity = packValues.packQuantity;
        let packCost = packValues.packCost;
        const packSize = packValues.packSize;
        const vatRate = parseFloat($('#modal_vat_rate').val()) || 0;
        const vatType = $('#modal_vat_type').val();
        const notes = $('#modal_notes').val() || '';
        const expiryDate = itemType === 'inventory' ? $('#modal_expiry_date').val() : null;
        const batchNumber = itemType === 'inventory' ? $('#modal_batch_number').val() : null;

        if (purchaseTotalCost > 0 && packQuantity > 0) {
            packCost = purchaseTotalCost / packQuantity;
            unitPrice = quantity > 0 ? (purchaseTotalCost / quantity) : unitPrice;
        }

        let originalPrice = parseFloat($('#modal_unit_price').data('original-price')) || 0;
        if (!originalPrice && itemType === 'inventory' && selectedModalItem) {
            originalPrice = parseFloat(selectedModalItem.price) || unitPrice;
        }
        if (!originalPrice || isNaN(originalPrice)) {
            originalPrice = unitPrice;
        }

        if (packQuantity <= 0 || packCost <= 0 || isNaN(packQuantity) || isNaN(packCost)) {
            Swal.fire('Error', 'Please fill in pack quantity and pack cost correctly', 'error');
            finishAddingItem();
            return;
        }

        itemCounter++;
        const currentRowIndex = itemCounter;

        let subtotal = purchaseTotalCost > 0 ? purchaseTotalCost : (packQuantity * packCost);
        let vatAmount = 0;
        let lineTotal = 0;

        if (vatType === 'no_vat') {
            vatAmount = 0;
            lineTotal = subtotal;
        } else if (vatType === 'exclusive') {
            vatAmount = subtotal * (vatRate / 100);
            lineTotal = subtotal + vatAmount;
        } else {
            // VAT inclusive
            vatAmount = subtotal * (vatRate / (100 + vatRate));
            lineTotal = subtotal;
        }
    
        // Ensure all values are numbers before using toFixed
        const unitPriceFixed = (isNaN(unitPrice) ? 0 : unitPrice).toFixed(2);
        const originalPriceFixed = (isNaN(originalPrice) ? 0 : originalPrice).toFixed(2);
        const vatAmountFixed = (isNaN(vatAmount) ? 0 : vatAmount).toFixed(2);
        const lineTotalFixed = (isNaN(lineTotal) ? 0 : lineTotal).toFixed(2);
        const vatDisplay = vatType === 'no_vat' ? 'No VAT' : ((vatType === 'exclusive' ? 'Exclusive' : 'Inclusive') + ' (' + vatRate + '%) - ' + vatAmountFixed);

        const row = `
            <tr data-row-id="${currentRowIndex}" ${itemId ? `data-item-id="${itemId}"` : ''}>
                <td>
                    <input type="hidden" name="items[${currentRowIndex}][inventory_item_id]" value="${itemId || ''}">
                    <input type="hidden" name="items[${currentRowIndex}][item_name]" value="${itemName.replace(/"/g, '&quot;')}">
                    <input type="hidden" name="items[${currentRowIndex}][description]" value="${(notes || '').replace(/"/g, '&quot;')}">
                    <input type="hidden" name="items[${currentRowIndex}][vat_type]" value="${vatType}">
                    <input type="hidden" name="items[${currentRowIndex}][vat_rate]" value="${vatRate}">
                    <input type="hidden" name="items[${currentRowIndex}][discount_type]" value="percentage">
                    <input type="hidden" name="items[${currentRowIndex}][discount_rate]" value="0">
                    <input type="hidden" name="items[${currentRowIndex}][notes]" value="${(notes || '').replace(/"/g, '&quot;')}">
                    <input type="hidden" name="items[${currentRowIndex}][expiry_date]" value="${expiryDate || ''}">
                    <input type="hidden" name="items[${currentRowIndex}][batch_number]" value="${batchNumber || ''}">
                    <input type="hidden" name="items[${currentRowIndex}][line_total]" value="${lineTotal}">
                    <input type="hidden" name="items[${currentRowIndex}][vat_amount]" value="${vatAmount}">
                    <input type="hidden" name="items[${currentRowIndex}][purchase_total_cost]" value="${purchaseTotalCost > 0 ? purchaseTotalCost.toFixed(2) : subtotal.toFixed(2)}">
                    <div class="fw-bold">
                        <span class="badge bg-success me-1">Inventory</span>
                        ${itemName}
                    </div>
                    <small class="text-muted">${notes || ''}</small>
                </td>
                <td>
                    <input type="number" class="form-control item-pack-quantity"
                           name="items[${currentRowIndex}][pack_quantity]" value="${packQuantity.toFixed(2)}"
                           step="0.01" min="0.01" data-row="${currentRowIndex}" data-pack-size="${packSize}">
                </td>
                <td>
                    <input type="number" class="form-control item-pack-cost"
                           name="items[${currentRowIndex}][pack_cost]" value="${packCost.toFixed(2)}"
                           step="0.01" min="0" data-row="${currentRowIndex}" data-pack-size="${packSize}">
                    <input type="hidden" class="item-quantity" name="items[${currentRowIndex}][quantity]" value="${quantity.toFixed(2)}" data-row="${currentRowIndex}">
                    <input type="hidden" class="item-price" name="items[${currentRowIndex}][unit_cost]" value="${unitPrice.toFixed(2)}" data-row="${currentRowIndex}">
                </td>
                <td><span class="received-units-display">${quantity.toFixed(2)}</span></td>
                <td><span class="unit-cost-display">${unitPrice.toFixed(2)}</span></td>
                <td>
                    <small class="text-muted vat-display">${vatDisplay}</small>
                </td>
                <td>
                    <span class="item-total">${lineTotalFixed}</span>
                </td>
                <td>
                    <button type="button" class="btn btn-outline-danger btn-sm remove-item">
                        <i class="bx bx-trash"></i>
                    </button>
                </td>
                <td></td>
            </tr>
        `;

        $('#items-tbody').append(row);
        resetModalForm();
        $('#itemModal').modal('hide');
        calculateTotals();
        updateButtonsBasedOnItemCount();
        finishAddingItem();
    }

    function updateRowTotal(row) {
        const tr = $(`tr[data-row-id="${row}"]`);
        const packSize = Math.max(parseFloat(tr.find('.item-pack-quantity').data('pack-size')) || 1, 0.0001);
        const packQuantity = parseFloat(tr.find(`input[name="items[${row}][pack_quantity]"]`).val()) || 0;
        const packCost = parseFloat(tr.find(`input[name="items[${row}][pack_cost]"]`).val()) || 0;
        const quantity = packQuantity * packSize;
        const unitPrice = packSize > 0 ? (packCost / packSize) : 0;

        tr.find(`input[name="items[${row}][quantity]"]`).val(quantity.toFixed(2));
        tr.find(`input[name="items[${row}][unit_cost]"]`).val(unitPrice.toFixed(2));
        tr.find('.received-units-display').text(quantity.toFixed(2));
        tr.find('.unit-cost-display').text(unitPrice.toFixed(2));
        const itemVatType = tr.find(`input[name="items[${row}][vat_type]"]`).val();
        const itemVatRate = parseFloat(tr.find(`input[name="items[${row}][vat_rate]"]`).val()) || 0;

        let subtotal = packQuantity * packCost;
        let vatAmount = 0;
        let lineTotal = 0;

        if (itemVatType === 'no_vat') {
            vatAmount = 0;
            lineTotal = subtotal;
        } else if (itemVatType === 'exclusive') {
            vatAmount = subtotal * (itemVatRate / 100);
            lineTotal = subtotal + vatAmount;
        } else {
            vatAmount = subtotal * (itemVatRate / (100 + itemVatRate));
            lineTotal = subtotal;
        }

        // Update the line total display
        const lineTotalFixed = (isNaN(lineTotal) ? 0 : lineTotal).toFixed(2);
        const vatAmountFixed = (isNaN(vatAmount) ? 0 : vatAmount).toFixed(2);
        tr.find('.item-total').text(lineTotalFixed);
        tr.find(`input[name="items[${row}][line_total]"]`).val(lineTotal);
        tr.find(`input[name="items[${row}][vat_amount]"]`).val(vatAmount);
        
        // Update VAT display
        const vatDisplay = itemVatType === 'no_vat' ? 'No VAT' : ((itemVatType === 'exclusive' ? 'Exclusive' : 'Inclusive') + ' (' + itemVatRate + '%) - ' + vatAmountFixed);
        tr.find('small.vat-display').text(vatDisplay);
    }

function calculateTotals() {
        let subtotal = 0;
        let vatAmount = 0;

        $('#items-tbody tr').each(function() {
            const quantity = parseFloat($(this).find('.item-quantity').val()) || 0;
            const unitPrice = parseFloat($(this).find('.item-price').val()) || 0;
            const itemVatType = $(this).find('input[name*="[vat_type]"]').val();
            const itemVatRate = parseFloat($(this).find('input[name*="[vat_rate]"]').val()) || 0;

            const rowSubtotal = quantity * unitPrice;
            let rowVatAmount = 0;
            let rowNetAmount = 0; // Net amount without VAT

            if (itemVatType === 'no_vat') {
                rowVatAmount = 0;
                rowNetAmount = rowSubtotal;
            } else if (itemVatType === 'exclusive') {
                rowVatAmount = rowSubtotal * (itemVatRate / 100);
                rowNetAmount = rowSubtotal; // For exclusive, unit price is already net
            } else {
                // For inclusive VAT, extract VAT to get net amount
                rowVatAmount = rowSubtotal * (itemVatRate / (100 + itemVatRate));
                rowNetAmount = rowSubtotal - rowVatAmount; // Net amount = gross - VAT
            }

            subtotal += rowNetAmount; // Add net amount to subtotal
            vatAmount += rowVatAmount;
        });

        // Withholding tax calculation removed - no UI elements exist for this
        let withholdingTaxAmount = 0;

        // Calculate total discount (from invoice-level discount)
        const totalDiscount = parseFloat($('#discount_amount').val()) || 0;
        
        // Calculate final total using line totals (handles all VAT types correctly)
        let lineTotalSum = 0;
        $('#items-tbody tr').each(function() {
            const lineTotal = parseFloat($(this).find('.item-total').text()) || 0;
            lineTotalSum += lineTotal;
        });
        
        const totalAmount = lineTotalSum - withholdingTaxAmount - totalDiscount;

        // Update displays - ensure all values are numbers
        const subtotalFixed = (isNaN(subtotal) ? 0 : subtotal).toFixed(2);
        const vatAmountFixed = (isNaN(vatAmount) ? 0 : vatAmount).toFixed(2);
        const totalAmountFixed = (isNaN(totalAmount) ? 0 : totalAmount).toFixed(2);
        
        $('#subtotal').text(subtotalFixed);
        $('#subtotal-input').val(subtotalFixed);
        
        if (vatAmount > 0) {
            $('#vat-row').show();
            $('#vat-amount').text(vatAmountFixed);
            $('#vat-amount-input').val(vatAmountFixed);
        } else {
            $('#vat-row').hide();
        }

        $('#total-amount').text(totalAmountFixed);
        $('#total-amount-input').val(totalAmountFixed);
    }

    function displayValidationErrors(errors) {
        // Clear previous errors
        $('.is-invalid').removeClass('is-invalid');
        $('.invalid-feedback').text('');

        // Check if errors object exists and has properties
        if (!errors || typeof errors !== 'object') {
            console.log('No validation errors to display or invalid errors object:', errors);
            return;
        }

        // Display new errors
        Object.keys(errors).forEach(field => {
            const input = $(`[name="${field}"]`);
            if (input.length) {
                input.addClass('is-invalid');
                input.siblings('.invalid-feedback').text(errors[field][0]);
            }
        });
    }

    // Get functional currency for exchange rate calculations
    const functionalCurrency = '{{ \App\Models\SystemSetting::getValue("functional_currency", auth()->user()->company->functional_currency ?? "TZS") }}';
    
    // Function to convert item price from functional currency to invoice currency
    function convertItemPrice(basePrice, invoiceCurrency, exchangeRate) {
        if (!basePrice || !invoiceCurrency || !exchangeRate) {
            return basePrice;
        }
        
        // If invoice currency is functional currency, no conversion needed
        if (invoiceCurrency === functionalCurrency) {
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
    
    // Function to get current invoice currency
    function getCurrentInvoiceCurrency() {
        return $('#currency').val() || functionalCurrency;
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
            // Auto-fetch exchange rate when currency changes (use invoice date if available)
            const invoiceDate = $('#invoice_date').val();
            fetchExchangeRate(selectedCurrency, invoiceDate);
        } else {
            $('#exchange_rate').prop('required', false);
            $('#exchange_rate').val('1.000000');
            $('#rate-info').hide();
        }
        
        // Convert all existing item prices when currency changes
        convertAllItemPrices();
    }
    
    // Function to convert all item prices in the table when currency/exchange rate changes
    function convertAllItemPrices() {
        const invoiceCurrency = getCurrentInvoiceCurrency();
        const exchangeRate = getCurrentExchangeRate();
        
        // Convert prices in existing rows
        $('input.item-price').each(function() {
            const $priceInput = $(this);
            const originalPrice = $priceInput.data('original-price');
            
            // If original price is stored, use it; otherwise use current value as base
            const basePrice = originalPrice || parseFloat($priceInput.val()) || 0;
            
            if (basePrice > 0) {
                const convertedPrice = convertItemPrice(basePrice, invoiceCurrency, exchangeRate);
                $priceInput.val(convertedPrice.toFixed(2));
                
                // Store original price if not already stored
                if (!originalPrice) {
                    $priceInput.data('original-price', basePrice);
                    $priceInput.data('original-currency', functionalCurrency);
                }
                
                // Update tooltip
                if (invoiceCurrency !== functionalCurrency && exchangeRate !== 1) {
                    const basePriceFixed = (isNaN(basePrice) ? 0 : basePrice).toFixed(2);
                    $priceInput.attr('title', 'Converted from ' + basePriceFixed + ' ' + functionalCurrency + ' at rate ' + exchangeRate);
                } else {
                    $priceInput.removeAttr('title');
                }
                
                // Recalculate row total
                const row = $priceInput.data('row');
                if (row !== undefined) {
                    updateRowTotal(row);
                }
            }
        });
        
        // Convert price in modal if item is selected
        if ($('#modal_item_id').val()) {
            const selectedOption = $('#modal_item_id').find('option:selected');
            if (selectedOption.val()) {
                const basePrice = parseFloat(selectedOption.data('price')) || 0;
                if (basePrice > 0) {
                    const convertedPrice = convertItemPrice(basePrice, invoiceCurrency, exchangeRate);
                    $('#modal_unit_price').val(convertedPrice.toFixed(2));
                    $('#modal_unit_price').data('original-price', basePrice);
                    
                    if (invoiceCurrency !== functionalCurrency && exchangeRate !== 1) {
                        const basePriceFixed = (isNaN(basePrice) ? 0 : basePrice).toFixed(2);
                        $('#modal_unit_price').attr('title', 'Converted from ' + basePriceFixed + ' ' + functionalCurrency + ' at rate ' + exchangeRate);
                    } else {
                        $('#modal_unit_price').removeAttr('title');
                    }
                }
            }
        }
        
        // Recalculate totals
        calculateTotals();
    }
    
    // Convert prices when exchange rate changes
    $('#exchange_rate').on('input change', function() {
        // Only convert if currency is not functional currency
        const invoiceCurrency = getCurrentInvoiceCurrency();
        if (invoiceCurrency !== functionalCurrency) {
            convertAllItemPrices();
        }
    });

    // Fetch exchange rate button
    $('#fetch-rate-btn').on('click', function() {
        const currency = $('#currency').val();
        fetchExchangeRate(currency);
    });

    // Function to fetch exchange rate from FX RATES MANAGEMENT
    function fetchExchangeRate(currency = null, invoiceDate = null) {
        currency = currency || $('#currency').val();
        invoiceDate = invoiceDate || $('#invoice_date').val() || new Date().toISOString().split('T')[0];
        
        if (!currency || currency === functionalCurrency) {
            $('#exchange_rate').val('1.000000');
            $('#rate-info').hide();
            return;
        }

        const btn = $('#fetch-rate-btn');
        const originalHtml = btn.html();
        const rateInput = $('#exchange_rate');
        
        // Show loading state
        btn.prop('disabled', true).html('<i class="bx bx-loader bx-spin"></i>');
        rateInput.prop('disabled', true);
        
        // Use the FX rates API endpoint with invoice date
        $.ajax({
            url: '{{ route("accounting.fx-rates.get-rate") }}',
            method: 'GET',
            data: {
                from_currency: currency,
                to_currency: functionalCurrency,
                date: invoiceDate, // Use invoice date instead of today
                rate_type: 'spot'
            },
            success: function(response) {
                if (response.success && response.rate) {
                    const rate = parseFloat(response.rate) || 0;
                    const rateFixed = (isNaN(rate) ? 0 : rate).toFixed(6);
                    rateInput.val(rateFixed);
                    const source = response.source || 'FX RATES MANAGEMENT';
                    $('#rate-source').text('Rate from ' + source + ' for ' + invoiceDate + ': 1 ' + currency + ' = ' + rateFixed + ' ' + functionalCurrency);
                    $('#rate-info').show();
                    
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
                        title: 'Rate updated: 1 ' + currency + ' = ' + rateFixed + ' ' + functionalCurrency
                    });
                } else {
                    console.warn('Exchange rate API returned unexpected format:', response);
                    // Try fallback
                    fetchExchangeRateFallback(currency, invoiceDate);
                }
            },
            error: function(xhr) {
                console.error('Failed to fetch exchange rate:', xhr);
                fetchExchangeRateFallback(currency, invoiceDate);
            },
            complete: function() {
                btn.prop('disabled', false).html(originalHtml);
                rateInput.prop('disabled', false);
            }
        });
    }
    
    // Fallback function to fetch rate from API if FX RATES MANAGEMENT doesn't have it
    function fetchExchangeRateFallback(currency, invoiceDate) {
        const rateInput = $('#exchange_rate');
        $.get('{{ route("api.exchange-rates.rate") }}', {
            from: currency,
            to: functionalCurrency
        })
        .done(function(response) {
            if (response.success && response.data && response.data.rate) {
                const rate = parseFloat(response.data.rate) || 0;
                const rateFixed = (isNaN(rate) ? 0 : rate).toFixed(6);
                rateInput.val(rateFixed);
                $('#rate-source').text('Rate fetched (fallback API) for ' + invoiceDate + ': 1 ' + currency + ' = ' + rateFixed + ' ' + functionalCurrency);
                $('#rate-info').show();
            }
        })
        .fail(function() {
            Swal.fire({
                icon: 'warning',
                title: 'Rate Fetch Failed',
                text: 'Please manually enter the exchange rate or add it to FX RATES MANAGEMENT.',
                timer: 3000,
                showConfirmButton: false
            });
        });
    }
    
    // Auto-fetch exchange rate when invoice date changes
    $('#invoice_date').on('change', function() {
        const currency = $('#currency').val();
        const invoiceDate = $(this).val();
        if (currency && currency !== functionalCurrency && invoiceDate) {
            fetchExchangeRate(currency, invoiceDate);
        }
    });

    // Handle sales order selection
    $('#grn_id').on('change', function() {
        const orderId = $(this).val();
        
        if (!orderId) {
            // Clear form if no order selected
            clearForm();
            return;
        }

        // Show loading state
        $(this).prop('disabled', true);
        $('#order-loading').show();
        
        // Fetch sales order details
        $.ajax({
            url: `{{ route('sales.invoices.sales-order-details', ':orderId') }}`.replace(':orderId', orderId),
            type: 'GET',
            success: function(response) {
                if (response.success) {
                    populateFormFromOrder(response.order);
                } else {
                    Swal.fire('Error', response.message, 'error');
                }
            },
            error: function(xhr) {
                Swal.fire('Error', 'Failed to fetch sales order details', 'error');
            },
            complete: function() {
                $('#grn_id').prop('disabled', false);
                $('#order-loading').hide();
            }
        });
    });

    function populateFormFromOrder(order) {
        // Populate supplier
        $('#supplier_id').val(grn.supplier.id).trigger('change');
        
        // Populate payment terms
        $('#payment_terms').val(order.payment_terms);
        $('#payment_days').val(order.payment_days);
        
        // Populate notes and terms
        $('#notes').val(order.notes);
        $('#terms_conditions').val(order.terms_conditions);
        
        // Clear existing items
        $('#items-tbody').empty();
        itemCounter = 0;
        
        // Add items from sales order
        order.items.forEach(function(item) {
            addItemFromOrder(item);
        });
        
        // Update totals
        calculateTotals();
        
        // Show success message
        Swal.fire({
            title: 'Success!',
            text: `Sales order "${order.order_number}" details loaded successfully`,
            icon: 'success',
            timer: 2000,
            showConfirmButton: false
        });
    }

    function addItemFromOrder(item) {
        itemCounter++;
        
        const row = `
            <tr data-row-id="${itemCounter}">
                <td>
                    <strong>${item.item_name}</strong><br>
                    <small class="text-muted">${item.item_code}</small>
                    <input type="hidden" name="items[${itemCounter}][inventory_item_id]" value="${item.inventory_item_id}">
                    <input type="hidden" name="items[${itemCounter}][vat_type]" value="${item.vat_type}">
                    <input type="hidden" name="items[${itemCounter}][vat_rate]" value="${item.vat_rate}">
                    <input type="hidden" name="items[${itemCounter}][vat_amount]" value="${item.vat_amount}">
                    <input type="hidden" name="items[${itemCounter}][discount_type]" value="${item.discount_type}">
                    <input type="hidden" name="items[${itemCounter}][discount_rate]" value="${item.discount_rate}">
                    <input type="hidden" name="items[${itemCounter}][discount_amount]" value="${item.discount_amount}">
                    <input type="hidden" name="items[${itemCounter}][line_total]" value="${item.line_total}">
                    <input type="hidden" name="items[${itemCounter}][notes]" value="${item.notes || ''}">
                </td>
                <td>
                    <input type="number" class="form-control item-quantity" 
                           name="items[${itemCounter}][quantity]" value="${item.quantity}" 
                           step="0.01" min="0.01" data-row="${itemCounter}">
                </td>
                <td>
                    <input type="number" class="form-control item-price" 
                           name="items[${itemCounter}][unit_cost]" value="${item.unit_price}" 
                           step="0.01" min="0" data-row="${itemCounter}">
                </td>
                <td>
                    <span class="form-control-plaintext">${item.vat_type === 'no_vat' ? 'No VAT' : item.vat_rate + '% (' + item.vat_type.replace('_', ' ') + ')'}</span>
                </td>
                <td>
                    <span class="item-total">${(parseFloat(item.line_total) || 0).toFixed(2)}</span>
                </td>
                <td>
                    <button type="button" class="btn btn-outline-danger btn-sm remove-item">
                        <i class="bx bx-trash"></i>
                    </button>
                </td>
            </tr>
        `;
        
        $('#items-tbody').append(row);
    }

    function clearForm() {
        // Clear customer
        $('#customer_id').val('').trigger('change');
        
        // Reset payment terms to defaults
        $('#payment_terms').val('net_30');
        $('#payment_days').val('30');
        
        // Clear notes and terms
        $('#notes').val('');
        $('#terms_conditions').val('');
        
        // Clear items
        $('#items-tbody').empty();
        itemCounter = 0;
        
        // Reset totals
        calculateTotals();
    }

    // Keep Create always available; show CSV helpers as extras for large invoices
    function updateButtonsBasedOnItemCount() {
        const itemCount = $('#items-tbody tr').length;
        $('#submit-btn').show();
        if (itemCount > 30) {
            $('#export-csv-btn').show();
            $('#import-csv-btn').show();
        } else {
            $('#export-csv-btn').hide();
            $('#import-csv-btn').hide();
        }
    }

    function refreshCsrfToken() {
        return $.getJSON('{{ route("session.keepalive") }}').then(function(resp) {
            if (resp && resp.csrf_token) {
                $('input[name="_token"]').val(resp.csrf_token);
                $('meta[name="csrf-token"]').attr('content', resp.csrf_token);
            }
            return resp;
        });
    }
    setInterval(function() { refreshCsrfToken().catch(function(){}); }, 5 * 60 * 1000);

    function collectPurchaseInvoiceItems() {
        const items = [];
        $('#items-tbody tr').each(function() {
            const $tr = $(this);
            const row = $tr.data('row-id');
            const rowKey = (row !== undefined && row !== null) ? row : $tr.index();
            const get = (field) => {
                const $el = $tr.find(`[name="items[${rowKey}][${field}]"]`);
                return $el.length ? $el.val() : ($tr.find(`[name$="[${field}]"]`).first().val() || '');
            };
            items.push({
                inventory_item_id: get('inventory_item_id') || null,
                grn_item_id: get('grn_item_id') || null,
                item_name: get('item_name') || null,
                description: get('description') || get('notes') || null,
                pack_quantity: get('pack_quantity') || null,
                pack_cost: get('pack_cost') || null,
                quantity: get('quantity'),
                unit_cost: get('unit_cost'),
                vat_type: get('vat_type') || 'no_vat',
                vat_rate: get('vat_rate') || 0,
                expiry_date: get('expiry_date') || null,
                batch_number: get('batch_number') || null,
                notes: get('notes') || null,
            });
        });
        return items;
    }

    let purchaseInvoiceSubmitting = false;
    $('#invoice-form').off('submit').on('submit', async function(e) {
        if (purchaseInvoiceSubmitting) {
            return;
        }
        e.preventDefault();
        if ($('#items-tbody tr').length === 0) {
            Swal.fire('Error', 'Please add at least one item', 'error');
            return;
        }

        const form = this;
        const submitBtn = $('#submit-btn');
        submitBtn.prop('disabled', true).html('<i class="spinner-border spinner-border-sm me-1"></i>Creating...');

        try { await refreshCsrfToken(); } catch (err) {}

        // Collapse large items[] payloads into one JSON field (avoids max_input_vars / CSRF loss)
        $(form).find('[name^="items["]').prop('disabled', true);
        $(form).find('input[name="items_json"]').remove();
        $('<input>', {
            type: 'hidden',
            name: 'items_json',
            value: JSON.stringify(collectPurchaseInvoiceItems())
        }).appendTo(form);

        purchaseInvoiceSubmitting = true;
        form.submit();
    });
    
    // Check item count on page load
    updateButtonsBasedOnItemCount();
    
    // Export CSV button handler
    $('#export-csv-btn').click(function() {
        exportItemsToCsv();
    });
    
    // Import CSV button - opens import page in new tab with current form data
    $('#import-csv-btn').on('click', function(e) {
        e.preventDefault();
        
        // Collect current form values from the create page
        const supplierId = $('select[name="supplier_id"]').val();
        const invoiceNumber = $('input[name="invoice_number"]').val();
        const invoiceDate = $('input[name="invoice_date"]').val();
        const dueDate = $('input[name="due_date"]').val();
        const currency = $('#currency').val();
        const exchangeRate = $('#exchange_rate').val();
        const discountAmount = $('#discount_amount').val() || '0';
        const notes = $('#notes').val();
        const termsConditions = $('#terms_conditions').val();
        
        // Build URL with query parameters
        const params = new URLSearchParams();
        if (supplierId) params.append('supplier_id', supplierId);
        if (invoiceNumber) params.append('invoice_number', invoiceNumber);
        if (invoiceDate) params.append('invoice_date', invoiceDate);
        if (dueDate) params.append('due_date', dueDate);
        if (currency) params.append('currency', currency);
        if (exchangeRate) params.append('exchange_rate', exchangeRate);
        if (discountAmount) params.append('discount_amount', discountAmount);
        if (notes) params.append('notes', encodeURIComponent(notes));
        if (termsConditions) params.append('terms_conditions', encodeURIComponent(termsConditions));
        
        const importUrl = '{{ route("purchases.purchase-invoices.import") }}' + (params.toString() ? '?' + params.toString() : '');
        
        // Open in new tab
        window.open(importUrl, '_blank');
    });

    // Clean up modal backdrop when modal is hidden
    $('#importCsvModal').on('hidden.bs.modal', function() {
        // Remove any lingering backdrops
        $('.modal-backdrop').remove();
        // Remove modal-open class from body
        $('body').removeClass('modal-open');
        // Remove inline styles that might be left
        $('body').css('padding-right', '');
        // Remove any overflow hidden
        $('body').css('overflow', '');
    });
    
    // Also handle when modal starts hiding
    $('#importCsvModal').on('hide.bs.modal', function() {
        // Ensure backdrop removal
        var backdrop = $('.modal-backdrop');
        if (backdrop.length > 0) {
            backdrop.remove();
        }
    });
    
    // Global cleanup function to remove any lingering overlays
    function cleanupModalOverlays() {
        // Remove all modal backdrops
        $('.modal-backdrop').remove();
        // Remove modal-open class
        $('body').removeClass('modal-open');
        // Clean up inline styles
        $('body').css({
            'padding-right': '',
            'overflow': ''
        });
    }
    
    // Run cleanup on page load in case there are lingering overlays
    $(document).ready(function() {
        setTimeout(cleanupModalOverlays, 100);
    });
    
    // Also cleanup when clicking outside modal or pressing ESC
    $(document).on('click', '.modal-backdrop', function() {
        cleanupModalOverlays();
    });
    
    // Export items to CSV
    function exportItemsToCsv() {
        const items = [];
        $('#items-tbody tr').each(function() {
            const $row = $(this);
            const itemType = $row.find('input[name*="[item_type]"]').val() || 'inventory';
            const itemId = $row.find('input[name*="[inventory_item_id]"]').val();
            // Extract item name - try hidden input first, then strong/fw-bold element
            let itemName = $row.find('input[name*="[item_name]"]').val();
            if (!itemName) {
                const $nameEl = $row.find('td:first strong, td:first .fw-bold');
                if ($nameEl.length) {
                    itemName = $nameEl.first().text().trim();
                    // Remove badge text if present
                    itemName = itemName.replace(/^Inventory\s*/, '').trim();
                }
            }
            itemName = itemName || '';
            const quantity = $row.find('.item-quantity').val();
            const unitCost = $row.find('.item-price').val();
            const vatType = $row.find('input[name*="[vat_type]"]').val();
            const vatRate = $row.find('input[name*="[vat_rate]"]').val();
            const notes = $row.find('input[name*="[notes]"]').val() || '';
            const expiryDate = $row.find('input[name*="[expiry_date]"]').val() || '';
            const batchNumber = $row.find('input[name*="[batch_number]"]').val() || '';
            const description = $row.find('input[name*="[description]"]').val() || '';
            
            items.push({
                item_type: itemType,
                item_id: itemId,
                item_name: itemName,
                quantity: quantity,
                unit_cost: unitCost,
                vat_type: vatType,
                vat_rate: vatRate,
                notes: notes,
                expiry_date: expiryDate,
                batch_number: batchNumber,
                description: description
            });
        });
        
        // Create CSV content
        const headers = ['Item Type', 'Item ID', 'Item Name', 'Quantity', 'Unit Cost', 'VAT Type', 'VAT Rate', 'Notes', 'Expiry Date', 'Batch Number', 'Description'];
        let csvContent = headers.join(',') + '\n';
        
        items.forEach(function(item) {
            const row = [
                item.item_type || '',
                item.item_id || '',
                '"' + (item.item_name || '').replace(/"/g, '""') + '"',
                item.quantity || '0',
                item.unit_cost || '0',
                item.vat_type || 'no_vat',
                item.vat_rate || '0',
                '"' + (item.notes || '').replace(/"/g, '""') + '"',
                item.expiry_date || '',
                '"' + (item.batch_number || '').replace(/"/g, '""') + '"',
                '"' + (item.description || '').replace(/"/g, '""') + '"'
            ];
            csvContent += row.join(',') + '\n';
        });
        
        // Download CSV
        const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        const url = URL.createObjectURL(blob);
        link.setAttribute('href', url);
        link.setAttribute('download', 'purchase_invoice_items_' + new Date().getTime() + '.csv');
        link.style.visibility = 'hidden';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }
    
    // Start import button handler
    $('#start-import-btn').click(function() {
        const fileInput = $('#csv_file')[0];
        if (!fileInput.files || !fileInput.files[0]) {
            Swal.fire('Error', 'Please select a CSV file', 'error');
            return;
        }
        
        const formData = new FormData();
        formData.append('csv_file', fileInput.files[0]);
        formData.append('supplier_id', $('select[name="supplier_id"]').val());
        formData.append('invoice_number', $('input[name="invoice_number"]').val());
        formData.append('invoice_date', $('input[name="invoice_date"]').val());
        formData.append('due_date', $('input[name="due_date"]').val());
        formData.append('currency', $('#currency').val());
        formData.append('exchange_rate', $('#exchange_rate').val());
        formData.append('discount_amount', $('#discount_amount').val() || '0');
        formData.append('notes', $('#notes').val() || '');
        formData.append('terms_conditions', $('#terms_conditions').val() || '');
        formData.append('_token', '{{ csrf_token() }}');
        
        const $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader bx-spin me-1"></i>Importing...');
        
        $.ajax({
            url: '{{ route("purchases.purchase-invoices.import-from-csv") }}',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                if (response.success) {
                    // Close modal properly using Bootstrap 5 API
                    var modalElement = document.getElementById('importCsvModal');
                    if (modalElement && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                        var modal = bootstrap.Modal.getInstance(modalElement);
                        if (modal) {
                            modal.hide();
                        } else {
                            $('#importCsvModal').modal('hide');
                        }
                    } else {
                        $('#importCsvModal').modal('hide');
                    }
                    
                    // Clean up backdrop immediately using cleanup function
                    cleanupModalOverlays();
                    
                    Swal.fire({
                        title: 'Success!',
                        text: response.message,
                        icon: 'success',
                        confirmButtonText: 'OK'
                    }).then(() => {
                        // Final cleanup before redirect
                        cleanupModalOverlays();
                        if (response.redirect_url) {
                            window.location.href = response.redirect_url;
                        }
                    });
                } else {
                    Swal.fire('Error', response.message || 'Import failed', 'error');
                    $btn.prop('disabled', false).html('<i class="bx bx-upload me-1"></i>Start Import');
                }
            },
            error: function(xhr) {
                const errorMessage = xhr.responseJSON?.message || 'Import failed. Please try again.';
                Swal.fire('Error', errorMessage, 'error');
                $btn.prop('disabled', false).html('<i class="bx bx-upload me-1"></i>Start Import');
            }
        });
    });
    
    
    // Initialize totals on page load if prefill items exist
    @if(isset($prefill) && $prefill->items && $prefill->items->count())
    $(document).ready(function() {
        // Update row totals for prefill items
        $('#items-tbody tr').each(function() {
            const row = $(this).data('row-id');
            if (row) {
                updateRowTotal(row);
            }
        });
        // Calculate and display totals including VAT
        calculateTotals();
    });
    @endif
});
</script>
@endpush
@endsection 