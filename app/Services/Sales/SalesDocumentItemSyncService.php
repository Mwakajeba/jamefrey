<?php

namespace App\Services\Sales;

use App\Models\Customer;
use App\Models\Inventory\Item as InventoryItem;
use App\Models\Inventory\Movement as InventoryMovement;
use App\Models\Sales\CashSale;
use App\Models\Sales\CashSaleItem;
use App\Models\Sales\CreditNote;
use App\Models\Sales\Delivery;
use App\Models\Sales\DeliveryItem;
use App\Models\Sales\SalesInvoice;
use App\Models\Sales\SalesInvoiceItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\CreditNoteService;
use App\Services\InventoryCostService;
use App\Services\InventoryStockService;
use Illuminate\Support\Facades\Auth;

class SalesDocumentItemSyncService
{
    public function syncOrder(int $orderId, array $items, bool $replace): int
    {
        $order = SalesOrder::findOrFail($orderId);
        if ($replace) {
            $order->items()->delete();
        }

        $inventory = $this->inventoryMap($items);
        $count = 0;
        foreach ($items as $itemData) {
            if (!is_array($itemData)) {
                continue;
            }
            $inventoryItem = $inventory->get((int) ($itemData['inventory_item_id'] ?? 0));
            if (!$inventoryItem) {
                throw new \RuntimeException('Inventory item not found: ' . ($itemData['inventory_item_id'] ?? ''));
            }

            $quantity = (float) ($itemData['quantity'] ?? 0);
            $unitPrice = (float) ($itemData['unit_price'] ?? 0);
            SalesOrderItem::create([
                'sales_order_id' => $order->id,
                'inventory_item_id' => $inventoryItem->id,
                'item_name' => $itemData['item_name'] ?? $inventoryItem->name,
                'item_code' => $itemData['item_code'] ?? $inventoryItem->code,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'unit_of_measure' => $itemData['unit_of_measure'] ?? $inventoryItem->unit_of_measure ?? 'pcs',
                'available_stock' => $inventoryItem->current_stock ?? 0,
                'vat_type' => $itemData['vat_type'] ?? 'no_vat',
                'vat_rate' => $itemData['vat_rate'] ?? 0,
                'vat_amount' => $itemData['vat_amount'] ?? 0,
                'discount_type' => $itemData['discount_type'] ?? 'percentage',
                'discount_rate' => $itemData['discount_rate'] ?? 0,
                'discount_amount' => $itemData['discount_amount'] ?? 0,
                'line_total' => $itemData['line_total'] ?? ($quantity * $unitPrice),
                'notes' => $itemData['notes'] ?? ($itemData['description'] ?? null),
            ]);
            $count++;
        }

        return $count;
    }

    public function syncDelivery(int $deliveryId, array $items, bool $replace, array $context = []): int
    {
        $delivery = Delivery::findOrFail($deliveryId);
        if ($replace) {
            $delivery->items()->delete();
        }

        $inventory = $this->inventoryMap($items);
        $orderItems = collect();
        if (!empty($context['linked_order_id'])) {
            $orderItems = SalesOrderItem::where('sales_order_id', $context['linked_order_id'])->get()->keyBy('inventory_item_id');
        }

        $totalQuantity = 0;
        $totalWeight = 0;
        $count = 0;

        foreach ($items as $itemData) {
            if (!is_array($itemData)) {
                continue;
            }
            $inventoryItem = $inventory->get((int) ($itemData['inventory_item_id'] ?? 0));
            if (!$inventoryItem) {
                throw new \RuntimeException('Inventory item not found: ' . ($itemData['inventory_item_id'] ?? ''));
            }

            $quantity = (float) ($itemData['quantity'] ?? 0);
            $unitWeight = (float) ($itemData['unit_weight'] ?? ($inventoryItem->unit_weight ?? 0));
            $orderItemId = $itemData['sales_order_item_id'] ?? ($orderItems->get($inventoryItem->id)->id ?? null);

            DeliveryItem::create([
                'delivery_id' => $delivery->id,
                'inventory_item_id' => $inventoryItem->id,
                'sales_order_item_id' => $orderItemId,
                'item_name' => $itemData['item_name'] ?? $inventoryItem->name,
                'item_code' => $itemData['item_code'] ?? $inventoryItem->code,
                'quantity' => $quantity,
                'unit_of_measure' => $itemData['unit_of_measure'] ?? $inventoryItem->unit_of_measure ?? 'PCS',
                'unit_price' => $itemData['unit_price'] ?? 0,
                'vat_type' => $itemData['vat_type'] ?? 'inclusive',
                'vat_rate' => $itemData['vat_rate'] ?? 0,
                'vat_amount' => $itemData['vat_amount'] ?? 0,
                'line_total' => $itemData['line_total'] ?? 0,
                'unit_weight' => $unitWeight,
                'location' => $itemData['location'] ?? null,
                'batch_number' => $itemData['batch_number'] ?? null,
                'expiry_date' => $itemData['expiry_date'] ?? null,
            ]);

            $totalQuantity += $quantity;
            $totalWeight += $quantity * $unitWeight;
            $count++;
        }

        $delivery->update([
            'total_quantity' => $totalQuantity,
            'total_weight' => $totalWeight,
        ]);

        return $count;
    }

