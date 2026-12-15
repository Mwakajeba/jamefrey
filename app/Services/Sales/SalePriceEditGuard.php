<?php

namespace App\Services\Sales;

use App\Models\Inventory\Item as InventoryItem;
use App\Models\SystemSetting;
use Illuminate\Http\Request;

class SalePriceEditGuard
{
    public static function isSalePriceEditAllowed(): bool
    {
        return inventory_allow_sale_price_edit();
    }

    /**
     * When sale price editing is disabled, overwrite each inventory line's unit_price
     * with the resolved catalog price (retail/wholesale) in document currency.
     */
    public static function enforceCatalogPricesOnRequest(
        Request $request,
        ?int $branchId = null,
        ?int $locationId = null,
        string $itemsKey = 'items'
    ): void {
        if (self::isSalePriceEditAllowed()) {
            return;
        }

        $items = $request->input($itemsKey);
        if (!is_array($items) || $items === []) {
            return;
        }

        $branchId = $branchId ?? (session('branch_id') ? (int) session('branch_id') : null);
        $locationId = $locationId ?? (session('location_id') ? (int) session('location_id') : null);

        $functionalCurrency = (string) SystemSetting::getValue(
            'functional_currency',
            optional(auth()->user()?->company)->functional_currency ?? 'TZS'
        );
        $documentCurrency = (string) ($request->input('currency') ?: $functionalCurrency);
        $exchangeRate = (float) ($request->input('exchange_rate') ?: 1);
        if ($exchangeRate <= 0) {
            $exchangeRate = 1.0;
        }

        $itemIds = collect($items)
            ->map(fn ($row) => $row['inventory_item_id'] ?? $row['item_id'] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $catalog = $itemIds === []
            ? collect()
            : InventoryItem::query()->whereIn('id', $itemIds)->get()->keyBy('id');

        foreach ($items as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            $itemId = $row['inventory_item_id'] ?? $row['item_id'] ?? null;
            if (!$itemId || !$catalog->has($itemId)) {
                continue;
            }

            /** @var InventoryItem $item */
            $item = $catalog->get($itemId);
            $tier = InventoryItem::normalizedPriceTier($row['price_tier'] ?? null);
            $catalogPrice = $tier === 'wholesale'
                ? $item->getWholesaleUnitPriceForBranchOrLocation($branchId, $locationId)
                : $item->getUnitPriceForBranchOrLocation($branchId, $locationId);

            $items[$index]['unit_price'] = self::toDocumentCurrency(
                (float) $catalogPrice,
                $documentCurrency,
                $functionalCurrency,
                $exchangeRate
            );
        }

        $request->merge([$itemsKey => $items]);
    }

    private static function toDocumentCurrency(
        float $priceInFunctional,
        string $documentCurrency,
        string $functionalCurrency,
        float $exchangeRate
    ): float {
        if ($documentCurrency === $functionalCurrency || $exchangeRate == 1.0) {
            return round($priceInFunctional, 2);
        }

        // Document price = functional price / exchange rate (same as sales UIs)
        return round($priceInFunctional / $exchangeRate, 2);
    }
}
