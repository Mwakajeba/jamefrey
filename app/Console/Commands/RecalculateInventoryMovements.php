<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Inventory\Movement;
use App\Models\Inventory\Item;
use App\Services\InventoryStockService;

class RecalculateInventoryMovements extends Command
{
    /**
     * Max mismatch lines printed per item/location in dry-run mode.
     */
    private const DRY_RUN_SAMPLE_LIMIT = 10;

    /**
     * How many distinct item/location pairs to process per DB page.
     */
    private const PAIR_CHUNK_SIZE = 100;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'inventory:recalculate-movements 
                            {--item_id= : Specific item ID to recalculate}
                            {--location_id= : Specific location ID to recalculate}
                            {--company_id= : Company ID to recalculate (processes all items for that company)}
                            {--dry-run : Show what would be updated without making changes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recalculate inventory movement balances chronologically to fix incorrect balances from backdated transactions';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Brief headroom while chunking remains the primary memory fix.
        @ini_set('memory_limit', '512M');

        $itemId = $this->option('item_id');
        $locationId = $this->option('location_id');
        $companyId = $this->option('company_id');
        $dryRun = $this->option('dry-run');

        $this->info('Starting inventory movement recalculation...');
        $this->newLine();

        if ($itemId) {
            $this->info("Filtering by Item ID: {$itemId}");
        }
        if ($locationId) {
            $this->info("Filtering by Location ID: {$locationId}");
        }
        if ($companyId) {
            $this->info("Filtering by Company ID: {$companyId}");
        }

        $stockService = app(InventoryStockService::class);
        $totalProcessed = 0;
        $totalUpdated = 0;
        $lastPairId = 0;

        // Page distinct pairs by MIN(id) so we never load all company pairs at once.
        // (chunkById cannot be used safely with GROUP BY / MIN(id).)
        do {
            $pairs = $this->pairPageQuery($itemId, $locationId, $companyId, $lastPairId)
                ->limit(self::PAIR_CHUNK_SIZE)
                ->get();

            if ($pairs->isEmpty()) {
                break;
            }

            foreach ($pairs as $pair) {
                $lastPairId = (int) $pair->pair_id;

                $item = Item::query()->find($pair->item_id, ['id', 'name']);
                if (!$item) {
                    $this->warn("Item ID {$pair->item_id} not found, skipping...");
                    continue;
                }

                $this->info("Processing Item: {$item->name} (ID: {$pair->item_id}) at Location ID: {$pair->location_id}");

                if ($dryRun) {
                    [$processed, $updated] = $this->dryRunPair(
                        (int) $pair->item_id,
                        (int) $pair->location_id
                    );
                    $totalProcessed += $processed;
                    $totalUpdated += $updated;
                } else {
                    $count = Movement::where('item_id', $pair->item_id)
                        ->where('location_id', $pair->location_id)
                        ->count();
                    $totalProcessed += $count;

                    $updated = $stockService->recalculateMovementBalances(
                        (int) $pair->item_id,
                        (int) $pair->location_id
                    );
                    $totalUpdated += $updated;

                    if ($updated > 0) {
                        $this->info("  ✓ Updated {$updated} movements for this item/location");
                    } else {
                        $this->line('  - No updates needed');
                    }
                }

                $this->newLine();
            }

            unset($pairs);
        } while (true);

        $this->newLine();
        $this->info('Recalculation complete!');
        $this->info("Total movements processed: {$totalProcessed}");

        if ($dryRun) {
            $this->warn('DRY RUN MODE: No changes were made. Run without --dry-run to apply changes.');
            $this->info("Total movements that would be updated: {$totalUpdated}");
        } else {
            $this->info("Total movements updated: {$totalUpdated}");
        }

        return 0;
    }

    /**
     * Build a paged query of distinct item_id/location_id pairs after $afterPairId.
     */
    private function pairPageQuery($itemId, $locationId, $companyId, int $afterPairId)
    {
        $query = Movement::query()
            ->selectRaw('MIN(id) as pair_id, item_id, location_id')
            ->groupBy('item_id', 'location_id')
            ->havingRaw('MIN(id) > ?', [$afterPairId])
            ->orderBy('pair_id');

        if ($itemId) {
            $query->where('item_id', $itemId);
        }

        if ($locationId) {
            $query->where('location_id', $locationId);
        }

        if ($companyId) {
            $query->whereHas('item', function ($q) use ($companyId) {
                $q->where('company_id', $companyId);
            });
        }

        return $query;
    }

    /**
     * Stream one pair's movements, print a bounded sample of mismatches, discard as we go.
     *
     * @return array{0: int, 1: int} [processed count, would-update count]
     */
    private function dryRunPair(int $itemId, int $locationId): array
    {
        $movements = Movement::query()
            ->where('item_id', $itemId)
            ->where('location_id', $locationId)
            ->orderBy('movement_date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursor();

        $currentBalance = 0.0;
        $processed = 0;
        $updatedCount = 0;
        $samplesShown = 0;

        foreach ($movements as $movement) {
            $processed++;
            $newBalanceBefore = $currentBalance;
            $newBalanceAfter = $currentBalance;

            if (in_array($movement->movement_type, ['opening_balance', 'transfer_in', 'purchased', 'adjustment_in'], true)) {
                $newBalanceAfter = $currentBalance + (float) $movement->quantity;
            } elseif (in_array($movement->movement_type, ['transfer_out', 'sold', 'adjustment_out', 'write_off'], true)) {
                $newBalanceAfter = $currentBalance - (float) $movement->quantity;
            }

            $currentBalance = $newBalanceAfter;

            $needsUpdate = abs((float) $movement->balance_before - $newBalanceBefore) > 0.01
                || abs((float) $movement->balance_after - $newBalanceAfter) > 0.01;

            if ($needsUpdate) {
                $updatedCount++;

                if ($samplesShown < self::DRY_RUN_SAMPLE_LIMIT) {
                    $this->line("  [DRY RUN] Movement ID {$movement->id} ({$movement->movement_type}):");
                    $this->line("    Balance Before: {$movement->balance_before} → {$newBalanceBefore}");
                    $this->line("    Balance After: {$movement->balance_after} → {$newBalanceAfter}");
                    $samplesShown++;
                }
            }
        }

        if ($updatedCount > $samplesShown) {
            $this->line('  ... and ' . ($updatedCount - $samplesShown) . ' more mismatch(es) for this pair');
        }

        if ($updatedCount > 0) {
            $this->info("  ✓ Would update {$updatedCount} movements for this item/location");
        } else {
            $this->line('  - No updates needed');
        }

        return [$processed, $updatedCount];
    }
}