    public function syncInvoice(int $invoiceId, array $items, array $context): int
    {
        $mode = $context['mode'] ?? 'form_create';

        return match ($mode) {
            'form_update' => $this->syncInvoiceForm($invoiceId, $items, $context, true),
            'form_create' => $this->syncInvoiceForm($invoiceId, $items, $context, false),
            'from_order' => $this->syncInvoiceFromOrder($invoiceId, $items, $context),
            'from_delivery' => $this->syncInvoiceFromDelivery($invoiceId, $items, $context),
            'copy' => $this->copyInvoiceLines($invoiceId, $items),
            default => throw new \RuntimeException('Unknown invoice item mode: ' . $mode),
        };
    }

    public function syncCashSale(int $cashSaleId, array $items, array $context): int
    {
        $mode = $context['mode'] ?? 'form_create';

        return match ($mode) {
            'form_update' => $this->syncCashSaleForm($cashSaleId, $items, $context, true),
            'form_create' => $this->syncCashSaleForm($cashSaleId, $items, $context, false),
            'from_order' => $this->syncCashSaleCopied($cashSaleId, $items, $context, true),
            'from_proforma' => $this->syncCashSaleCopied($cashSaleId, $items, $context, false),
            default => throw new \RuntimeException('Unknown cash sale item mode: ' . $mode),
        };
    }

    public function syncCreditNote(int $creditNoteId, array $items, array $replacementItems, array $context): int
    {
        $creditNote = CreditNote::findOrFail($creditNoteId);
        $user = Auth::user() ?: \App\Models\User::find($context['user_id'] ?? $creditNote->created_by);
        $service = app(CreditNoteService::class);
        $mode = $context['mode'] ?? 'create';

        if ($mode === 'update') {
            if (count($items) > 0) {
                $creditNote->items()->where('is_replacement', false)->delete();
                $service->attachReturnedItems($creditNote, $items, $user);
            }
            if ($creditNote->type === 'exchange') {
                $creditNote->items()->where('is_replacement', true)->delete();
                if (count($replacementItems) > 0) {
                    $service->attachReplacementItems($creditNote, $replacementItems, $user);
                }
            }
            $service->finalizeCreditNoteTotals($creditNote);

            return $creditNote->items()->count();
        }

        $service->attachReturnedItems($creditNote, $items, $user);
        if ($creditNote->type === 'exchange' && count($replacementItems) > 0) {
            $service->attachReplacementItems($creditNote, $replacementItems, $user);
        }
        $service->finalizeCreditNoteTotals($creditNote);

        return count($items) + count($replacementItems);
    }

