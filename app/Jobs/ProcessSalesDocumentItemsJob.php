<?php

namespace App\Jobs;

use App\Services\Sales\SalesDocumentItemSyncService;
use App\Support\LargeLineItemJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessSalesDocumentItemsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 600;

    public $backoff = [15, 60, 120];

    public function __construct(
        private string $documentType,
        private int $documentId,
        private string $itemsPayloadPath,
        private array $context = [],
        private int $expectedItemCount = 0
    ) {
        $this->onQueue('sales-documents');
    }

    public function handle(SalesDocumentItemSyncService $sync): void
    {
        LargeLineItemJob::mark($this->documentType, $this->documentId, 'processing', [
            'expected' => $this->expectedItemCount,
            'processed' => 0,
            'message' => 'Saving line items…',
        ]);

        $this->applyContext();

        $payload = LargeLineItemJob::readPayload($this->itemsPayloadPath);
        $items = $payload['items'] ?? $payload;
        $replacementItems = $payload['replacement_items'] ?? [];
        if (!is_array($items)) {
            $items = [];
        }

        if ($this->expectedItemCount > 0 && count($items) === 0) {
            throw new \RuntimeException('Sales document items payload is empty or missing.');
        }

        Log::info('ProcessSalesDocumentItemsJob: Starting', [
            'type' => $this->documentType,
            'document_id' => $this->documentId,
            'items' => count($items),
            'mode' => $this->context['mode'] ?? null,
        ]);

        DB::beginTransaction();
        try {
            $processed = match ($this->documentType) {
                'order' => $sync->syncOrder($this->documentId, $items, (bool) ($this->context['replace'] ?? false)),
                'delivery' => $sync->syncDelivery($this->documentId, $items, (bool) ($this->context['replace'] ?? false), $this->context),
                'invoice' => $sync->syncInvoice($this->documentId, $items, $this->context),
                'cash_sale' => $sync->syncCashSale($this->documentId, $items, $this->context),
                'credit_note' => $sync->syncCreditNote($this->documentId, $items, $replacementItems, $this->context),
                default => throw new \RuntimeException('Unknown sales document type: ' . $this->documentType),
            };

            DB::commit();
            LargeLineItemJob::deletePayload($this->itemsPayloadPath);

            LargeLineItemJob::mark($this->documentType, $this->documentId, 'completed', [
                'expected' => $processed,
                'processed' => $processed,
                'message' => 'Line items saved successfully.',
            ]);

            Log::info('ProcessSalesDocumentItemsJob: Completed', [
                'type' => $this->documentType,
                'document_id' => $this->documentId,
                'processed' => $processed,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->recordFailure($e);

            $nonRetry = $e instanceof \RuntimeException && (
                str_contains($e->getMessage(), 'Insufficient')
                || str_contains($e->getMessage(), 'exceeds available credit')
                || str_contains($e->getMessage(), 'not found')
            );

            if ($nonRetry) {
                $this->fail($e);
                return;
            }

            throw $e;
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $this->recordFailure($exception);
    }

    private function recordFailure(?\Throwable $exception): void
    {
        LargeLineItemJob::mark($this->documentType, $this->documentId, 'failed', [
            'expected' => $this->expectedItemCount,
            'processed' => 0,
            'message' => $exception?->getMessage() ?: 'Failed to process line items.',
        ]);

        Log::error('ProcessSalesDocumentItemsJob: Failed', [
            'type' => $this->documentType,
            'document_id' => $this->documentId,
            'error' => $exception?->getMessage(),
        ]);
    }

    private function applyContext(): void
    {
        $userId = $this->context['user_id'] ?? null;
        if ($userId) {
            $user = \App\Models\User::find($userId);
            if ($user) {
                Auth::setUser($user);
            }
        }

        try {
            if (!request()->hasSession()) {
                $store = app('session.store');
                $store->start();
                request()->setLaravelSession($store);
            }
            $sessionData = [];
            if (!empty($this->context['location_id'])) {
                $sessionData['location_id'] = $this->context['location_id'];
            }
            if (!empty($this->context['branch_id'])) {
                $sessionData['branch_id'] = $this->context['branch_id'];
            }
            if ($sessionData) {
                session($sessionData);
            }
        } catch (\Throwable $e) {
            Log::warning('ProcessSalesDocumentItemsJob: session context unavailable', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
