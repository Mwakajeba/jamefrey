<?php

namespace App\Support;

use App\Jobs\ProcessSalesDocumentItemsJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class SalesDocumentJobDispatcher
{
    public static function dispatch(string $documentType, int $documentId, array $items, array $context = []): void
    {
        $replacementItems = array_values($context['replacement_items'] ?? []);
        unset($context['replacement_items']);

        $path = 'sales-document-jobs/' . $documentType . '/' . $documentId . '_' . uniqid('', true) . '.json';
        Storage::disk('local')->put($path, json_encode([
            'items' => array_values($items),
            'replacement_items' => $replacementItems,
        ]));

        LargeLineItemJob::mark($documentType, $documentId, 'queued', [
            'expected' => count($items),
            'processed' => 0,
            'message' => 'Queued for background processing…',
        ]);

        ProcessSalesDocumentItemsJob::dispatch(
            $documentType,
            $documentId,
            $path,
            $context,
            count($items)
        );

        QueueWorkerStarter::kick('sales-documents');
    }

    public static function processingResponse(string $message, string $redirectUrl, int $count, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'success' => true,
            'processing' => true,
            'message' => $message,
            'items_count' => $count,
            'redirect_url' => $redirectUrl,
        ], $extra));
    }
}