    private function syncInvoiceForm(int $invoiceId, array $items, array $context, bool $replace): int
    {
        $invoice = SalesInvoice::findOrFail($invoiceId);
        $userId = (int) ($context['user_id'] ?? $invoice->created_by ?? Auth::id());
        $branchId = $context['branch_id'] ?? $invoice->branch_id;
        $locationId = $context['location_id'] ?? session('location_id');

        if ($replace) {
            $this->reverseInvoiceMovements($invoice);
            $invoice->items()->delete();
        }

        $consolidated = [];
        foreach ($items as $itemData) {
            if (!is_array($itemData)) {
                continue;
            }
            $tier = InventoryItem::normalizedPriceTier($itemData['price_tier'] ?? null);
            $itemData['price_tier'] = $tier;
            $key = ($itemData['inventory_item_id'] ?? '') . '|' . $tier;
            if (isset($consolidated[$key])) {
                $consolidated[$key]['quantity'] = (float) $consolidated[$key]['quantity'] + (float) $itemData['quantity'];
            } else {
                $consolidated[$key] = $itemData;
            }
        }

        $inventory = $this->inventoryMap($consolidated);
        $count = 0;
        foreach ($consolidated as $itemData) {
            $inventoryItem = $inventory->get((int) ($itemData['inventory_item_id'] ?? 0));
            if (!$inventoryItem) {
                throw new \RuntimeException('Inventory item not found: ' . ($itemData['inventory_item_id'] ?? ''));
            }

            $quantity = (float) $itemData['quantity'];
            $unitPrice = (float) $itemData['unit_price'];
            $vatType = $itemData['vat_type'];
            $vatRate = (float) $itemData['vat_rate'];
            $subtotal = $quantity * $unitPrice;
            $vatAmount = 0;
            $lineTotal = $subtotal;
            if ($vatType === 'exclusive') {
                $vatAmount = $subtotal * ($vatRate / 100);
                $lineTotal = $subtotal + $vatAmount;
            } elseif ($vatType !== 'no_vat') {
                $vatAmount = $vatRate > 0 ? $subtotal * ($vatRate / (100 + $vatRate)) : 0;
                $lineTotal = $subtotal;
            }

            $invoiceItem = SalesInvoiceItem::create([
                'sales_invoice_id' => $invoice->id,
                'inventory_item_id' => $inventoryItem->id,
                'item_name' => $inventoryItem->name,
                'item_code' => $inventoryItem->code,
                'description' => $inventoryItem->description,
                'unit_of_measure' => $inventoryItem->unit_of_measure,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'price_tier' => InventoryItem::normalizedPriceTier($itemData['price_tier'] ?? null),
                'line_total' => $lineTotal,
                'vat_type' => $vatType,
                'vat_rate' => $vatRate,
                'vat_amount' => $vatAmount,
                'discount_type' => null,
                'discount_rate' => 0,
                'discount_amount' => 0,
                'notes' => $itemData['notes'] ?? null,
            ]);
            $invoiceItem->checkStockAvailability();
            $invoiceItem->save();

            $this->sellInvoiceItem(
                $invoice,
                $invoiceItem,
                $inventoryItem,
                $quantity,
                $userId,
                $branchId,
                $locationId,
                $replace ? 'Stock sold via sales invoice update' : 'Stock sold via sales invoice'
            );
            $count++;
        }

        $invoice->updateTotals();
        $invoice->refresh();

        if (!$replace) {
            $this->assertInvoiceCreditLimit($invoice);
        }

        $invoice->createDoubleEntryTransactions();

        return $count;
    }

