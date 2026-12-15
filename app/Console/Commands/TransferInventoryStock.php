<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Inventory\Item;
use App\Models\Inventory\Movement;
use App\Models\InventoryLocation;
use App\Models\User;
use App\Services\InventoryCostService;
use App\Services\InventoryStockService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TransferInventoryStock extends Command
{
    protected $signature = 'inventory:transfer-stock
                            {--from-location= : Source inventory location ID}
                            {--to-location= : Destination inventory location ID}
                            {--from-branch= : Source branch ID (uses its primary location if --from-location omitted)}
                            {--to-branch= : Destination branch ID (uses its primary stock location if --to-location omitted)}
                            {--user_id=1 : User ID recorded on movements}
                            {--date= : Transfer date (Y-m-d), defaults to today}
                            {--reference= : Shared transfer reference}
                            {--dry-run : Preview transfers without writing}
                            {--force : Skip confirmation prompt}';

    protected $description = 'Transfer all positive item quantities from one inventory location to another';

    public function handle(InventoryStockService $stockService, InventoryCostService $costService): int
    {
        try {
            [$fromLocation, $toLocation] = $this->resolveLocations();
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return Command::FAILURE;
        }

        if ($fromLocation->id === $toLocation->id) {
            $this->error('Source and destination locations must be different.');
            return Command::FAILURE;
        }

        $fromBranch = $fromLocation->branch ?? Branch::find($fromLocation->branch_id);
        $toBranch = $toLocation->branch ?? Branch::find($toLocation->branch_id);

        if (!$fromBranch || !$toBranch) {
            $this->error('Could not resolve branch for one of the locations.');
            return Command::FAILURE;
        }

        $userId = (int) $this->option('user_id');
        if (!User::find($userId)) {
            $this->error("User ID {$userId} not found.");
            return Command::FAILURE;
        }

        $transferDate = $this->option('date') ?: now()->toDateString();
        $reference = $this->option('reference') ?: ('BULK-TRF-' . now()->format('Ymd-His'));
        $dryRun = (bool) $this->option('dry-run');

        $stockRows = $stockService->getLocationStockSummary($fromLocation->id);
        if ($stockRows->isEmpty()) {
            $this->info('No positive stock found at source location.');
            return Command::SUCCESS;
        }

        $totalQty = $stockRows->sum('quantity');
        $itemCount = $stockRows->count();

        $this->info(($dryRun ? '[DRY RUN] ' : '') . 'Transfer plan');
        $this->line("  From: [{$fromLocation->id}] {$fromLocation->name} / {$fromBranch->name}");
        $this->line("  To:   [{$toLocation->id}] {$toLocation->name} / {$toBranch->name}");
        $this->line("  Date: {$transferDate}");
        $this->line("  Ref:  {$reference}");
        $this->line('  Items: ' . number_format($itemCount) . ' | Qty: ' . number_format($totalQty, 2));

        if ($dryRun) {
            $this->table(
                ['Item ID', 'Code', 'Name', 'Qty'],
                $stockRows->take(30)->map(fn ($row) => [
                    $row['item_id'],
                    $row['item_code'],
                    mb_substr($row['item_name'], 0, 50),
                    number_format($row['quantity'], 2),
                ])->all()
            );
            if ($itemCount > 30) {
                $this->line('... and ' . ($itemCount - 30) . ' more items');
            }
            return Command::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm("Transfer all {$itemCount} items ({$totalQty} qty) now?")) {
            $this->info('Cancelled.');
            return Command::SUCCESS;
        }

        $transferred = 0;
        $failed = [];

        DB::transaction(function () use (
            $stockRows,
            $stockService,
            $costService,
            $fromLocation,
            $toLocation,
            $fromBranch,
            $toBranch,
            $userId,
            $transferDate,
            $reference,
            &$transferred,
            &$failed
        ) {
            Movement::withoutBalanceRecalculation(function () use (
                $stockRows,
                $stockService,
                $costService,
                $fromLocation,
                $toLocation,
                $fromBranch,
                $toBranch,
                $userId,
                $transferDate,
                $reference,
                &$transferred,
                &$failed
            ) {
                $pairs = [];

                foreach ($stockRows as $row) {
                    $itemId = (int) $row['item_id'];
                    $quantity = (float) $row['quantity'];

                    if ($quantity <= 0) {
                        continue;
                    }

                    $item = Item::find($itemId);
                    if (!$item) {
                        $failed[] = "Item {$itemId} not found";
                        continue;
                    }

                    $available = $stockService->getItemStockAtLocation($itemId, $fromLocation->id);
                    if ($available < $quantity) {
                        $failed[] = "{$item->code}: available {$available}, needed {$quantity}";
                        continue;
                    }

                    $costInfo = $costService->removeInventory(
                        $itemId,
                        $quantity,
                        'transfer_out',
                        $reference,
                        $transferDate,
                        $fromBranch->id,
                        $fromLocation->id
                    );

                    Movement::create([
                        'branch_id' => $fromBranch->id,
                        'location_id' => $fromLocation->id,
                        'item_id' => $itemId,
                        'user_id' => $userId,
                        'movement_type' => 'transfer_out',
                        'quantity' => $quantity,
                        'unit_cost' => $costInfo['average_unit_cost'],
                        'total_cost' => $costInfo['total_cost'],
                        'reference' => $reference,
                        'notes' => 'Bulk transfer to ' . $toBranch->name . ' (' . $toLocation->name . ') via inventory:transfer-stock',
                        'movement_date' => $transferDate,
                        'balance_before' => $available,
                        'balance_after' => $available - $quantity,
                    ]);

                    $costService->addInventory(
                        $itemId,
                        $quantity,
                        $costInfo['average_unit_cost'],
                        'transfer_in',
                        $reference,
                        $transferDate
                    );

                    $destBefore = $stockService->getItemStockAtLocation($itemId, $toLocation->id);

                    Movement::create([
                        'branch_id' => $toBranch->id,
                        'location_id' => $toLocation->id,
                        'item_id' => $itemId,
                        'user_id' => $userId,
                        'movement_type' => 'transfer_in',
                        'quantity' => $quantity,
                        'unit_cost' => $costInfo['average_unit_cost'],
                        'total_cost' => $costInfo['total_cost'],
                        'reference' => $reference,
                        'notes' => 'Bulk transfer from ' . $fromBranch->name . ' (' . $fromLocation->name . ') via inventory:transfer-stock',
                        'movement_date' => $transferDate,
                        'balance_before' => $destBefore,
                        'balance_after' => $destBefore + $quantity,
                    ]);

                    $pairs[] = [$itemId, $fromLocation->id];
                    $pairs[] = [$itemId, $toLocation->id];
                    $transferred++;
                }

                return $pairs;
            });
        });

        if (!empty($failed)) {
            $this->warn('Some items were skipped:');
            foreach (array_slice($failed, 0, 20) as $message) {
                $this->line('  - ' . $message);
            }
        }

        $remaining = $stockService->getLocationStockSummary($fromLocation->id);
        $this->info("Transferred {$transferred} item(s). Source remaining positive stock rows: {$remaining->count()}");

        Log::info('inventory:transfer-stock completed', [
            'from_location_id' => $fromLocation->id,
            'to_location_id' => $toLocation->id,
            'reference' => $reference,
            'transferred' => $transferred,
            'failed' => count($failed),
        ]);

        return empty($failed) ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return array{0: InventoryLocation, 1: InventoryLocation}
     */
    private function resolveLocations(): array
    {
        $fromLocationId = $this->option('from-location');
        $toLocationId = $this->option('to-location');
        $fromBranchId = $this->option('from-branch');
        $toBranchId = $this->option('to-branch');

        if (!$fromLocationId && $fromBranchId) {
            $fromLocationId = $this->primaryLocationIdForBranch((int) $fromBranchId);
        }
        if (!$toLocationId && $toBranchId) {
            $toLocationId = $this->primaryLocationIdForBranch((int) $toBranchId);
        }

        if (!$fromLocationId || !$toLocationId) {
            throw new \InvalidArgumentException(
                'Provide --from-location/--to-location or --from-branch/--to-branch.'
            );
        }

        $fromLocation = InventoryLocation::with('branch')->find($fromLocationId);
        $toLocation = InventoryLocation::with('branch')->find($toLocationId);

        if (!$fromLocation) {
            throw new \InvalidArgumentException("Source location {$fromLocationId} not found.");
        }
        if (!$toLocation) {
            throw new \InvalidArgumentException("Destination location {$toLocationId} not found.");
        }

        return [$fromLocation, $toLocation];
    }

    private function primaryLocationIdForBranch(int $branchId): ?int
    {
        $locations = InventoryLocation::where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id']);

        if ($locations->isEmpty()) {
            return null;
        }

        // Prefer the location that currently holds the most positive stock.
        $stockService = app(InventoryStockService::class);
        $bestId = null;
        $bestQty = -1;

        foreach ($locations as $location) {
            $qty = $stockService->getLocationStockSummary($location->id)->sum('quantity');
            if ($qty > $bestQty) {
                $bestQty = $qty;
                $bestId = $location->id;
            }
        }

        return $bestId ?? $locations->first()->id;
    }
}
