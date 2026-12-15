<?php

namespace App\Services;

use App\Models\Inventory\Item;
use App\Models\SystemSetting;

class InventoryItemPricingService
{
    public function getDefaultProfitMargin(?int $companyId = null): float
    {
        return (float) SystemSetting::getValue('inventory_default_profit_margin', 0);
    }

    public function isAutoGenerateItemCodeEnabled(): bool
    {
        return (bool) SystemSetting::getValue('inventory_auto_generate_item_code', false);
    }

    public function getItemCodePrefix(): string
    {
        $prefix = (string) SystemSetting::getValue('inventory_item_code_prefix', 'ITM');

        return strtoupper(trim($prefix)) ?: 'ITM';
    }

    public function calculateUnitCost(float $packCost, float $packSize): float
    {
        $packSize = max($packSize, 0.0001);

        return round($packCost / $packSize, 2);
    }

    public function calculateSellingPrice(float $unitCost, float $profitMargin): float
    {
        return round($unitCost * (1 + ($profitMargin / 100)), 2);
    }

    public function generateItemCode(?int $companyId = null): string
    {
        $prefix = $this->getItemCodePrefix();
        $nextNumber = $this->resolveNextCodeNumber($companyId);

        do {
            $code = $prefix . str_pad((string) $nextNumber, 6, '0', STR_PAD_LEFT);
            $exists = Item::where('code', $code)->exists();
            if ($exists) {
                $nextNumber++;
            }
        } while ($exists);

        return $code;
    }

    /**
     * Determine the next sequential number for an auto-generated item code,
     * based on the highest existing code with the configured prefix.
     */
    public function resolveNextCodeNumber(?int $companyId = null): int
    {
        $prefix = $this->getItemCodePrefix();
        $latestCode = Item::query()
            ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
            ->where('code', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(code) DESC')
            ->orderBy('code', 'desc')
            ->value('code');

        if ($latestCode && preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $latestCode, $matches)) {
            return ((int) $matches[1]) + 1;
        }

        return 1;
    }

    public function formatItemCode(int $number): string
    {
        return $this->getItemCodePrefix() . str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function prepareItemAttributes(array $data, ?Item $item = null, ?int $companyId = null): array
    {
        $itemType = $data['item_type'] ?? ($item->item_type ?? 'product');
        $packSize = max((float) ($data['pack_size'] ?? $item->pack_size ?? 1), 0.0001);
        $packCost = (float) ($data['pack_cost'] ?? $item->pack_cost ?? 0);
        $useProfitMargin = (bool) ($data['use_profit_margin'] ?? $item->use_profit_margin ?? false);
        $profitMargin = $useProfitMargin
            ? (float) ($data['profit_margin'] ?? $item->profit_margin ?? $this->getDefaultProfitMargin($companyId))
            : null;

        if ($itemType === 'service') {
            $packCost = 0;
            $unitCost = 0;
            $useProfitMargin = false;
            $profitMargin = null;
        } else {
            $unitCost = $this->calculateUnitCost($packCost, $packSize);
        }

        $unitPrice = (float) ($data['unit_price'] ?? $item->unit_price ?? 0);
        if ($useProfitMargin) {
            $unitPrice = $this->calculateSellingPrice($unitCost, (float) $profitMargin);
        }

        $code = $data['code'] ?? $item->code ?? null;
        if (!$item && $this->isAutoGenerateItemCodeEnabled() && trim((string) $code) === '') {
            $code = $this->generateItemCode($companyId);
        }

        return array_merge($data, [
            'code' => $code,
            'pack_size' => $packSize,
            'pack_cost' => $packCost,
            'unit_cost' => $unitCost,
            'cost_price' => $unitCost,
            'use_profit_margin' => $useProfitMargin,
            'profit_margin' => $profitMargin,
            'unit_price' => $unitPrice,
        ]);
    }
}
