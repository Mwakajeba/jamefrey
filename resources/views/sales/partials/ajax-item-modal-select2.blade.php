{{-- Shared Select2 AJAX item picker for sales document modals --}}
const itemSearchUrl = @json($itemSearchUrl ?? route('sales.inventory-items.search'));

function salesGetModalItemData() {
    const $el = $('#modal_item_id');
    if (!$el.length || !$el.hasClass('select2-hidden-accessible')) {
        return null;
    }
    const data = $el.select2('data');
    return (data && data[0] && data[0].id) ? data[0] : null;
}

function salesFormatItemOption(item) {
    if (!item.id) {
        return item.text;
    }
    const name = item.name || (item.text ? item.text.split(' (')[0] : '');
    const code = item.code || '';
    const price = item.price != null ? item.price : '';
    const stock = item.stock != null ? item.stock : '';
    return $(`
        <div>
            <strong>${name}</strong>
            <br>
            <small class="text-muted">Code: ${code} | Price: ${price} | Stock: ${stock}</small>
        </div>
    `);
}

function salesFormatItemSelection(item) {
    return item.text;
}

/** jQuery-like adapter for legacy handlers that read option data-* attributes */
function salesModalItemOpt() {
    const d = salesGetModalItemData();
    if (!d) {
        const empty = () => undefined;
        return { val: () => '', attr: empty, data: empty, text: () => '' };
    }
    const field = (key) => {
        const map = {
            name: d.name,
            code: d.code,
            price: d.price,
            stock: d.stock,
            unit: d.unit,
            'item-type': d.item_type,
            item_type: d.item_type,
            'track-stock': d.track_stock ? 'true' : 'false',
            track_stock: d.track_stock,
            'minimum-stock': d.minimum_stock,
            minimum_stock: d.minimum_stock,
            'vat-rate': d.vat_rate,
            vat_rate: d.vat_rate,
            'vat-type': d.vat_type,
            vat_type: d.vat_type,
            'has-wholesale': d.has_wholesale ? '1' : '0',
            has_wholesale: d.has_wholesale,
            'wholesale-price': d.wholesale_price,
            wholesale_price: d.wholesale_price,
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

function salesInitModalItemSelect2() {
    const $select = $('#modal_item_id');
    if (!$select.length) {
        return;
    }
    if ($select.hasClass('select2-hidden-accessible')) {
        $select.select2('destroy');
    }
    $select.select2({
        placeholder: 'Search for an item...',
        allowClear: true,
        width: '100%',
        theme: 'bootstrap-5',
        dropdownParent: $('#itemModal'),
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
        templateResult: salesFormatItemOption,
        templateSelection: salesFormatItemSelection
    });
}