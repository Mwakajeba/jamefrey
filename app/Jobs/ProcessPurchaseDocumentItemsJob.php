<?php

namespace App\Jobs;

use App\Services\Purchase\PurchaseDocumentItemsProcessor;
use App\Support\LargeLineItemJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ProcessPurchaseDocumentItemsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $timeout = 600;

    public $backoff = [15, 60, 120];

    public $uniqueFor = 3600;

    public function __construct(
        public string $documentType,
        public int $documentId,
        public ?string $payloadPath = null,
        public array $context = []
    ) {
        $this->onQueue('purchase-documents');
    }

    public function uniqueId(): string
    {
        return $this->documentType . ':' . $this->documentId;
    }

    public static function enqueue(string $type, int $documentId, array $items, array $context = []): string
    {
        $context = array_merge([
            'user_id' => Auth::id(),
            'branch_id' => session('branch_id'),
            'location_id' => session('location_id'),
        ], $context);

        $path = LargeLineItemJob::storePayload('purchase-document-jobs/' . $type, $documentId, $items);
        LargeLineItemJob::mark($type, $documentId, 'queued', [
            'expected' => count($items),
            'processed' => 0,
            'message' => 'Queued for background processing.',
        ]);

        static::dispatch($type, $documentId, $path, $context);

        return $path;
    }

    public function handle(PurchaseDocumentItemsProcessor $processor): void
    {
        $this->restoreContext();

        $items = LargeLineItemJob::readPayload($this->payloadPath);
        $expected = count($items);

        LargeLineItemJob::mark($this->documentType, $this->documentId, 'processing', [
            'expected' => $expected,
            'processed' => 0,
            'message' => 'Processing purchase document items.',
        ]);

        Log::info('ProcessPurchaseDocumentItemsJob: Starting', [
            'type' => $this->documentType,
            'document_id' => $this->documentId,
            'items' => $expected,
        ]);

        if ($expected === 0) {
            throw new \RuntimeException('Purchase document items payload is empty or missing.');
        }

        try {
            $processor->process(
                $this->documentType,
                $this->documentId,
                $items,
                $this->context,
                function (int $processed, int $total) {
                    LargeLineItemJob::mark($this->documentType, $this->documentId, 'processing', [
                        'expected' => $total,
                        'processed' => $processed,
                        'message' => "Processed {$processed} of {$total} items.",
                    ]);
                }
            );

            LargeLineItemJob::deletePayload($this->payloadPath);
            LargeLineItemJob::mark($this->documentType, $this->documentId, 'completed', [
                'expected' => $expected,
                'processed' => $expected,
                'message' => 'Line items processed successfully.',
            ]);

            Log::info('ProcessPurchaseDocumentItemsJob: Completed', [
                'type' => $this->documentType,
                'document_id' => $this->documentId,
                'items' => $expected,
            ]);
        } catch (\Throwable $e) {
            LargeLineItemJob::mark($this->documentType, $this->documentId, 'failed', [
                'expected' => $expected,
                'processed' => 0,
                'message' => $e->getMessage(),
            ]);
            Log::error('ProcessPurchaseDocumentItemsJob: Failed', [
                'type' => $this->documentType,
                'document_id' => $this->documentId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function failed(?\Throwable $exception): void
    {
        LargeLineItemJob::mark($this->documentType, $this->documentId, 'failed', [
            'expected' => 0,
            'processed' => 0,
            'message' => $exception?->getMessage() ?: 'Failed to process purchase document items.',
        ]);
    }

    private function restoreContext(): void
    {
        if (!empty($this->context['user_id'])) {
            Auth::loginUsingId((int) $this->context['user_id']);
        }
        if (!empty($this->context['branch_id'])) {
            session(['branch_id' => $this->context['branch_id']]);
        }
        if (!empty($this->context['location_id'])) {
            session(['location_id' => $this->context['location_id']]);
        }
    }
}
