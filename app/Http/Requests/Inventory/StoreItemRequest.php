<?php

namespace App\Http\Requests\Inventory;

use App\Models\SystemSetting;
use App\Services\InventoryItemPricingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $autoGenerateCode = (bool) SystemSetting::getValue('inventory_auto_generate_item_code', false);

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                Rule::requiredIf(!$autoGenerateCode),
                'nullable',
                'string',
                'max:255',
                'unique:inventory_items,code',
            ],
            'barcode' => ['nullable', 'string', 'max:255', 'unique:inventory_items,barcode'],
            'description' => ['nullable', 'string'],
            'category_id' => ['nullable', 'exists:inventory_categories,id'],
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
            if ($this->input('item_type') === 'product' && $openingQty > 0) {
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
