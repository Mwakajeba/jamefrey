/**
 * Locks selling-price inputs on sales screens when inventory_allow_sale_price_edit is false.
 * Expects window.ALLOW_SALE_PRICE_EDIT (boolean). Default true if unset.
 */
(function () {
    function salePriceEditAllowed() {
        if (typeof window.ALLOW_SALE_PRICE_EDIT === 'undefined') {
            return true;
        }
        return !!window.ALLOW_SALE_PRICE_EDIT;
    }

    function lockPriceInputs(root) {
        if (salePriceEditAllowed()) {
            return;
        }
        var scope = root || document;
        var selectors = [
            '#modalUnitPrice',
            '#modal_unit_price',
            'input.item-price',
            'input[name$="[unit_price]"]'
        ];
        selectors.forEach(function (selector) {
            scope.querySelectorAll(selector).forEach(function (el) {
                if (el.tagName !== 'INPUT') {
                    return;
                }
                el.readOnly = true;
                el.classList.add('bg-light');
                if (!el.getAttribute('title')) {
                    el.setAttribute('title', 'Selling price is locked. Update it on the inventory item.');
                }
            });
        });
    }

    function init() {
        if (salePriceEditAllowed()) {
            return;
        }
        lockPriceInputs(document);

        if (typeof MutationObserver !== 'undefined') {
            var observer = new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    mutation.addedNodes.forEach(function (node) {
                        if (node.nodeType !== 1) {
                            return;
                        }
                        lockPriceInputs(node);
                    });
                });
            });
            observer.observe(document.body, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.lockSalePriceInputs = lockPriceInputs;
})();
