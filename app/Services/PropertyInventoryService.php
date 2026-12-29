<?php

namespace App\Services;

use App\Models\Hotel\Property;
use App\Models\Inventory\Category;
use App\Models\Inventory\Item;

class PropertyInventoryService
{
    public function sync(Property $property): Item
    {
        $category = $this->categoryForCompany((int) $property->company_id);
        $item = $property->inventory_item_id
            ? Item::find($property->inventory_item_id)
            : null;

        $attributes = [
            'company_id' => $property->company_id,
            'category_id' => $category->id,
            'name' => $property->name,
            'description' => $this->description($property),
            'item_type' => 'service',
            'unit_of_measure' => 'service',
            'pack_size' => 1,
            'pack_cost' => 0,
            'unit_cost' => 0,
            'cost_price' => 0,
            'track_stock' => false,
            'track_expiry' => false,
            'is_active' => $property->status === 'active',
            'is_service' => true,
            'has_opening_balance' => false,
            'opening_balance_quantity' => 0,
            'opening_balance_value' => 0,
        ];

        if ($item) {
            $item->update($attributes);
        } else {
            $attributes['code'] = $this->itemCode($property);
            $attributes['unit_price'] = 0;
            $item = Item::create($attributes);
            $property->forceFill(['inventory_item_id' => $item->id])->save();
        }

        return $item;
    }

    public function deactivate(Property $property): void
    {
        if (!$property->inventory_item_id) {
            return;
        }

        Item::where('id', $property->inventory_item_id)->update(['is_active' => false]);
    }

    private function categoryForCompany(int $companyId): Category
    {
        return Category::firstOrCreate(
            [
                'company_id' => $companyId,
                'name' => 'Property Services',
            ],
            [
                'code' => 'PROP-SVC-' . $companyId,
                'description' => 'Service items created from properties for customer invoicing',
                'is_active' => true,
            ]
        );
    }

    private function itemCode(Property $property): string
    {
        $base = 'PROP' . str_pad((string) $property->id, 6, '0', STR_PAD_LEFT);
        $code = $base;
        $suffix = 1;

        while (Item::where('code', $code)->exists()) {
            $code = $base . '-' . $suffix;
            $suffix++;
        }

        return $code;
    }

    private function description(Property $property): string
    {
        $parts = array_filter([
            'Property service',
            ucfirst((string) $property->type),
            $property->address,
            $property->city,
            $property->description,
        ]);

        return implode(' · ', $parts);
    }
}
