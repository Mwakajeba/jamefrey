<?php

namespace App\Services;

use App\Models\GlTransaction;
use App\Models\Inventory\Item;
use App\Models\Inventory\Movement;
use App\Models\Inventory\OpeningBalance;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Auth;

class InventoryOpeningBalanceService
{
    /**
     * Post an inventory opening balance with movement, cost layer, OpeningBalance row,
     * and double-entry GL (DR Inventory / CR Opening Balance Equity).
     *
     * @throws \InvalidArgumentException
     */
    public function record(
        Item $item,
        float $quantity,
        float $unitCost,
        ?int $locationId = null,
        ?int $branchId = null,
        ?int $userId = null,
        ?string $reference = null,
        ?string $notes = null,
        ?string $movementDate = null,
        ?string $reason = null,
        ?string $expiryDate = null,
        ?string $batchNumber = null
    ): Movement {
        if ($item->item_type === 'service') {
            throw new \InvalidArgumentException('Opening balance cannot be posted for service items.');
        }

        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Opening balance quantity must be greater than zero.');
        }

        $locationId = $locationId ?? session('location_id');
        $branchId = $branchId ?? session('branch_id') ?? Auth::user()?->branch_id;
        $userId = $userId ?? Auth::id();
        $movementDate = $movementDate ?: now()->toDateString();
        $reference = $reference ?: ('Opening Balance - ' . ($item->code ?? $item->name));
        $reason = $reason ?: 'Opening balance on item create/import';
        $totalCost = $quantity * $unitCost;
        $expiryDate = $expiryDate ? trim($expiryDate) : null;
        if ($expiryDate === '') {
            $expiryDate = null;
        }

        if (empty($locationId)) {
            throw new \InvalidArgumentException('Please select a branch/location before posting an opening balance.');
        }

        if (empty($branchId)) {
            throw new \InvalidArgumentException('Please select a branch before posting an opening balance.');
        }

        // Expiry is optional here so Inventory → Opening Balances can still omit it.
        // Item create/import validate and require expiry_date when track_expiry is on.

        $stockService = new InventoryStockService();
        $currentStock = $stockService->getItemStockAtLocation($item->id, $locationId);
        $newStock = $currentStock + $quantity;

        $movement = Movement::create([
            'branch_id' => $branchId,
            'location_id' => $locationId,
            'item_id' => $item->id,
            'user_id' => $userId,
            'movement_type' => 'opening_balance',
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'reference' => $reference,
            'reason' => $reason,
            'notes' => $notes,
            'movement_date' => $movementDate,
            'balance_before' => $currentStock,
            'balance_after' => $newStock,
        ]);

        $inventoryAccountId = SystemSetting::where('key', 'inventory_default_inventory_account')->value('value');
        $openingBalanceAccountId = SystemSetting::where('key', 'inventory_default_opening_balance_account')->value('value');

        if ($totalCost > 0) {
            if (empty($inventoryAccountId) || empty($openingBalanceAccountId)) {
                throw new \InvalidArgumentException(
                    'Inventory and Opening Balance accounts must be configured in Inventory Settings before posting an opening balance.'
                );
            }

            GlTransaction::create([
                'chart_account_id' => $inventoryAccountId,
                'amount' => $totalCost,
                'nature' => 'debit',
                'transaction_id' => $movement->id,
                'transaction_type' => 'opening_balance',
                'date' => $movementDate,
                'description' => 'Opening balance - ' . ($item->name ?? 'Item'),
                'branch_id' => $branchId,
                'user_id' => $userId,
            ]);

            GlTransaction::create([
                'chart_account_id' => $openingBalanceAccountId,
                'amount' => $totalCost,
                'nature' => 'credit',
                'transaction_id' => $movement->id,
                'transaction_type' => 'opening_balance',
                'date' => $movementDate,
                'description' => 'Opening balance - ' . ($item->name ?? 'Item'),
                'branch_id' => $branchId,
                'user_id' => $userId,
            ]);
        }

        OpeningBalance::create([
            'company_id' => $item->company_id,
            'branch_id' => $branchId,
            'inventory_location_id' => $locationId,
            'item_id' => $item->id,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'reference' => $reference,
            'notes' => $notes,
            'opened_at' => $movementDate,
            'user_id' => $userId,
        ]);

        $costService = new InventoryCostService();
        $costService->addInventory(
            $item->id,
            $quantity,
            $unitCost,
            'opening_balance',
            $reference,
            $movementDate
        );

        $item->forceFill([
            'has_opening_balance' => true,
            'opening_balance_quantity' => $quantity,
            'opening_balance_value' => $totalCost,
            'track_stock' => true,
        ])->save();

        if ($item->track_expiry && $expiryDate) {
            (new ExpiryStockService())->addStock(
                $item->id,
                $locationId,
                $quantity,
                $unitCost,
                $expiryDate,
                'opening_balance',
                $movement->id,
                $batchNumber,
                $reference
            );
        }

        return $movement;
    }
}
