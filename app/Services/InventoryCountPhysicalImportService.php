<?php

namespace App\Services;

use App\Models\Inventory\CountEntry;
use App\Models\Inventory\ImportBatch;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class InventoryCountPhysicalImportService
{
    private const CHUNK_SIZE = 500;

    public function importFromStoredFile(string $filePath, int $sessionId, int $userId, ImportBatch $batch): array
    {
        set_time_limit(0);

        if (!file_exists($filePath)) {
            throw new \RuntimeException("Import file not found: {$filePath}");
        }

        $batch->markAsProcessing();

        $entriesByCode = $this->buildEntryMap($sessionId);
        $data = Excel::toArray([], $filePath)[0] ?? [];

        if (empty($data)) {
            throw new \RuntimeException('Excel file is empty');
        }

        $totalRows = max(count($data) - 1, 0);
        $batch->update(['total_rows' => $totalRows]);

        $imported = 0;
        $errors = [];
        $pendingUpdates = [];

        for ($i = 1; $i < count($data); $i++) {
            $row = $data[$i];

            if (!is_array($row) || count($row) < 3) {
                continue;
            }

            $itemCode = trim((string) ($row[0] ?? ''));
            if ($itemCode === '') {
                continue;
            }

            $lookupKey = strtoupper($itemCode);
            $entry = $entriesByCode[$lookupKey] ?? null;

            if (!$entry) {
                $errors[] = 'Row ' . ($i + 1) . ": Item code '{$itemCode}' not found in session";
                continue;
            }

            try {
                $pendingUpdates[] = $this->buildUpdateRow($entry, $row, $userId);
            } catch (\Throwable $e) {
                $errors[] = 'Row ' . ($i + 1) . ': ' . $e->getMessage();
                continue;
            }

            if (count($pendingUpdates) >= self::CHUNK_SIZE) {
                $imported += $this->flushUpdates($pendingUpdates);
                $pendingUpdates = [];
                $this->updateBatchProgress($batch, $imported, count($errors));
            }
        }

        if (!empty($pendingUpdates)) {
            $imported += $this->flushUpdates($pendingUpdates);
        }

        $errorLog = !empty($errors) ? json_encode(array_slice($errors, 0, 200)) : null;
        $batch->markAsCompleted($imported, count($errors), $errorLog);

        if (file_exists($filePath)) {
            unlink($filePath);
        }

        Log::info('Inventory count physical import completed', [
            'batch_id' => $batch->id,
            'session_id' => $sessionId,
            'imported' => $imported,
            'errors' => count($errors),
        ]);

        return [
            'imported' => $imported,
            'errors' => $errors,
        ];
    }

    private function buildEntryMap(int $sessionId): array
    {
        $map = [];

        CountEntry::query()
            ->where('count_session_id', $sessionId)
            ->with('item:id,code')
            ->select(['id', 'item_id', 'count_session_id'])
            ->chunkById(1000, function ($entries) use (&$map) {
                foreach ($entries as $entry) {
                    $code = trim((string) ($entry->item->code ?? ''));
                    if ($code !== '') {
                        $map[strtoupper($code)] = $entry;
                    }
                }
            });

        return $map;
    }

    private function buildUpdateRow(CountEntry $entry, array $row, int $userId): array
    {
        $physicalQty = $row[2] ?? 0;
        if (!is_numeric($physicalQty)) {
            throw new \InvalidArgumentException("Physical quantity must be a number for item '{$entry->item->code}'");
        }

        $physicalQty = (float) $physicalQty;
        if ($physicalQty < 0) {
            throw new \InvalidArgumentException('Physical quantity cannot be negative');
        }

        $condition = trim((string) ($row[3] ?? 'good')) ?: 'good';
        $lotNumber = $this->nullableString($row[4] ?? null);
        $batchNumber = $this->nullableString($row[5] ?? null);
        $expiryDate = $this->parseExpiryDate($row[6] ?? null);
        $remarks = $this->nullableString($row[7] ?? null);
        $now = now();

        return [
            'id' => $entry->id,
            'physical_quantity' => $physicalQty,
            'condition' => $condition,
            'lot_number' => $lotNumber,
            'batch_number' => $batchNumber,
            'expiry_date' => $expiryDate,
            'remarks' => $remarks,
            'counted_by' => $userId,
            'counted_at' => $now,
            'status' => 'counted',
            'updated_at' => $now,
        ];
    }

    private function flushUpdates(array $updates): int
    {
        if (empty($updates)) {
            return 0;
        }

        DB::transaction(function () use ($updates) {
            foreach (array_chunk($updates, 200) as $chunk) {
                CountEntry::upsert(
                    $chunk,
                    ['id'],
                    [
                        'physical_quantity',
                        'condition',
                        'lot_number',
                        'batch_number',
                        'expiry_date',
                        'remarks',
                        'counted_by',
                        'counted_at',
                        'status',
                        'updated_at',
                    ]
                );
            }
        });

        return count($updates);
    }

    private function updateBatchProgress(ImportBatch $batch, int $imported, int $errorCount): void
    {
        $batch->update([
            'imported_rows' => $imported,
            'error_rows' => $errorCount,
        ]);
    }

    private function nullableString(mixed $value): ?string
    {
        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    private function parseExpiryDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return Carbon::instance(
                \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)
            )->format('Y-m-d');
        }

        return Carbon::parse((string) $value)->format('Y-m-d');
    }
}
