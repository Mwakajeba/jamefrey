<?php

namespace App\Jobs;

use App\Models\Inventory\Item;
use App\Models\Inventory\ImportBatch;
use App\Services\InventoryItemPricingService;
use App\Services\InventoryOpeningBalanceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportInventoryItems implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $filePath;
    protected $categoryId;
    protected $itemType;
    protected $companyId;
    protected $userId;
    protected $batchId;
    protected $locationId;
    protected $branchId;

    /** Running counter for auto-generated item codes during this import. */
    protected int $nextCodeNumber = 1;

    /** Codes already used within this import to prevent in-batch collisions. */
    protected array $usedCodes = [];

    /** Barcodes already used within this import to prevent in-batch collisions. */
    protected array $usedBarcodes = [];

    public $timeout = 3600;
    public $tries = 3;
    public $backoff = [60, 120, 300];

    public function __construct(
        $filePath,
        $categoryId,
        $itemType,
        $companyId,
        $userId,
        $batchId = null,
        $locationId = null,
        $branchId = null
    ) {
        $this->filePath = $filePath;
        $this->categoryId = $categoryId;
        $this->itemType = $itemType;
        $this->companyId = $companyId;
        $this->userId = $userId;
        $this->batchId = $batchId;
        $this->locationId = $locationId;
        $this->branchId = $branchId;
    }

    public function handle(): void
    {
        $batch = null;
        $pricingService = app(InventoryItemPricingService::class);

        try {
            Log::info('Starting import job', [
                'file' => $this->filePath,
                'batch_id' => $this->batchId,
            ]);

            if ($this->batchId) {
                $batch = ImportBatch::find($this->batchId);
                if ($batch) {
                    $batch->markAsProcessing();
                }
            }

            if (!file_exists($this->filePath)) {
                throw new \Exception("CSV file not found: {$this->filePath}");
            }

            $csvData = $this->readCsvRows($this->filePath);
            if (empty($csvData)) {
                throw new \Exception('CSV file is empty');
            }

            $header = array_shift($csvData);
            $this->validateHeader($header, $pricingService);

            $imported = 0;
            $errors = [];
            $openingBalancesPosted = 0;
            $batchSize = 100;
            $items = [];
            $autoGenerateCode = $pricingService->isAutoGenerateItemCodeEnabled();
            $openingBalanceService = app(InventoryOpeningBalanceService::class);

            // Seed the running code counter once so batched inserts don't collide.
            $this->nextCodeNumber = $autoGenerateCode
                ? $pricingService->resolveNextCodeNumber($this->companyId)
                : 1;
            $this->usedCodes = [];
            $this->usedBarcodes = [];

            foreach ($csvData as $rowIndex => $row) {
                if (count($row) !== count($header)) {
                    $errors[] = 'Row ' . ($rowIndex + 2) . ': Column count mismatch';
                    continue;
                }

                $data = array_combine($header, $row);

                if (empty(trim($data['name'] ?? ''))) {
                    continue;
                }

                if (!$autoGenerateCode && empty(trim($data['code'] ?? ''))) {
                    continue;
                }

                try {
                    $openingQty = 0;
                    if ($this->itemType === 'product' && isset($data['quantity']) && is_numeric($data['quantity'])) {
                        $openingQty = (float) $data['quantity'];
                    }

                    $itemRow = $this->buildItemRow($data, $pricingService, $autoGenerateCode, $openingQty);

                    if ($openingQty > 0) {
                        if (!empty($items)) {
                            Item::insert($items);
                            $imported += count($items);
                            $items = [];
                        }

                        $expiryDate = trim((string) ($data['expiry_date'] ?? ''));
                        $batchNumber = trim((string) ($data['batch_number'] ?? ''));
                        if ($batchNumber === '') {
                            $batchNumber = null;
                        }

                        DB::transaction(function () use (
                            $itemRow,
                            $openingQty,
                            $openingBalanceService,
                            $expiryDate,
                            $batchNumber,
                            &$imported,
                            &$openingBalancesPosted
                        ) {
                            unset($itemRow['created_at'], $itemRow['updated_at']);
                            $item = Item::create($itemRow);
                            $openingBalanceService->record(
                                $item,
                                $openingQty,
                                (float) ($item->unit_cost ?? $item->cost_price ?? 0),
                                $this->locationId,
                                $this->branchId,
                                $this->userId,
                                'Opening Balance - ' . $item->code,
                                'Opening balance posted on item import',
                                null,
                                null,
                                $expiryDate !== '' ? $expiryDate : null,
                                $batchNumber
                            );
                            $imported++;
                            $openingBalancesPosted++;
                        });
                    } else {
                        $items[] = $itemRow;
                    }
                } catch (\Exception $e) {
                    $errors[] = 'Row ' . ($rowIndex + 2) . ': ' . $e->getMessage();
                    continue;
                }

                if (count($items) >= $batchSize) {
                    Item::insert($items);
                    $imported += count($items);
                    $items = [];
                }
            }

            if (!empty($items)) {
                Item::insert($items);
                $imported += count($items);
            }

            $message = "Successfully imported {$imported} inventory items.";
            if ($openingBalancesPosted > 0) {
                $message .= " Posted opening balances for {$openingBalancesPosted} item(s).";
            }
            if (!empty($errors)) {
                $message .= ' ' . count($errors) . ' errors occurred.';
                Log::warning($message, ['errors' => $errors]);
            } else {
                Log::info($message);
            }

            if ($batch) {
                $batch->markAsCompleted($imported, count($errors), json_encode($errors));
            }

            if (file_exists($this->filePath)) {
                unlink($this->filePath);
            }
        } catch (\Exception $e) {
            Log::error('Inventory items import failed: ' . $e->getMessage(), [
                'file' => $this->filePath,
                'company_id' => $this->companyId,
                'user_id' => $this->userId,
                'trace' => $e->getTraceAsString(),
            ]);

            if ($batch) {
                $batch->markAsFailed($e->getMessage());
            }

            throw $e;
        } finally {
            if (file_exists($this->filePath)) {
                unlink($this->filePath);
            }
        }
    }

    /**
     * Read and parse a CSV file, converting non-UTF-8 content (e.g. Excel
     * Windows-1252 exports) so MySQL utf8mb4 accepts accented characters.
     */
    private function readCsvRows(string $filePath): array
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \Exception("Unable to read CSV file: {$filePath}");
        }

        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $content = $this->ensureUtf8($content);

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $rows[] = str_getcsv($line);
        }

        return $rows;
    }

    private function ensureUtf8(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        foreach (['Windows-1252', 'ISO-8859-1', 'UTF-8'] as $from) {
            $converted = @mb_convert_encoding($value, 'UTF-8', $from);
            if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
                return $converted;
            }
        }

        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
        return $converted !== false ? $converted : $value;
    }

    private function validateHeader(array $header, InventoryItemPricingService $pricingService): void
    {
        $requiredColumns = ['name', 'unit_price'];
        if (!$pricingService->isAutoGenerateItemCodeEnabled()) {
            $requiredColumns[] = 'code';
        }

        $missingColumns = array_diff($requiredColumns, $header);
        if (!empty($missingColumns)) {
            throw new \Exception('Missing required columns: ' . implode(', ', $missingColumns));
        }
    }

    private function buildItemRow(array $data, InventoryItemPricingService $pricingService, bool $autoGenerateCode = false, float $openingQty = 0): array
    {
        $hasWholesaleCol = array_key_exists('has_wholesale', $data);
        $wholesalePriceCol = array_key_exists('wholesale_unit_price', $data);

        $wantsWholesale = false;
        if ($hasWholesaleCol) {
            $wantsWholesale = $this->parseBoolean($data['has_wholesale'] ?? '');
        }

        $wholesaleUnitPrice = null;
        if ($wantsWholesale) {
            $rawWs = $wholesalePriceCol ? trim((string) ($data['wholesale_unit_price'] ?? '')) : '';
            if ($rawWs === '' || !is_numeric($rawWs) || (float) $rawWs <= 0) {
                throw new \Exception('wholesale_unit_price is required and must be greater than 0 when has_wholesale is Yes');
            }
            $wholesaleUnitPrice = (float) $rawWs;
        }

        $packSize = isset($data['pack_size']) && is_numeric($data['pack_size'])
            ? (float) $data['pack_size']
            : 1;

        if ($packSize <= 0) {
            throw new \Exception('pack_size must be greater than zero');
        }

        $packCost = 0;
        if (isset($data['pack_cost']) && is_numeric($data['pack_cost'])) {
            $packCost = (float) $data['pack_cost'];
        } elseif (isset($data['cost_price']) && is_numeric($data['cost_price'])) {
            $packCost = (float) $data['cost_price'];
        }

        if ($packCost < 0) {
            throw new \Exception('pack_cost cannot be negative');
        }

        if ($openingQty > 0) {
            $hasCost = (isset($data['pack_cost']) && is_numeric($data['pack_cost']))
                || (isset($data['cost_price']) && is_numeric($data['cost_price']));
            if (!$hasCost) {
                throw new \Exception('pack_cost (or cost_price) is required when quantity (opening balance) is greater than 0');
            }
        }

        if ($openingQty > 0 && (empty($this->locationId) || empty($this->branchId))) {
            throw new \Exception('Branch/location must be selected before importing items with opening balance quantity');
        }

        $trackExpiry = $this->parseBoolean($data['track_expiry'] ?? '');
        if ($openingQty > 0 && $trackExpiry) {
            $expiryDate = trim((string) ($data['expiry_date'] ?? ''));
            if ($expiryDate === '') {
                throw new \Exception('expiry_date is required when track_expiry is Yes and quantity (opening balance) is greater than 0');
            }
            try {
                \Carbon\Carbon::parse($expiryDate);
            } catch (\Exception $e) {
                throw new \Exception('expiry_date must be a valid date (YYYY-MM-DD)');
            }
        }

        $useProfitMargin = $this->parseBoolean($data['use_profit_margin'] ?? '');
        $profitMargin = null;
        if ($useProfitMargin) {
            $profitMargin = isset($data['profit_margin']) && is_numeric($data['profit_margin'])
                ? (float) $data['profit_margin']
                : $pricingService->getDefaultProfitMargin($this->companyId);

            if ($profitMargin < 0) {
                throw new \Exception('profit_margin cannot be negative');
            }
        }

        $attributes = $pricingService->prepareItemAttributes([
            'name' => $this->ensureUtf8(trim($data['name'])),
            'code' => $this->resolveItemCode($data, $pricingService, $autoGenerateCode),
            'description' => isset($data['description']) ? $this->ensureUtf8(trim($data['description'])) : null,
            'item_type' => $this->itemType,
            'unit_of_measure' => isset($data['unit_of_measure'])
                ? $this->ensureUtf8(trim($data['unit_of_measure']))
                : null,
            'pack_size' => $packSize,
            'pack_cost' => $packCost,
            'use_profit_margin' => $useProfitMargin,
            'profit_margin' => $profitMargin,
            'unit_price' => is_numeric($data['unit_price'] ?? null) ? (float) $data['unit_price'] : 0,
        ], null, $this->companyId);

        if ($useProfitMargin && $attributes['unit_price'] < $attributes['unit_cost']) {
            throw new \Exception('Selling price cannot be below unit cost when profit margin is enabled');
        }

        if (empty($attributes['code'])) {
            throw new \Exception('Item code is required');
        }

        $this->usedCodes[strtoupper($attributes['code'])] = true;

        $barcode = $this->resolveOptionalBarcode($data);

        return [
            'company_id' => $this->companyId,
            'category_id' => $this->categoryId,
            'name' => $attributes['name'],
            'code' => $attributes['code'],
            'barcode' => $barcode,
            'description' => $attributes['description'] ?? null,
            'item_type' => $this->itemType,
            'unit_of_measure' => $attributes['unit_of_measure'] ?? null,
            'pack_size' => $attributes['pack_size'],
            'pack_cost' => $attributes['pack_cost'],
            'unit_cost' => $attributes['unit_cost'],
            'use_profit_margin' => $attributes['use_profit_margin'],
            'profit_margin' => $attributes['profit_margin'],
            'cost_price' => $attributes['cost_price'],
            'unit_price' => $attributes['unit_price'],
            'has_wholesale' => $wantsWholesale,
            'wholesale_unit_price' => $wholesaleUnitPrice,
            'minimum_stock' => isset($data['minimum_stock']) && is_numeric($data['minimum_stock']) ? $data['minimum_stock'] : null,
            'maximum_stock' => isset($data['maximum_stock']) && is_numeric($data['maximum_stock']) ? $data['maximum_stock'] : null,
            'reorder_level' => isset($data['reorder_level']) && is_numeric($data['reorder_level']) ? $data['reorder_level'] : null,
            'is_active' => true,
            'track_stock' => $this->itemType === 'product',
            'track_expiry' => $this->parseBoolean($data['track_expiry'] ?? ''),
            'has_opening_balance' => false,
            'opening_balance_quantity' => 0,
            'opening_balance_value' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Optional barcode for POS scanning. Empty cells become null.
     */
    private function resolveOptionalBarcode(array $data): ?string
    {
        if (!inventory_barcode_enabled() || !array_key_exists('barcode', $data)) {
            return null;
        }

        $barcode = trim((string) $data['barcode']);
        if ($barcode === '') {
            return null;
        }

        $key = mb_strtolower($barcode);
        if (isset($this->usedBarcodes[$key])) {
            throw new \Exception("Duplicate barcode in import file: {$barcode}");
        }

        $exists = Item::query()
            ->whereRaw('LOWER(barcode) = ?', [$key])
            ->exists();

        if ($exists) {
            throw new \Exception("Barcode already exists: {$barcode}");
        }

        $this->usedBarcodes[$key] = true;

        return $barcode;
    }

    /**
     * Resolve a unique item code for an imported row.
     *
     * When auto-generation is enabled, codes are produced from an in-memory
     * running counter so batched inserts (which have not hit the DB yet) do not
     * collide. Provided codes are validated against both the DB and codes already
     * seen earlier in this same import file.
     */
    private function resolveItemCode(array $data, InventoryItemPricingService $pricingService, bool $autoGenerateCode): string
    {
        $providedCode = trim((string) ($data['code'] ?? ''));

        if ($autoGenerateCode && $providedCode === '') {
            do {
                $code = $pricingService->formatItemCode($this->nextCodeNumber);
                $this->nextCodeNumber++;
                $taken = isset($this->usedCodes[strtoupper($code)]) || Item::where('code', $code)->exists();
            } while ($taken);

            return $code;
        }

        if ($providedCode === '') {
            throw new \Exception('Item code is required');
        }

        if (isset($this->usedCodes[strtoupper($providedCode)])) {
            throw new \Exception('Duplicate item code in file: ' . $providedCode);
        }

        if (Item::where('code', $providedCode)->exists()) {
            throw new \Exception('Item code already exists: ' . $providedCode);
        }

        return $providedCode;
    }

    private function parseBoolean(mixed $value): bool
    {
        $raw = strtolower(trim((string) $value));

        return $raw !== '' && in_array($raw, ['yes', 'true', '1', 'y'], true);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Inventory items import job failed after retries: ' . $exception->getMessage(), [
            'file' => $this->filePath,
            'company_id' => $this->companyId,
            'user_id' => $this->userId,
        ]);

        if ($this->batchId) {
            $batch = ImportBatch::find($this->batchId);
            if ($batch) {
                $batch->markAsFailed($exception->getMessage());
            }
        }

        if (file_exists($this->filePath)) {
            unlink($this->filePath);
        }
    }
}
