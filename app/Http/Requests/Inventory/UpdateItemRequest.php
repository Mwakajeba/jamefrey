<?php

namespace App\Http\Requests\Inventory;

use App\Services\InventoryItemPricingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Vinkla\Hashids\Facades\Hashids;

class UpdateItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $itemId = null;
        $encodedId = $this->route('encodedId');
        if ($encodedId) {
            $decoded = Hashids::decode($encodedId);
            $itemId = $decoded[0] ?? null;
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', Rule::unique('inventory_items', 'code')->ignore($itemId)],
            'barcode' => ['nullable', 'string', 'max:255', Rule::unique('inventory_items', 'barcode')->ignore($itemId)],
            'description' => ['nullable', 'string'],
            'category_id' => ['nullable', 'exists:inventory_categories,id'],
            'location_id' => ['nullable', 'exists:inventory_locations,id'],
            'item_type' => ['required', 'in:product,service'],
            'unit_of_measure' => ['nullable', 'string', 'max:50'],
            'pack_size' => ['nullable', 'numeric', 'gt:0'],
            'pack_cost' => ['nullable', 'numeric', 'min:0'],
            'use_profit_margin' => ['nullable', 'boolean'],
            'profit_margin' => ['nullable', 'numeric', 'min:0'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'has_wholesale' => ['nullable', 'boolean'],
            'wholesale_unit_price' => [
                'nullable',
                'numeric',
                'min:0',
                Rule::requiredIf(fn () => $this->boolean('has_wholesale')),
            ],
            'minimum_stock' => ['nullable', 'numeric', 'min:0'],
            'maximum_stock' => ['nullable', 'numeric', 'min:0'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'track_stock' => ['nullable', 'boolean'],
            'track_expiry' => ['nullable', 'boolean'],
            'opening_balance_quantity' => ['nullable', 'numeric', 'min:0'],
            'opening_balance_expiry_date' => ['nullable', 'date'],
            'opening_balance_batch_number' => ['nullable', 'string', 'max:100'],
            'has_different_sales_revenue_account' => ['nullable', 'boolean'],
            'sales_revenue_account_id' => ['nullable', 'required_if:has_different_sales_revenue_account,1', 'exists:chart_accounts,id'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $openingQty = (float) ($this->input('opening_balance_quantity') ?? 0);
            $itemId = null;
            $encodedId = $this->route('encodedId');
            if ($encodedId) {
                $decoded = Hashids::decode($encodedId);
                $itemId = $decoded[0] ?? null;
            }

            $itemHasOpening = false;
            $needsOpeningExpiry = false;
            if ($itemId) {
                $item = \App\Models\Inventory\Item::find($itemId);
                if ($item) {
                    $itemHasOpening = (bool) (
                        ($item->has_opening_balance ?? false) ||
                        ($item->opening_balance_quantity ?? 0) > 0 ||
                        ($item->opening_balance_value ?? 0) > 0 ||
                        \App\Models\Inventory\OpeningBalance::where('item_id', $item->id)->exists() ||
                        \App\Models\Inventory\Movement::where('item_id', $item->id)
                            ->where('movement_type', 'opening_balance')
                            ->exists()
                    );
                    $needsOpeningExpiry = $itemHasOpening
                        && !\App\Models\Inventory\ExpiryTracking::where('item_id', $item->id)->exists();
                }
            }

            $isAddingOpening = !$itemHasOpening
                && $this->input('item_type') === 'product'
                && $openingQty > 0;

            if ($isAddingOpening) {
                $packCost = $this->input('pack_cost');
                if ($packCost === null || $packCost === '' || !is_numeric($packCost) || (float) $packCost < 0) {
                    $validator->errors()->add('pack_cost', 'Pack cost is required when opening balance quantity is set.');
                }

                if ($this->boolean('track_expiry') && empty($this->input('opening_balance_expiry_date'))) {
                    $validator->errors()->add(
                        'opening_balance_expiry_date',
                        'Expiry date is required when Track Expiry Dates is enabled and opening balance quantity is set.'
                    );
                }
            }

            if (
                $needsOpeningExpiry
                && $this->boolean('track_expiry')
                && $this->input('item_type') === 'product'
                && empty($this->input('opening_balance_expiry_date'))
            ) {
                $validator->errors()->add(
                    'opening_balance_expiry_date',
                    'Expiry date is required because this item tracks expiry and opening stock has no expiry date yet.'
                );
            }

            if (!$this->boolean('use_profit_margin')) {
                return;
            }

            $pricingService = app(InventoryItemPricingService::class);
            $packSize = max((float) ($this->input('pack_size', 1)), 0.0001);
            $unitCost = $pricingService->calculateUnitCost((float) $this->input('pack_cost', 0), $packSize);
            $sellingPrice = $pricingService->calculateSellingPrice(
                $unitCost,
                (float) ($this->input('profit_margin', $pricingService->getDefaultProfitMargin()))
            );

            if ($sellingPrice < $unitCost) {
                $validator->errors()->add('unit_price', 'Selling price cannot be below unit cost when profit margin is enabled.');
            }
        });
    }
}
