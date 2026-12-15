<?php

namespace App\Jobs;

use App\Models\Sales\SalesProforma;
use App\Services\Sales\SalesProformaItemSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessSalesProformaItemsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 600;

    public $backoff = [15, 60, 120];

    public function __construct(
        private int $proformaId,
        private string $itemsPayloadPath,
        private float $taxAmount = 0,
        private float $headerDiscount = 0,
        private int $expectedItemCount = 0
    ) {
        $this->onQueue('sales-proforma');
    }

    public static function cacheKey(int $proformaId): string
    {
        return "sales_proforma_items_job:{$proformaId}";
    }

    public function handle(SalesProformaItemSyncService $syncService): void
    {
        $cacheKey = self::cacheKey($this->proformaId);

        Cache::put($cacheKey, [
            'status' => 'processing',
            'expected' => $this->expectedItemCount,
            'processed' => 0,
            'message' => 'Creating proforma items…',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        Log::info('ProcessSalesProformaItemsJob: Starting', [
            'proforma_id' => $this->proformaId,
            'payload' => $this->itemsPayloadPath,
            'expected' => $this->expectedItemCount,
        ]);

        $proforma = SalesProforma::find($this->proformaId);
        if (!$proforma) {
            Cache::put($cacheKey, [
                'status' => 'failed',
                'expected' => $this->expectedItemCount,
                'processed' => 0,
                'message' => 'Proforma not found.',
                'updated_at' => now()->toIso8601String(),
            ], now()->addHours(2));
            Log::error('ProcessSalesProformaItemsJob: Proforma not found', [
                'proforma_id' => $this->proformaId,
            ]);
            return;
        }

        if (!Storage::disk('local')->exists($this->itemsPayloadPath)) {
            throw new \RuntimeException("Proforma items payload missing: {$this->itemsPayloadPath}");
        }

        $decoded = json_decode(Storage::disk('local')->get($this->itemsPayloadPath), true);
        if (!is_array($decoded) || count($decoded) === 0) {
            throw new \RuntimeException('Proforma items payload is empty or invalid JSON.');
        }

        $totals = $syncService->sync(
            $proforma,
            $decoded,
            $this->taxAmount,
            $this->headerDiscount
        );

        $proforma->update($totals);

        Storage::disk('local')->delete($this->itemsPayloadPath);

        Cache::put($cacheKey, [
            'status' => 'completed',
            'expected' => count($decoded),
            'processed' => count($decoded),
            'message' => 'Proforma items created successfully.',
            'totals' => $totals,
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        Log::info('ProcessSalesProformaItemsJob: Completed', [
            'proforma_id' => $this->proformaId,
            'items' => count($decoded),
            'totals' => $totals,
        ]);
    }

    public function failed(?\Throwable $exception): void
    {
        Cache::put(self::cacheKey($this->proformaId), [
            'status' => 'failed',
            'expected' => $this->expectedItemCount,
            'processed' => 0,
            'message' => $exception?->getMessage() ?: 'Failed to process proforma items.',
            'updated_at' => now()->toIso8601String(),
        ], now()->addHours(2));

        Log::error('ProcessSalesProformaItemsJob: Failed', [
            'proforma_id' => $this->proformaId,
            'error' => $exception?->getMessage(),
        ]);
    }
}
