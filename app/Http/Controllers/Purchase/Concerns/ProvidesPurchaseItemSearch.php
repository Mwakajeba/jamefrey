<?php

namespace App\Http\Controllers\Purchase\Concerns;

use App\Models\Inventory\Item as InventoryItem;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

trait ProvidesPurchaseItemSearch
{
    /**
     * Fast Select2 search for purchase document item modals.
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
                'id', 'name', 'code', 'unit_of_measure', 'cost_price', 'unit_cost',
                'track_stock', 'track_expiry', 'pack_size', 'pack_cost',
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

        $defaultVatRate = function_exists('get_default_vat_rate') ? (float) get_default_vat_rate() : 0.0;
        $defaultVatType = function_exists('get_default_vat_type') ? (string) get_default_vat_type() : 'no_vat';

        return response()->json([
            'results' => $items->map(function (InventoryItem $item) use ($stockMap, $defaultVatRate, $defaultVatType) {
                $cost = (float) ($item->resolved_cost_price ?? $item->unit_cost ?? $item->cost_price ?? 0);
                $stock = (float) ($stockMap[$item->id] ?? 0);

                return [
                    'id' => $item->id,
                    'text' => $item->name.' ('.$item->code.') - Stock: '.$stock.' - Cost: '.number_format($cost, 2),
                    'name' => $item->name,
                    'code' => $item->code,
                    'price' => $cost,
                    'cost' => $cost,
                    'stock' => $stock,
                    'pack_size' => (float) ($item->pack_size ?? 1),
                    'pack_cost' => (float) ($item->pack_cost ?? $cost),
                    'unit' => $item->unit_of_measure ?? 'Unit',
                    'vat_rate' => $defaultVatRate,
                    'vat_type' => $defaultVatType,
                    'track_expiry' => (bool) ($item->track_expiry ?? false),
                    'track_stock' => (bool) $item->track_stock,
                ];
            })->values(),
        ]);
    }

    /**
     * @return array{items: \Illuminate\Support\Collection, inventoryItems: \Illuminate\Support\Collection, itemSearchUrl: string, loginLocationId: int|null}
     */
    protected function emptyPurchaseItemPickerContext(): array
    {
        $loginLocationId = session('location_id') ? (int) session('location_id') : null;

        return [
            'items' => collect(),
            'inventoryItems' => collect(),
            'itemSearchUrl' => route('purchases.purchase-invoices.inventory-items.search', array_filter([
                'location_id' => $loginLocationId,
            ])),
            'loginLocationId' => $loginLocationId,
        ];
    }
}