    private function syncInvoiceFromOrder(int $invoiceId, array $orderItems, array $context): int
    {
        $invoice = SalesInvoice::findOrFail($invoiceId);
        $userId = (int) ($context['user_id'] ?? Auth::id() ?? $invoice->created_by);
        $locationId = $context['location_id'] ?? session('location_id');
        $inventory = $this->inventoryMap($orderItems);
        $count = 0;

        foreach ($orderItems as $orderItem) {
            if (!is_array($orderItem)) {
                continue;
            }
            $quantity = (float) $orderItem['quantity'];
            $unitPrice = (float) $orderItem['unit_price'];
            $vatType = $orderItem['vat_type'] ?? 'no_vat';
            $vatRate = (float) ($orderItem['vat_rate'] ?? 0);
            $discountType = $orderItem['discount_type'] ?? null;
            $discountRate = (float) ($orderItem['discount_rate'] ?? 0);
            $subtotal = $quantity * $unitPrice;
            $discountAmount = 0;
            if ($discountType === 'percentage' && $discountRate > 0) {
                $discountAmount = $subtotal * ($discountRate / 100);
            } elseif ($discountType === 'fixed') {
                $discountAmount = $discountRate;
            }
            $discountedSubtotal = $subtotal - $discountAmount;
            $vatAmount = 0;
            $lineTotal = $discountedSubtotal;
            if ($vatType === 'exclusive') {
                $vatAmount = $discountedSubtotal * ($vatRate / 100);
                $lineTotal = $discountedSubtotal + $vatAmount;
            } elseif ($vatType !== 'no_vat') {
                $vatAmount = $vatRate > 0 ? $discountedSubtotal * ($vatRate / (100 + $vatRate)) : 0;
                $lineTotal = $discountedSubtotal;
            }

            $invoiceItem = SalesInvoiceItem::create([
                'sales_invoice_id' => $invoice->id,
                'inventory_item_id' => $orderItem['inventory_item_id'] ?? null,
                'item_name' => $orderItem['item_name'] ?? 'Item',
                'item_code' => $orderItem['item_code'] ?? '',
                'description' => $orderItem['description'] ?? ($orderItem['notes'] ?? null),
                'unit_of_measure' => $orderItem['unit_of_measure'] ?? null,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'price_tier' => 'retail',
                'line_total' => $lineTotal,
                'vat_type' => $vatType,
                'vat_rate' => $vatRate,
                'vat_amount' => $vatAmount,
                'discount_type' => null,
                'discount_rate' => 0,
                'discount_amount' => 0,
                'notes' => $orderItem['notes'] ?? null,
            ]);
            $invoiceItem->checkStockAvailability();
            $invoiceItem->save();

            $inventoryItem = $inventory->get((int) ($orderItem['inventory_item_id'] ?? 0));
            if ($inventoryItem && $inventoryItem->track_stock && $inventoryItem->item_type === 'product') {
                $stockService = new InventoryStockService();
                $asOfTimestamp = $invoice->created_at ? $invoice->created_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s');
                $balanceBefore = $stockService->getItemStockAtLocationAsOfDate(
                    $inventoryItem->id,
                    $locationId,
                    $invoice->invoice_date,
                    null,
                    $asOfTimestamp
                );
                $unitCost = $inventoryItem->getCostPriceForBranchOrLocation($invoice->branch_id, $locationId);
                InventoryMovement::create([
                    'item_id' => $inventoryItem->id,
                    'user_id' => $userId,
                    'branch_id' => $invoice->branch_id,
                    'location_id' => $locationId,
                    'movement_type' => 'sold',
                    'quantity' => $quantity,
                    'unit_price' => $unitCost,
                    'unit_cost' => $unitCost,
                    'total_cost' => $quantity * $unitCost,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceBefore - $quantity,
                    'reference' => 'Sales Invoice: ' . $invoice->invoice_number,
                    'reference_type' => 'sales_invoice',
                    'reference_id' => $invoice->id,
                    'notes' => 'Stock out due to order conversion to invoice',
                    'movement_date' => $invoice->invoice_date,
                ]);
                $this->consumeExpiry($invoice, $invoiceItem, $inventoryItem, $locationId, $quantity);
            }
            $count++;
        }

        $invoice->updateTotals();
        $invoice->createDoubleEntryTransactions();

        if (!empty($context['sales_order_id'])) {
            $order = SalesOrder::find($context['sales_order_id']);
            if ($order) {
                $order->update([
                    'status' => 'converted_to_invoice',
                    'updated_by' => $userId,
                ]);
            }
        }

        return $count;
    }

