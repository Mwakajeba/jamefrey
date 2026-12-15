{{-- Shared Select2 AJAX item picker for purchase document modals --}}
const itemSearchUrl = @json($itemSearchUrl ?? route('purchases.purchase-invoices.inventory-items.search'));

function purchasesGetModalItemData() {
    const $el = $('#modal_item_id');
    if (!$el.length || !$el.hasClass('select2-hidden-accessible')) {
        return null;
    }
    const data = $el.select2('data');
    return (data && data[0] && data[0].id) ? data[0] : null;
}

function purchasesFormatItemOption(item) {
    if (!item.id) {
        return item.text;
    }
    const name = item.name || (item.text ? item.text.split(' (')[0] : '');
    const code = item.code || '';
    const cost = item.cost != null ? item.cost : (item.price != null ? item.price : '');
    const stock = item.stock != null ? item.stock : '';
    return $(`
        <div>
            <strong>${name}</strong>
            <br>
            <small class="text-muted">Code: ${code} | Cost: ${cost} | Stock: ${stock}</small>
        </div>
    `);
}

function purchasesFormatItemSelection(item) {
    return item.text;
}

/** jQuery-like adapter for legacy handlers that read option data-* attributes */
function purchasesModalItemOpt() {
    const d = purchasesGetModalItemData();
    if (!d) {
        const empty = () => undefined;
        return { val: () => '', attr: empty, data: empty, text: () => '' };
    }
    const cost = d.cost != null ? d.cost : d.price;
    const field = (key) => {
        const map = {
            name: d.name,
            code: d.code,
            price: cost,
            cost: cost,
            stock: d.stock,
            unit: d.unit,
            'track-expiry': d.track_expiry ? 'true' : 'false',
            track_expiry: d.track_expiry,
            'vat-rate': d.vat_rate,
            vat_rate: d.vat_rate,
            'vat-type': d.vat_type,
            vat_type: d.vat_type,
            'pack-size': d.pack_size,
            pack_size: d.pack_size,
            'pack-cost': d.pack_cost,
            pack_cost: d.pack_cost,
            'track-stock': d.track_stock ? 'true' : 'false',
            track_stock: d.track_stock,
        };
        return map[key];
    };
    return {
        val: () => d.id,
        attr: (k) => field(k),
        data: (k) => field(k),
        text: () => d.text || `${d.name} (${d.code})`,
    };
}

function purchasesInitModalItemSelect2(dropdownParentEl) {
    const $select = $('#modal_item_id');
    if (!$select.length) {
        return;
    }
    const $parent = dropdownParentEl && dropdownParentEl.length ? dropdownParentEl : $('#itemModal');
    if ($select.hasClass('select2-hidden-accessible')) {
        $select.select2('destroy');
    }
    $select.select2({
        placeholder: 'Search for an item...',
        allowClear: true,
        width: '100%',
        theme: 'bootstrap-5',
        dropdownParent: $parent,
        minimumInputLength: 0,
        ajax: {
            url: itemSearchUrl,
            dataType: 'json',
            delay: 250,
            data: function(params) {
                return { q: params.term || '' };
            },
            processResults: function(data) {
                return { results: data.results || [] };
            },
            cache: true
        },
        templateResult: purchasesFormatItemOption,
        templateSelection: purchasesFormatItemSelection
    });
}