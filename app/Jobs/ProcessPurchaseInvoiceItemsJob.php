<?php

namespace App\Jobs;

use App\Models\Assets\Asset;
use App\Models\Purchase\PurchaseInvoice;
use App\Models\Purchase\PurchaseInvoiceItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ProcessPurchaseInvoiceItemsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $tries = 3;

    public $timeout = 600;

    public $backoff = [15, 60, 120];

    public function __construct(
        private int $invoiceId,
        private ?array $itemsData = null,
        private float $discountAmount = 0,
        private float $withholdingTaxAmount = 0,
        private ?string $itemsPayloadPath = null
    ) {
        $this->onQueue('purchase-invoice');
    }

    public static function cacheKey(int $invoiceId): string
    {
        return "purchase_invoice_items_job:{$invoiceId}";
    }

    public function handle(): void
    {
        $cacheKey = self::cacheKey($this->invoiceId);
        Cache::put($cacheKey, [
            'status' => 'processing',
            'expected' => is_array($this->itemsData) ? count($this->itemsData) : 0,
            'processed' => 0,
            'message' => 'Processing purchase invoice items…',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        $invoice = PurchaseInvoice::find($this->invoiceId);
        if (!$invoice) {
            Cache::put($cacheKey, [
                'status' => 'failed',
                'expected' => 0,
                'processed' => 0,
                'message' => 'Invoice not found.',
                'updated_at' => now()->toIso8601String(),
            ], now()->addHours(2));
            Log::error('ProcessPurchaseInvoiceItemsJob: Invoice not found', [
                'invoice_id' => $this->invoiceId,
            ]);
            return;
        }

        $itemsDataToProcess = $this->loadItemsPayload($invoice);

        Cache::put($cacheKey, [
            'status' => 'processing',
            'expected' => count($itemsDataToProcess),
            'processed' => 0,
            'message' => 'Processing purchase invoice items…',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        Log::info('ProcessPurchaseInvoiceItemsJob: Starting', [
            'invoice_id' => $this->invoiceId,
            'items_count' => count($itemsDataToProcess),
        ]);

        DB::beginTransaction();
        try {
            $invoice->items()->delete();

            $subtotal = 0;
            $vatAmount = 0;
            $processedCount = 0;
            $hasPackQty = Schema::hasColumn('purchase_invoice_items', 'pack_quantity');
            $hasPackCost = Schema::hasColumn('purchase_invoice_items', 'pack_cost');
            $hasItemType = Schema::hasColumn('purchase_invoice_items', 'item_type');
            $hasAssetId = Schema::hasColumn('purchase_invoice_items', 'asset_id');

            foreach (array_chunk($itemsDataToProcess, 50) as $batchIndex => $batch) {
                Log::info('ProcessPurchaseInvoiceItemsJob: Processing batch', [
                    'invoice_id' => $this->invoiceId,
                    'batch_index' => $batchIndex + 1,
                    'batch_size' => count($batch),
                ]);

                foreach ($batch as $line) {
                    if (!is_array($line)) {
                        continue;
                    }

                    $qty = (float) ($line['quantity'] ?? 0);
                    $unit = (float) ($line['unit_cost'] ?? 0);
                    $base = $qty * $unit;
                    $vatType = $line['vat_type'] ?? 'no_vat';
                    $rate = (float) ($line['vat_rate'] ?? 0);
                    $vat = 0;

                    if ($vatType === 'inclusive' && $rate > 0) {
                        $vat = $base * ($rate / (100 + $rate));
                    } elseif ($vatType === 'exclusive' && $rate > 0) {
                        $vat = $base * ($rate / 100);
                    }
                    $lineTotal = $vatType === 'exclusive' ? $base + $vat : $base;

                    $itemType = $line['item_type'] ?? 'inventory';
                    if (!empty($line['asset_id'])) {
                        $itemType = 'asset';
                    } elseif (!empty($line['inventory_item_id'])) {
                        $itemType = 'inventory';
                    }

                    $assetId = null;
                    if ($itemType === 'asset') {
                        if (empty($line['asset_id'])) {
                            throw new \Exception(
                                'Asset ID is required. Assets must be created separately before adding to purchase invoice.'
                            );
                        }
                        $assetId = $line['asset_id'];
                        $asset = Asset::where('id', $assetId)
                            ->where('company_id', $invoice->company_id)
                            ->first();
                        if (!$asset) {
                            throw new \Exception('Selected asset not found or does not belong to your company.');
                        }
                    }

                    $row = [
                        'purchase_invoice_id' => $invoice->id,
                        'inventory_item_id' => $itemType === 'inventory' ? ($line['inventory_item_id'] ?? null) : null,
                        'grn_item_id' => $line['grn_item_id'] ?? null,
                        'description' => $line['description'] ?? null,
                        'quantity' => $qty,
                        'unit_cost' => $unit,
                        'vat_type' => $vatType,
                        'vat_rate' => $rate,
                        'vat_amount' => $vat,
                        'line_total' => $lineTotal,
                        'expiry_date' => $itemType === 'inventory' ? ($line['expiry_date'] ?? null) : null,
                        'batch_number' => $itemType === 'inventory' ? ($line['batch_number'] ?? null) : null,
                    ];
                    if ($hasItemType) {
                        $row['item_type'] = $itemType;
                    }
                    if ($hasAssetId) {
                        $row['asset_id'] = $assetId;
                    }
                    if ($hasPackQty) {
                        $row['pack_quantity'] = $line['pack_quantity'] ?? null;
                    }
                    if ($hasPackCost) {
                        $row['pack_cost'] = $line['pack_cost'] ?? null;
                    }

                    PurchaseInvoiceItem::create($row);

                    $subtotal += ($vatType === 'inclusive') ? ($base - $vat) : $base;
                    $vatAmount += $vat;
                    $processedCount++;
                }

                Cache::put($cacheKey, [
                    'status' => 'processing',
                    'expected' => count($itemsDataToProcess),
                    'processed' => $processedCount,
                    'message' => "Processed {$processedCount} of " . count($itemsDataToProcess) . ' items…',
                    'updated_at' => now()->toIso8601String(),
                ], now()->addHours(2));
            }

            $invoice->update([
                'subtotal' => $subtotal,
                'vat_amount' => $vatAmount,
                'discount_amount' => $this->discountAmount,
                'withholding_tax_amount' => $this->withholdingTaxAmount,
                'total_amount' => max(0, $subtotal + $vatAmount - $this->discountAmount - $this->withholdingTaxAmount),
                'status' => 'open',
            ]);

            $invoice->load('items');
            $invoice->postGlTransactions();
            $invoice->postInventoryMovements();
            if (method_exists($invoice, 'updateAssetPurchases')) { $invoice->updateAssetPurchases(); }

            DB::commit();

            if ($this->itemsPayloadPath && Storage::disk('local')->exists($this->itemsPayloadPath)) {
                Storage::disk('local')->delete($this->itemsPayloadPath);
            }

            Cache::put($cacheKey, [
                'status' => 'completed',
                'expected' => count($itemsDataToProcess),
                'processed' => $processedCount,
                'message' => 'Purchase invoice items processed successfully.',
                'updated_at' => now()->toIso8601String(),
            ], now()->addHours(2));

            Log::info('ProcessPurchaseInvoiceItemsJob: Completed successfully', [
                'invoice_id' => $this->invoiceId,
                'invoice_number' => $invoice->invoice_number,
                'processed_count' => $processedCount,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Cache::put($cacheKey, [
                'status' => 'failed',
                'expected' => count($itemsDataToProcess ?? []),
                'processed' => 0,
                'message' => $e->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ], now()->addHours(2));
            Log::error('ProcessPurchaseInvoiceItemsJob: Failed', [
                'invoice_id' => $this->invoiceId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            throw $e;
        }
    }

    public function failed(?\Throwable $exception): void
    {
        Cache::put(self::cacheKey($this->invoiceId), [
            'status' => 'failed',
            'expected' => is_array($this->itemsData) ? count($this->itemsData) : 0,
            'processed' => 0,
            'message' => $exception?->getMessage() ?: 'Failed to process purchase invoice items.',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        Log::error('ProcessPurchaseInvoiceItemsJob: Job failed permanently', [
            'invoice_id' => $this->invoiceId,
            'error' => $exception?->getMessage(),
        ]);
    }

    private function loadItemsPayload(PurchaseInvoice $invoice): array
    {
        if ($this->itemsPayloadPath && Storage::disk('local')->exists($this->itemsPayloadPath)) {
            $decoded = json_decode(Storage::disk('local')->get($this->itemsPayloadPath), true);
            if (is_array($decoded) && count($decoded) > 0) {
                return $decoded;
            }
        }

        if (!empty($this->itemsData) && count($this->itemsData) > 0) {
            return $this->itemsData;
        }

        $existingItems = $invoice->items()->get();
        if ($existingItems->isEmpty()) {
            throw new \Exception(
                'No items data provided and no items found in database. ' .
                'The items array may have been truncated during queue serialization.'
            );
        }

        $itemsDataToProcess = [];
        foreach ($existingItems as $item) {
            $itemsDataToProcess[] = [
                'inventory_item_id' => $item->inventory_item_id,
                'asset_id' => $item->asset_id ?? null,
                'item_type' => $item->item_type ?? null,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'pack_quantity' => $item->pack_quantity ?? null,
                'pack_cost' => $item->pack_cost ?? null,
                'unit_cost' => $item->unit_cost,
                'vat_type' => $item->vat_type,
                'vat_rate' => $item->vat_rate,
                'grn_item_id' => $item->grn_item_id,
                'expiry_date' => $item->expiry_date?->format('Y-m-d'),
                'batch_number' => $item->batch_number,
            ];
        }

        Log::info('ProcessPurchaseInvoiceItemsJob: Reconstructed items from database', [
            'invoice_id' => $this->invoiceId,
            'items_reconstructed' => count($itemsDataToProcess),
        ]);

        return $itemsDataToProcess;
    }
}