    private function syncInvoiceFromDelivery(int $invoiceId, array $deliveryItems, array $context): int
    {
        $invoice = SalesInvoice::findOrFail($invoiceId);
        $count = 0;
        foreach ($deliveryItems as $deliveryItem) {
            if (!is_array($deliveryItem)) {
                continue;
            }
            SalesInvoiceItem::create([
                'sales_invoice_id' => $invoice->id,
                'inventory_item_id' => $deliveryItem['inventory_item_id'] ?? null,
                'item_name' => $deliveryItem['item_name'] ?? 'Item',
                'item_code' => $deliveryItem['item_code'] ?? '',
                'quantity' => $deliveryItem['quantity'] ?? 0,
                'unit_of_measure' => $deliveryItem['unit_of_measure'] ?? null,
                'unit_price' => $deliveryItem['unit_price'] ?? 0,
                'vat_rate' => $deliveryItem['vat_rate'] ?? 0,
                'vat_type' => $deliveryItem['vat_type'] ?? 'no_vat',
                'vat_amount' => $deliveryItem['vat_amount'] ?? 0,
                'line_total' => $deliveryItem['line_total'] ?? 0,
            ]);
            $count++;
        }

        $transport = (float) ($context['transport_cost'] ?? 0);
        if ($transport > 0) {
            SalesInvoiceItem::create([
                'sales_invoice_id' => $invoice->id,
                'inventory_item_id' => null,
                'item_name' => 'Transport/Delivery Service',
                'item_code' => 'TRANSPORT',
                'quantity' => 1,
                'unit_of_measure' => 'Service',
                'unit_price' => $transport,
                'vat_rate' => 0,
                'vat_type' => 'exclusive',
                'vat_amount' => 0,
                'line_total' => $transport,
            ]);
            $count++;
        }

        $invoice->updateTotals();

        if (!empty($context['delivery_id'])) {
            InventoryMovement::where('reference_type', 'delivery')
                ->where('reference_id', $context['delivery_id'])
                ->update([
                    'reference' => 'Sales Invoice: ' . $invoice->invoice_number,
                    'reference_type' => 'sales_invoice',
                    'reference_id' => $invoice->id,
                    'movement_date' => $invoice->invoice_date,
                ]);
        }

        $invoice->createDoubleEntryTransactions();

        return $count;
    }

