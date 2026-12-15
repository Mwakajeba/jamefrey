<?php

namespace App\Services\Sales;

use App\Models\Inventory\Item as InventoryItem;
use App\Models\Sales\SalesProforma;
use App\Models\Sales\SalesProformaItem;
use Illuminate\Support\Facades\Schema;

class SalesProformaItemSyncService
{
    /**
     * Replace all proforma lines and return computed header totals.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{subtotal: float, vat_amount: float, vat_rate: float|int, total_amount: float}
     */
    public function sync(SalesProforma $proforma, array $items, $taxAmount = 0, $headerDiscount = 0): array
    {
        $itemIds = collect($items)->pluck('inventory_item_id')->filter()->unique()->all();
        $inventoryItems = InventoryItem::query()
            ->when(method_exists(InventoryItem::class, 'withTrashed'), fn ($q) => $q->withTrashed())
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $proforma->items()->delete();

        $hasDescription = Schema::hasColumn('sales_proforma_items', 'description');
        $hasItemCode = Schema::hasColumn('sales_proforma_items', 'item_code');
        $hasLineTotal = Schema::hasColumn('sales_proforma_items', 'line_total');
        $hasVatType = Schema::hasColumn('sales_proforma_items', 'vat_type');
        $now = now();
        $rows = [];
        $netSubtotal = 0;
        $totalVat = 0;
        $vatRates = [];

        foreach ($items as $itemData) {
            $inventoryItem = $inventoryItems->get($itemData['inventory_item_id']);
            $line = new SalesProformaItem([
                'sales_proforma_id' => $proforma->id,
                'inventory_item_id' => $itemData['inventory_item_id'],
                'item_name' => $itemData['item_name'] ?? ($inventoryItem?->name ?? 'Item'),
                'item_code' => $itemData['item_code'] ?? ($inventoryItem?->code ?? ''),
                'quantity' => $itemData['quantity'] ?? 0,
                'unit_price' => $itemData['unit_price'] ?? 0,
                'vat_type' => $itemData['vat_type'] ?? 'no_vat',
                'vat_rate' => $itemData['vat_rate'] ?? 0,
                'discount_type' => $itemData['discount_type'] ?? 'percentage',
                'discount_rate' => $itemData['discount_rate'] ?? 0,
                'discount_amount' => $itemData['discount_amount'] ?? 0,
            ]);
            $line->sales_proforma_id = $proforma->id;
            $line->computeTotals();

            $netSubtotal += (float) $line->subtotal - (float) $line->discount_amount;
            if ($line->vat_type === 'inclusive') {
                $netSubtotal -= (float) $line->vat_amount;
            }
            $totalVat += (float) $line->vat_amount;
            if ((float) $line->vat_rate > 0) {
                $vatRates[] = (float) $line->vat_rate;
            }

            $row = [
                'sales_proforma_id' => $proforma->id,
                'inventory_item_id' => $line->inventory_item_id,
                'item_name' => $line->item_name,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'vat_rate' => $line->vat_rate,
                'vat_amount' => $line->vat_amount,
                'discount_type' => $line->discount_type,
                'discount_rate' => $line->discount_rate,
                'discount_amount' => $line->discount_amount,
                'subtotal' => $line->subtotal,
                'total' => $line->total ?? $line->line_total ?? 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($hasItemCode) {
                $row['item_code'] = $line->item_code;
            }
            if ($hasVatType) {
                $row['vat_type'] = $line->vat_type;
            }
            if ($hasLineTotal) {
                $row['line_total'] = $line->line_total;
            }
            if ($hasDescription) {
                $row['description'] = $itemData['description'] ?? null;
            }

            $rows[] = $row;
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            SalesProformaItem::insert($chunk);
        }

        $uniqueVatRates = array_values(array_unique($vatRates));
        $vatRateDisplay = count($uniqueVatRates) === 1 ? $uniqueVatRates[0] : 0;
        $totalAmount = max(0, $netSubtotal + (float) $taxAmount + $totalVat - (float) $headerDiscount);

        return [
            'subtotal' => round($netSubtotal, 2),
            'vat_amount' => round($totalVat, 2),
            'vat_rate' => $vatRateDisplay,
            'total_amount' => round($totalAmount, 2),
        ];
    }
}
