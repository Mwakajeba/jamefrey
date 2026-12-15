<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class LargeLineItemJob
{
    public static function cacheKey(string $documentType, int $documentId): string
    {
        return "large_line_items_job:{$documentType}:{$documentId}";
    }

    public static function mark(string $documentType, int $documentId, string $status, array $extra = []): void
    {
        Cache::put(self::cacheKey($documentType, $documentId), array_merge([
            'status' => $status,
            'expected' => $extra['expected'] ?? 0,
            'processed' => $extra['processed'] ?? 0,
            'message' => $extra['message'] ?? null,
            'updated_at' => now()->toIso8601String(),
        ], $extra), now()->addHours(2));
    }

    public static function storePayload(string $folder, int $documentId, array $items): string
    {
        $path = trim($folder, '/') . '/' . $documentId . '_' . uniqid('', true) . '.json';
        Storage::disk('local')->put($path, json_encode(array_values($items)));

        return $path;
    }

    public static function readPayload(?string $path): array
    {
        if (!$path || !Storage::disk('local')->exists($path)) {
            return [];
        }

        $decoded = json_decode(Storage::disk('local')->get($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function deletePayload(?string $path): void
    {
        if ($path && Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    public static function status(string $documentType, int $documentId): array
    {
        return Cache::get(self::cacheKey($documentType, $documentId), [
            'status' => 'unknown',
            'expected' => 0,
            'processed' => 0,
            'message' => null,
        ]);
    }
}
