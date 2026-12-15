<?php

namespace App\Services;

use App\Models\Inventory\Item;

class InventoryPackPurchaseService
{
    public function resolvePurchaseLine(array $line, ?Item $item = null): array
    {
        $item = $item ?: (!empty($line['inventory_item_id'])
            ? Item::find($line['inventory_item_id'])
            : null);

        $packSize = max((float) ($item->pack_size ?? 1), 0.0001);

        if (isset($line['pack_quantity'], $line['pack_cost'])
            && $line['pack_quantity'] !== ''
            && $line['pack_cost'] !== '') {
            $packQuantity = (float) $line['pack_quantity'];
            $packCost = (float) $line['pack_cost'];

            return array_merge($line, [
                'pack_quantity' => $packQuantity,
                'pack_cost' => $packCost,
                'quantity' => round($packQuantity * $packSize, 2),
                'unit_cost' => round($packCost / $packSize, 2),
            ]);
        }

        $quantity = (float) ($line['quantity'] ?? 0);
        $unitCost = (float) ($line['unit_cost'] ?? 0);

        return array_merge($line, [
            'pack_quantity' => $quantity > 0 ? round($quantity / $packSize, 4) : null,
            'pack_cost' => $unitCost > 0 ? round($unitCost * $packSize, 2) : null,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
        ]);
    }

    public function resolvePurchaseLines(array $lines): array
    {
        return array_map(function (array $line) {
            return $this->resolvePurchaseLine($line);
        }, $lines);
    }
}
