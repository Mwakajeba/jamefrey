<?php

namespace App\Services\Purchase;

use App\Models\Inventory\Item as InventoryItem;
use App\Models\Payment;
use App\Models\PaymentItem;
use App\Models\Purchase\CashPurchase;
use App\Models\Purchase\CashPurchaseItem;
use App\Models\Purchase\DebitNote;
use App\Models\Purchase\GoodsReceipt;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseQuotation;
use App\Models\Purchase\PurchaseQuotationItem;
use App\Models\Purchase\PurchaseRequisition;
use App\Models\SystemSetting;
use App\Services\DebitNoteService;
use App\Services\InventoryPackPurchaseService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PurchaseDocumentItemsProcessor
{
    public function __construct(
        protected PurchaseRequisitionService $requisitions,
        protected DebitNoteService $debitNotes,
        protected InventoryPackPurchaseService $packs
    ) {
    }

    public function process(string $type, int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        match ($type) {
            'quotation' => $this->syncQuotation($documentId, $items, $context, $progress),
            'order' => $this->syncOrder($documentId, $items, $context, $progress),
            'grn' => $this->syncGrn($documentId, $items, $context, $progress),
            'debit_note' => $this->syncDebitNote($documentId, $items, $context, $progress),
            'cash_purchase' => $this->syncCashPurchase($documentId, $items, $context, $progress),
            'requisition' => $this->syncRequisition($documentId, $items, $context, $progress),
            default => throw new \InvalidArgumentException('Unknown purchase document type: ' . $type),
        };
    }

    public function syncQuotation(int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        $quotation = PurchaseQuotation::findOrFail($documentId);
        $isRfq = (bool) ($context['is_rfq'] ?? $quotation->is_request_for_quotation);

        DB::transaction(function () use ($quotation, $items, $isRfq, $progress) {
            $quotation->quotationItems()->delete();
            $total = 0;
            $processed = 0;
            $expected = count($items);

            foreach ($items as $itemData) {
                if (!is_array($itemData)) {
                    continue;
                }

                $lineTotal = $isRfq ? 0 : (float) ($itemData['total_amount'] ?? 0);
                PurchaseQuotationItem::create([
                    'purchase_id' => $quotation->id,
                    'item_id' => $itemData['item_id'] ?? null,
                    'quantity' => $itemData['quantity'] ?? 0,
                    'unit_price' => $isRfq ? 0 : ($itemData['unit_price'] ?? 0),
                    'tax_calculation_type' => 'percentage',
                    'vat_type' => $isRfq ? 'no_vat' : ($itemData['vat_type'] ?? 'no_vat'),
                    'vat_rate' => $isRfq ? 0 : ($itemData['vat_rate'] ?? 0),
                    'tax_amount' => $isRfq ? 0 : ($itemData['vat_amount'] ?? 0),
                    'total_amount' => $isRfq ? 0 : ($itemData['total_amount'] ?? 0),
                ]);
                $total += $lineTotal;
                $processed++;
                $this->tick($progress, $processed, $expected);
            }

            $quotation->update(['total_amount' => $isRfq ? 0 : $total]);
        });
    }

    public function syncOrder(int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        $order = PurchaseOrder::findOrFail($documentId);

        DB::transaction(function () use ($order, $items, $context, $progress) {
            $order->items()->delete();
            $subtotal = 0;
            $totalVatAmount = 0;
            $processed = 0;
            $expected = count($items);

            foreach ($items as $itemData) {
                if (!is_array($itemData)) {
                    continue;
                }

                $mappedVatType = match ($itemData['vat_type'] ?? 'no_vat') {
                    'vat_inclusive', 'inclusive' => 'inclusive',
                    'vat_exclusive', 'exclusive' => 'exclusive',
                    default => 'no_vat',
                };

                $item = new PurchaseOrderItem([
                    'item_id' => $itemData['item_id'],
                    'quantity' => $itemData['quantity'],
                    'cost_price' => $itemData['cost_price'] ?? ($itemData['unit_price'] ?? 0),
                    'tax_calculation_type' => 'percentage',
                    'vat_type' => $mappedVatType,
                    'vat_rate' => $itemData['vat_rate'] ?? 0,
                    'description' => $itemData['description'] ?? null,
                ]);
                $item->calculateTotals();
                $order->items()->save($item);

                $subtotal += $item->subtotal;
                $totalVatAmount += $item->vat_amount;
                $processed++;
                $this->tick($progress, $processed, $expected);
            }

            $discountType = $context['discount_type'] ?? $order->discount_type;
            $discountRate = (float) ($context['discount_rate'] ?? $order->discount_rate ?? 0);
            $taxAmount = (float) ($context['tax_amount'] ?? 0);
            $discountAmount = $discountType === 'percentage'
                ? ($subtotal * ($discountRate / 100))
                : (float) ($context['discount_amount'] ?? 0);

            $order->update([
                'subtotal' => $subtotal,
                'vat_amount' => $totalVatAmount,
                'tax_amount' => $taxAmount,
                'discount_amount' => $discountAmount,
                'total_amount' => $subtotal + $totalVatAmount + $taxAmount - $discountAmount,
            ]);
        });
    }

    public function syncGrn(int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        $grn = GoodsReceipt::findOrFail($documentId);

        DB::transaction(function () use ($grn, $items, $context, $progress) {
            $grn->items()->delete();
            $totalAmount = 0;
            $totalQty = 0;
            $processed = 0;
            $expected = count($items);

            foreach ($items as $it) {
                if (!is_array($it)) {
                    continue;
                }

                $qtyReceived = (float) ($it['quantity_received'] ?? 0);
                $lineTotal = (float) ($it['unit_cost'] ?? 0) * $qtyReceived;
                $grn->items()->create([
                    'purchase_order_item_id' => $it['purchase_order_item_id'] ?? null,
                    'inventory_item_id' => $it['inventory_item_id'] ?? null,
                    'quantity_ordered' => $it['quantity_ordered'] ?? 0,
                    'quantity_received' => $qtyReceived,
                    'unit_cost' => $it['unit_cost'] ?? 0,
                    'total_cost' => $lineTotal,
                    'vat_type' => $it['vat_type'] ?? 'no_vat',
                    'vat_rate' => $it['vat_rate'] ?? 0,
                    'vat_amount' => $it['vat_amount'] ?? 0,
                ]);
                $totalAmount += $lineTotal;
                $totalQty += $qtyReceived;
                $processed++;
                $this->tick($progress, $processed, $expected);
            }

            if (!empty($context['preserve_header_totals'])) {
                $grn->update([
                    'total_quantity' => $context['total_quantity'] ?? $grn->total_quantity,
                    'total_amount' => $context['total_amount'] ?? $grn->total_amount,
                ]);
            } else {
                $grn->update([
                    'total_quantity' => $totalQty,
                    'total_amount' => $totalAmount,
                ]);
            }
        });
    }

    public function syncDebitNote(int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        $debitNote = DebitNote::findOrFail($documentId);
        $user = !empty($context['user_id'])
            ? \App\Models\User::find($context['user_id'])
            : Auth::user();

        $this->debitNotes->syncItems($debitNote, $items, $user);
        $this->tick($progress, count($items), count($items));
    }

    public function syncCashPurchase(int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        $purchase = CashPurchase::findOrFail($documentId);
        $items = $this->packs->resolvePurchaseLines($items);
        $userId = (int) ($context['user_id'] ?? Auth::id() ?? $purchase->created_by);

        DB::transaction(function () use ($purchase, $items, $userId, $progress) {
            $purchase->items()->delete();
            $processed = 0;
            $expected = count($items);

            foreach ($items as $line) {
                if (!is_array($line)) {
                    continue;
                }

                $inventoryItemId = $line['inventory_item_id'] ?? null;
                if (!$inventoryItemId) {
                    throw new \RuntimeException('Inventory item is required.');
                }

                $item = InventoryItem::findOrFail($inventoryItemId);
                $row = new CashPurchaseItem([
                    'inventory_item_id' => $inventoryItemId,
                    'description' => $line['description'] ?? $item->description,
                    'unit_of_measure' => $item->unit_of_measure,
                    'quantity' => $line['quantity'],
                    'pack_quantity' => $line['pack_quantity'] ?? null,
                    'pack_cost' => $line['pack_cost'] ?? null,
                    'unit_cost' => $line['unit_cost'],
                    'vat_type' => $line['vat_type'],
                    'vat_rate' => $line['vat_rate'] ?? 0,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'batch_number' => $line['batch_number'] ?? null,
                ]);
                $row->calculateLine();
                $purchase->items()->save($row);
                $processed++;
                $this->tick($progress, $processed, $expected);
            }

            $purchase->updateTotals();
            $purchase->updateInventory();
            $purchase->createDoubleEntryTransactions();
            $this->upsertCashPurchasePayment($purchase->fresh(), $userId);
        });
    }

    public function syncRequisition(int $documentId, array $items, array $context = [], ?callable $progress = null): void
    {
        $requisition = PurchaseRequisition::findOrFail($documentId);
        $this->requisitions->replaceLines($requisition, $items);
        $this->tick($progress, count($items), count($items));
    }

    private function upsertCashPurchasePayment(CashPurchase $purchase, int $userId): void
    {
        $purchase->loadMissing('bankAccount');

        $payment = Payment::updateOrCreate(
            [
                'reference' => (string) $purchase->id,
                'reference_type' => 'cash_purchase',
            ],
            [
                'amount' => (float) $purchase->total_amount,
                'date' => $purchase->purchase_date,
                'description' => 'Cash purchase payment',
                'bank_account_id' => $purchase->payment_method === 'bank' ? $purchase->bank_account_id : null,
                'payee_type' => 'supplier',
                'payee_id' => $purchase->supplier_id,
                'supplier_id' => $purchase->supplier_id,
                'branch_id' => $purchase->branch_id,
                'user_id' => $userId,
                'approved' => true,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]
        );

        $paymentAccountId = $purchase->payment_method === 'bank' && $purchase->bankAccount
            ? (int) $purchase->bankAccount->chart_account_id
            : (int) (SystemSetting::where('key', 'inventory_default_cash_account')->value('value') ?? 1);

        PaymentItem::updateOrCreate(
            ['payment_id' => $payment->id],
            [
                'chart_account_id' => $paymentAccountId,
                'amount' => (float) $purchase->total_amount,
                'description' => 'Cash purchase payment',
            ]
        );
    }

    private function tick(?callable $progress, int $processed, int $expected): void
    {
        if ($progress && ($processed === $expected || $processed % 50 === 0)) {
            $progress($processed, $expected);
        }
    }
}