    private function copyInvoiceLines(int $invoiceId, array $rows): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row['sales_invoice_id'] = $invoiceId;
            SalesInvoiceItem::create($row);
            $count++;
        }

        return $count;
    }

    private function syncCashSaleForm(int $cashSaleId, array $items, array $context, bool $replace): int
    {
        $cashSale = CashSale::findOrFail($cashSaleId);
        $locationId = $context['location_id'] ?? session('location_id');
        $stockService = new InventoryStockService();

        $originalQuantities = [];
        if ($replace) {
            foreach ($cashSale->items()->get() as $oldItem) {
                $originalQuantities[$oldItem->inventory_item_id] = ($originalQuantities[$oldItem->inventory_item_id] ?? 0) + (float) $oldItem->quantity;
            }
            InventoryMovement::where('reference_type', 'cash_sale')
                ->where('reference_id', $cashSale->id)
                ->delete();
            $cashSale->items()->delete();
        }

        foreach ($items as $itemData) {
            if (!is_array($itemData)) {
                continue;
            }
            $inventoryItem = InventoryItem::find($itemData['inventory_item_id'] ?? 0);
            if (!$inventoryItem) {
                throw new \RuntimeException('Inventory item not found: ' . ($itemData['inventory_item_id'] ?? ''));
            }
            if ($inventoryItem->item_type !== 'service' && $inventoryItem->track_stock) {
                $available = $stockService->getItemStockAtLocation($inventoryItem->id, $locationId);
                if ($replace) {
                    $available += $originalQuantities[$inventoryItem->id] ?? 0;
                }
                if ($available < (float) $itemData['quantity']) {
                    throw new \RuntimeException("Insufficient stock for {$inventoryItem->name}. Available: {$available}, Requested: {$itemData['quantity']}");
                }
            }
        }

        $inventory = $this->inventoryMap($items);
        $count = 0;
        foreach ($items as $itemData) {
            if (!is_array($itemData)) {
                continue;
            }
            $inventoryItem = $inventory->get((int) $itemData['inventory_item_id']);
            $requestedQuantity = (float) $itemData['quantity'];
            $availableStock = 0;
            if ($inventoryItem && $inventoryItem->item_type !== 'service' && $inventoryItem->track_stock) {
                $availableStock = $stockService->getItemStockAtLocation($inventoryItem->id, $locationId);
            }

            $cashSaleItem = CashSaleItem::create([
                'cash_sale_id' => $cashSale->id,
                'inventory_item_id' => $inventoryItem->id,
                'item_name' => $itemData['item_name'] ?? $inventoryItem->name,
                'item_code' => $itemData['item_code'] ?? $inventoryItem->code,
                'description' => $itemData['description'] ?? ($inventoryItem->description ?? ''),
                'unit_of_measure' => $itemData['unit_of_measure'] ?? ($inventoryItem->unit_of_measure ?? ''),
                'quantity' => $requestedQuantity,
                'unit_price' => $itemData['unit_price'],
                'price_tier' => InventoryItem::normalizedPriceTier($itemData['price_tier'] ?? null),
                'line_total' => $itemData['line_total'] ?? 0,
                'vat_type' => $itemData['vat_type'],
                'vat_rate' => $itemData['vat_rate'],
                'vat_amount' => $itemData['vat_amount'] ?? 0,
                'discount_type' => $itemData['discount_type'] ?? null,
                'discount_rate' => $itemData['discount_rate'] ?? 0,
                'discount_amount' => $itemData['discount_amount'] ?? 0,
                'available_stock' => $itemData['available_stock'] ?? $availableStock,
                'reserved_stock' => 0,
                'stock_available' => $availableStock >= $requestedQuantity,
                'notes' => $itemData['notes'] ?? null,
            ]);
            if (method_exists($cashSaleItem, 'calculateLineTotal')) {
                $cashSaleItem->calculateLineTotal();
                $cashSaleItem->save();
            }
            $count++;
        }

        $cashSale->refresh();
        $cashSale->load('items');

        if ($replace) {
            $cashSale->updateInventory();
            foreach ($cashSale->items as $item) {
                if ($item->inventoryItem && $item->inventoryItem->item_type !== 'service' && $item->inventoryItem->track_stock) {
                    $finalStock = $stockService->getItemStockAtLocation($item->inventory_item_id, $locationId);
                    if ($finalStock < 0) {
                        throw new \RuntimeException("Insufficient stock for {$item->inventoryItem->name}. Balance would be {$finalStock}.");
                    }
                }
            }
            $cashSale->updateTotals();
            $this->assertCashDepositBalance($cashSale);
            $cashSale->glTransactions()->delete();
            $cashSale->createDoubleEntryTransactions();
        } else {
            $cashSale->updateTotals();
            $cashSale->processPayment();
            $cashSale->createDoubleEntryTransactions();
        }

        if (!empty($context['sales_order_id'])) {
            SalesOrder::where('id', $context['sales_order_id'])->update([
                'status' => 'delivered',
                'updated_by' => $context['user_id'] ?? null,
            ]);
        }

        return $count;
    }

    private function syncCashSaleCopied(int $cashSaleId, array $rows, array $context, bool $fromOrder): int
    {
        $cashSale = CashSale::findOrFail($cashSaleId);
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row['cash_sale_id'] = $cashSale->id;
            CashSaleItem::create($row);
            $count++;
        }

        $cashSale->load('items');
        if ($fromOrder) {
            $cashSale->updateInventory();
            if (!empty($context['sales_order_id'])) {
                SalesOrder::where('id', $context['sales_order_id'])->update([
                    'status' => 'delivered',
                    'updated_by' => $context['user_id'] ?? null,
                ]);
            }
        } else {
            $cashSale->updateTotals();
        }
        $cashSale->createDoubleEntryTransactions();

        return $count;
    }

    private function reverseInvoiceMovements(SalesInvoice $invoice): void
    {
        $costService = new InventoryCostService();
        $oldMovements = InventoryMovement::where('reference_type', 'sales_invoice')
            ->where('reference_id', $invoice->id)
            ->get();

        foreach ($oldMovements as $oldMovement) {
            $costService->restoreInventoryCostLayers(
                $oldMovement->item_id,
                $oldMovement->quantity,
                $oldMovement->unit_cost,
                'Sales Invoice: ' . $invoice->invoice_number
            );
        }

        InventoryMovement::where('reference_type', 'sales_invoice')
            ->where('reference_id', $invoice->id)
            ->delete();
    }

    private function sellInvoiceItem(
        SalesInvoice $invoice,
        SalesInvoiceItem $invoiceItem,
        InventoryItem $inventoryItem,
        float $quantity,
        int $userId,
        $branchId,
        $locationId,
        string $notes
    ): void {
        if (!$inventoryItem->track_stock || $inventoryItem->item_type !== 'product') {
            return;
        }

        $costService = new InventoryCostService();
        $stockService = new InventoryStockService();
        $balanceBefore = $stockService->getItemStockAtLocation($inventoryItem->id, $locationId);
        $costInfo = $costService->removeInventory(
            $inventoryItem->id,
            $quantity,
            'sale',
            'Sales Invoice: ' . $invoice->invoice_number,
            $invoice->invoice_date,
            $branchId,
            $locationId
        );

        InventoryMovement::create([
            'item_id' => $inventoryItem->id,
            'user_id' => $userId,
            'branch_id' => $branchId,
            'location_id' => $locationId,
            'movement_type' => 'sold',
            'quantity' => $quantity,
            'unit_price' => $costInfo['average_unit_cost'],
            'unit_cost' => $costInfo['average_unit_cost'],
            'total_cost' => $costInfo['total_cost'],
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceBefore - $quantity,
            'reference' => 'Sales Invoice: ' . $invoice->invoice_number,
            'reference_type' => 'sales_invoice',
            'reference_id' => $invoice->id,
            'notes' => $notes,
            'movement_date' => $invoice->invoice_date,
        ]);

        $this->consumeExpiry($invoice, $invoiceItem, $inventoryItem, $locationId, $quantity);
    }

    private function consumeExpiry(SalesInvoice $invoice, SalesInvoiceItem $invoiceItem, InventoryItem $inventoryItem, $locationId, float $quantity): void
    {
        if (!$inventoryItem->track_expiry) {
            return;
        }

        $expiryService = new \App\Services\ExpiryStockService();
        $consumedLayers = $expiryService->consumeStock($inventoryItem->id, $locationId, $quantity, 'FEFO');
        $earliestExpiryDate = $consumedLayers[0]['expiry_date'] ?? null;
        $batchNumbers = array_column($consumedLayers, 'batch_number');
        $invoiceItem->update([
            'batch_number' => !empty($batchNumbers) ? implode(', ', $batchNumbers) : null,
            'expiry_date' => $earliestExpiryDate,
            'expiry_consumption_details' => $consumedLayers,
        ]);
    }

    private function assertInvoiceCreditLimit(SalesInvoice $invoice): void
    {
        $customer = Customer::find($invoice->customer_id);
        if (!$customer || $customer->credit_limit <= 0) {
            return;
        }

        $currentBalance = $customer->getCurrentBalance();
        $availableCredit = $customer->getAvailableCredit();
        $invoiceTotal = $invoice->total_amount;
        if ($invoiceTotal > $availableCredit) {
            $excessAmount = $invoiceTotal - $availableCredit;
            throw new \RuntimeException(
                'Invoice amount (TZS ' . number_format($invoiceTotal, 2) . ') exceeds available credit. ' .
                'Credit Limit: TZS ' . number_format($customer->credit_limit, 2) . ', ' .
                'Current Balance: TZS ' . number_format($currentBalance, 2) . ', ' .
                'Available Credit: TZS ' . number_format($availableCredit, 2) . '. ' .
                'Excess: TZS ' . number_format($excessAmount, 2)
            );
        }
    }

    private function assertCashDepositBalance(CashSale $cashSale): void
    {
        if ($cashSale->payment_method !== 'cash_deposit') {
            return;
        }

        if ($cashSale->cash_deposit_id) {
            $cashDeposit = \App\Models\CashDeposit::find($cashSale->cash_deposit_id);
            if ($cashDeposit && $cashDeposit->amount < $cashSale->total_amount) {
                throw new \RuntimeException(
                    'Insufficient cash deposit balance. Available: ' . number_format($cashDeposit->amount, 2) .
                    ', Required: ' . number_format($cashSale->total_amount, 2)
                );
            }
            return;
        }

        $customer = Customer::find($cashSale->customer_id);
        if ($customer) {
            $totalDepositBalance = $customer->cashDeposits()->sum('amount');
            if ($totalDepositBalance < $cashSale->total_amount) {
                throw new \RuntimeException(
                    'Insufficient customer balance. Available: ' . number_format($totalDepositBalance, 2) .
                    ', Required: ' . number_format($cashSale->total_amount, 2)
                );
            }
        }
    }

    private function inventoryMap(array $items)
    {
        $ids = collect($items)->pluck('inventory_item_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();

        return InventoryItem::whereIn('id', $ids)->get()->keyBy('id');
    }
}
