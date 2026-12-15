<?php

namespace App\Http\Controllers\Sales\Concerns;

use App\Models\Inventory\Item as InventoryItem;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

trait ProvidesSalesItemSearch
{
    /**
     * Fast Select2 search for sales document item modals.
     */
    public function searchInventoryItems(Request $request): JsonResponse
    {
        $user = Auth::user();
        $term = trim((string) $request->get('q', ''));
        $locationId = $request->integer('location_id') ?: (session('location_id') ? (int) session('location_id') : null);
        $branchId = session('branch_id') ? (int) session('branch_id') : ($user->branch_id ? (int) $user->branch_id : null);

        $query = InventoryItem::query()
            ->where('company_id', $user->company_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->select([
                'id', 'name', 'code', 'unit_of_measure', 'unit_price', 'cost_price', 'unit_cost',
                'track_stock', 'track_expiry', 'item_type', 'minimum_stock', 'has_wholesale',
                'wholesale_unit_price',
            ]);

        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', '%'.$term.'%')
                    ->orWhere('code', 'like', '%'.$term.'%');
            });
        }

        $items = $query->limit(30)->get();
        InventoryItem::withResolvedPricesForContext($items, $branchId, $locationId);

        $stockMap = [];
        if ($locationId && $items->isNotEmpty()) {
            $stockMap = (new InventoryStockService())->getStockMapForItemsAtLocation(
                $locationId,
                $items->pluck('id')->all()
            );
        }

        return response()->json([
            'results' => $items->map(function (InventoryItem $item) use ($stockMap) {
                $price = (float) ($item->resolved_unit_price ?? $item->unit_price ?? 0);
                $cost = (float) ($item->resolved_cost_price ?? $item->unit_cost ?? $item->cost_price ?? 0);
                $stock = (float) ($stockMap[$item->id] ?? 0);

                $wholesalePrice = $item->has_wholesale
                    ? (float) ($item->resolved_wholesale_unit_price ?? $item->wholesale_unit_price ?? 0)
                    : null;

                $defaultVatRate = function_exists('get_default_vat_rate') ? (float) get_default_vat_rate() : 0.0;
                $defaultVatType = function_exists('get_default_vat_type') ? (string) get_default_vat_type() : 'no_vat';

                return [
                    'id' => $item->id,
                    'text' => $item->name.' ('.$item->code.') - Stock: '.$stock,
                    'name' => $item->name,
                    'code' => $item->code,
                    'price' => $price,
                    'cost' => $cost,
                    'stock' => $stock,
                    'unit' => $item->unit_of_measure ?? 'Unit',
                    'track_stock' => (bool) $item->track_stock,
                    'track_expiry' => (bool) ($item->track_expiry ?? false),
                    'item_type' => $item->item_type ?? 'product',
                    'minimum_stock' => (float) ($item->minimum_stock ?? 0),
                    'vat_rate' => $defaultVatRate,
                    'vat_type' => $defaultVatType,
                    'has_wholesale' => (bool) $item->has_wholesale,
                    'wholesale_price' => $wholesalePrice,
                ];
            })->values(),
        ]);
    }

    /**
     * Empty catalog + AJAX URL for sales create/edit forms.
     *
     * @return array{inventoryItems: \Illuminate\Support\Collection, items: \Illuminate\Support\Collection, itemSearchUrl: string, loginLocationId: int|null}
     */
    protected function emptySalesItemPickerContext(): array
    {
        $loginLocationId = session('location_id') ? (int) session('location_id') : null;

        return [
            'inventoryItems' => collect(),
            'items' => collect(),
            'itemSearchUrl' => route('sales.inventory-items.search', array_filter([
                'location_id' => $loginLocationId,
            ])),
            'loginLocationId' => $loginLocationId,
        ];
    }
}
