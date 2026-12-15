{{--
  Shared helper for large multi-line document forms.
  Usage:
    <x-large-items-form-script form="#invoice-form" tbody="#items-tbody" />
--}}
@props([
    'form' => '#document-form',
    'tbody' => '#items-tbody',
    'submitLabel' => null,
    'bind' => true,
])

<script nonce="{{ $cspNonce ?? '' }}">
(function() {
    const formSelector = @json($form);
    const tbodySelector = @json($tbody);

    function refreshCsrfToken() {
        return $.getJSON(@json(route('session.keepalive'))).then(function(resp) {
            if (resp && resp.csrf_token) {
                $('input[name="_token"]').val(resp.csrf_token);
                $('meta[name="csrf-token"]').attr('content', resp.csrf_token);
            }
            return resp;
        });
    }

    window.refreshLargeFormCsrf = window.refreshLargeFormCsrf || refreshCsrfToken;

    if (!window.__largeFormCsrfInterval) {
        window.__largeFormCsrfInterval = setInterval(function() { refreshCsrfToken().catch(function(){}); }, 5 * 60 * 1000);
    }

    window.refreshLargeFormCsrf = function() { return refreshCsrfToken(); };

    window.collectNamedRows = window.collectNamedRows || function($tbody, prefix) {
        const items = [];
        const pattern = new RegExp(prefix + '\\[[^\\]]+\\]\\[([^\\]]+)\\]');
        $tbody.find('tr').each(function() {
            const item = {};
            $(this).find('input, select, textarea').each(function() {
                const name = $(this).attr('name') || '';
                if (name.indexOf(prefix + '[') !== 0) return;
                const match = name.match(pattern);
                if (match) item[match[1]] = $(this).val();
            });
            if (Object.keys(item).length) items.push(item);
        });
        return items;
    };

    window.collectLargeFormItems = window.collectLargeFormItems || function($tbody) {
        const items = [];
        $tbody.find('tr').each(function() {
            const $tr = $(this);
            const item = {};
            $tr.find('input[name^="items["], select[name^="items["], textarea[name^="items["], input[name^="lines["], select[name^="lines["], textarea[name^="lines["]').each(function() {
                const name = $(this).attr('name') || '';
                const match = name.match(/(?:items|lines)\[([^\]]+)\]\[([^\]]+)\]/);
                if (match) {
                    item._row_key = match[1];
                    item[match[2]] = $(this).val();
                }
            });
            if (Object.keys(item).length) {
                items.push(item);
            }
        });
        return items;
    };

    window.prepareLargeLineItemSubmit = window.prepareLargeLineItemSubmit || async function(form, $tbody, $replacementTbody) {
        try { await window.refreshLargeFormCsrf(); } catch (err) {}
        const items = window.collectLargeFormItems($tbody);
        const formData = new FormData(form);
        Array.from(formData.keys()).forEach(function(key) {
            if (key.indexOf('items[') === 0 || key.indexOf('lines[') === 0 || key.indexOf('replacement_items[') === 0) {
                formData.delete(key);
            }
        });
        formData.set('items_json', JSON.stringify(items));
        formData.set('lines_json', JSON.stringify(items));
        if ($replacementTbody && $replacementTbody.length && window.collectNamedRows) {
            formData.set('replacement_items_json', JSON.stringify(window.collectNamedRows($replacementTbody, 'replacement_items')));
        }
        const token = $('meta[name="csrf-token"]').attr('content') || $('input[name="_token"]').val();
        if (token) {
            formData.set('_token', token);
        }
        return { formData: formData, items: items };
    };

    window.collapseLargeLineItems = window.collapseLargeLineItems || async function(form, $tbody, $replacementTbody) {
        try { await window.refreshLargeFormCsrf(); } catch (err) {}
        const items = ($tbody && $tbody.length) ? window.collectLargeFormItems($tbody) : [];
        if ($tbody && $tbody.length) {
            $(form).find('[name^="items["], [name^="lines["]').prop('disabled', true);
            $(form).find('input[name="items_json"], input[name="lines_json"]').remove();
            $('<input>', { type: 'hidden', name: 'items_json', value: JSON.stringify(items) }).appendTo(form);
            $('<input>', { type: 'hidden', name: 'lines_json', value: JSON.stringify(items) }).appendTo(form);
        }
        if ($replacementTbody && $replacementTbody.length && window.collectNamedRows) {
            const rows = window.collectNamedRows($replacementTbody, 'replacement_items');
            $(form).find('[name^="replacement_items["]').prop('disabled', true);
            $(form).find('input[name="replacement_items_json"]').remove();
            $('<input>', { type: 'hidden', name: 'replacement_items_json', value: JSON.stringify(rows) }).appendTo(form);
        }
        return items;
    };

    const bindSubmit = @json((bool) $bind);
    let submitting = false;
    if (bindSubmit) $(document).off('submit.largeItems', formSelector).on('submit.largeItems', formSelector, async function(e) {
        if (submitting) return;
        const form = this;
        const $tbody = $(tbodySelector);
        if ($tbody.length && $tbody.find('tr').length === 0) {
            e.preventDefault();
            if (window.Swal) {
                Swal.fire('Error', 'Please add at least one item', 'error');
            } else {
                alert('Please add at least one item');
            }
            return;
        }

        e.preventDefault();
        submitting = true;

        const $btn = $(form).find('[type="submit"]').first();
        const original = $btn.html();
        $btn.prop('disabled', true).html('<i class="spinner-border spinner-border-sm me-1"></i>Saving...');

        try { await refreshCsrfToken(); } catch (err) {}

        const items = window.collectLargeFormItems($tbody);
        $(form).find('[name^="items["], [name^="lines["]').prop('disabled', true);
        $(form).find('input[name="items_json"], input[name="lines_json"]').remove();
        $('<input>', { type: 'hidden', name: 'items_json', value: JSON.stringify(items) }).appendTo(form);
        // Also set lines_json for requisition-style forms
        $('<input>', { type: 'hidden', name: 'lines_json', value: JSON.stringify(items) }).appendTo(form);

        form.submit();
        setTimeout(function() {
            submitting = false;
            $btn.prop('disabled', false).html(original);
        }, 8000);
    });
})();
</script>
