<?php

namespace App\Console\Commands;

use App\Models\Inventory\Movement;
use App\Models\InventoryCostLayer;
use App\Services\InventoryCostService;
use App\Services\InventoryStockService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RevertInventoryTransfer extends Command
{
    protected $signature = 'inventory:revert-transfer
                            {--reference= : Transfer reference to undo (e.g. BULK-TRF-20261117-192209)}
                            {--dry-run : Preview what would be reverted without writing}
                            {--force : Skip confirmation prompt}
                            {--skip-insufficient : Skip items that no longer have enough stock at destination}';

    protected $description = 'Undo a bulk inventory transfer by reference (deletes paired transfer_out/transfer_in movements)';

    public function handle(InventoryStockService $stockService, InventoryCostService $costService): int
    {
        $reference = trim((string) $this->option('reference'));
        if ($reference === '') {
            $this->error('Provide --reference= (e.g. BULK-TRF-20261117-192209).');
            return Command::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $skipInsufficient = (bool) $this->option('skip-insufficient');

        $outs = Movement::with('item:id,name,code')
            ->where('reference', $reference)
            ->where('movement_type', 'transfer_out')
            ->orderBy('id')
            ->get();

        if ($outs->isEmpty()) {
            $this->warn("No transfer_out movements found for reference [{$reference}].");
            return Command::SUCCESS;
        }

        $plan = [];
        $skipped = [];
        $totalQty = 0.0;

        foreach ($outs as $out) {
            $itemId = (int) $out->item_id;
            $qty = (float) $out->quantity;

            $in = Movement::where('reference', $reference)
                ->where('movement_type', 'transfer_in')
                ->where('item_id', $itemId)
                ->where('quantity', $qty)
                ->orderBy('id')
                ->first();

            if (!$in) {
                // Fallback: match by item only if quantity drifted
                $in = Movement::where('reference', $reference)
                    ->where('movement_type', 'transfer_in')
                    ->where('item_id', $itemId)
                    ->orderBy('id')
                    ->first();
            }

            if (!$in) {
                $skipped[] = [
                    'item_id' => $itemId,
                    'code' => $out->item->code ?? (string) $itemId,
                    'reason' => 'No matching transfer_in',
                    'qty' => $qty,
                ];
                continue;
            }

            $destStock = $stockService->getItemStockAtLocation($itemId, (int) $in->location_id);
            if ($destStock + 0.00001 < $qty) {
                $skipped[] = [
                    'item_id' => $itemId,
                    'code' => $out->item->code ?? (string) $itemId,
                    'reason' => 'Insufficient dest stock (have ' . number_format($destStock, 2) . ', need ' . number_format($qty, 2) . ')',
                    'qty' => $qty,
                ];
                continue;
            }

            $plan[] = [
                'out' => $out,
                'in' => $in,
                'item_id' => $itemId,
                'code' => $out->item->code ?? (string) $itemId,
                'name' => $out->item->name ?? 'Unknown',
                'qty' => $qty,
                'from_location_id' => (int) $out->location_id,
                'to_location_id' => (int) $in->location_id,
                'unit_cost' => (float) $out->unit_cost,
            ];
            $totalQty += $qty;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "Revert plan for [{$reference}]");
        $this->line('  Revertable items: ' . count($plan) . ' | Qty: ' . number_format($totalQty, 2));
        $this->line('  Skipped items: ' . count($skipped));

        if (!empty($plan)) {
            $this->table(
                ['Item ID', 'Code', 'Name', 'Qty', 'From Loc', 'To Loc'],
                collect($plan)->take(30)->map(fn ($row) => [
                    $row['item_id'],
                    $row['code'],
                    mb_substr($row['name'], 0, 40),
                    number_format($row['qty'], 2),
                    $row['from_location_id'],
                    $row['to_location_id'],
                ])->all()
            );
            if (count($plan) > 30) {
                $this->line('... and ' . (count($plan) - 30) . ' more items');
            }
        }

        if (!empty($skipped)) {
            $this->warn('Skipped:');
            foreach (array_slice($skipped, 0, 20) as $row) {
                $this->line("  - {$row['code']}: {$row['reason']}");
            }
            if (count($skipped) > 20) {
                $this->line('  ... and ' . (count($skipped) - 20) . ' more');
            }
        }

        if (empty($plan)) {
            $this->warn('Nothing to revert.');
            return !empty($skipped) ? Command::FAILURE : Command::SUCCESS;
        }

        if (!$skipInsufficient && !empty($skipped)) {
            $this->error('Some items cannot be reverted. Re-run with --skip-insufficient to revert the rest, or free stock first.');
            return Command::FAILURE;
        }

        if ($dryRun) {
            return Command::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm('Delete ' . count($plan) . ' transfer pair(s) and restore source stock?')) {
            $this->info('Cancelled.');
            return Command::SUCCESS;
        }

        $reverted = 0;
        $failed = [];

        DB::transaction(function () use ($plan, $stockService, $costService, $reference, &$reverted, &$failed) {
            Movement::withoutBalanceRecalculation(function () use ($plan, $stockService, $costService, $reference, &$reverted, &$failed) {
                $pairs = [];

                foreach ($plan as $row) {
                    /** @var Movement $out */
                    $out = $row['out'];
                    /** @var Movement $in */
                    $in = $row['in'];
                    $itemId = $row['item_id'];
                    $qty = $row['qty'];

                    // Re-check dest stock inside transaction
                    $destStock = $stockService->getItemStockAtLocation($itemId, (int) $in->location_id);
                    if ($destStock + 0.00001 < $qty) {
                        $failed[] = "{$row['code']}: insufficient dest stock during revert";
                        continue;
                    }

                    try {
                        // Remove destination transfer_in cost layer(s) created by the bulk transfer
                        InventoryCostLayer::where('item_id', $itemId)
                            ->where('reference', $reference)
                            ->where('transaction_type', 'transfer_in')
                            ->delete();

                        // Restore FIFO consumption / remove negative transfer_out cost layers
                        $costService->restoreInventoryCostLayers(
                            $itemId,
                            $qty,
                            $row['unit_cost'],
                            $reference,
                            'transfer_out'
                        );

                        $pairs[] = [$itemId, (int) $out->location_id];
                        $pairs[] = [$itemId, (int) $in->location_id];

                        $in->delete();
                        $out->delete();
                        $reverted++;
                    } catch (\Throwable $e) {
                        $failed[] = "{$row['code']}: {$e->getMessage()}";
                    }
                }

                return $pairs;
            });
        });

        $this->info("Reverted {$reverted} item pair(s).");

        if (!empty($failed)) {
            $this->warn('Failures:');
            foreach (array_slice($failed, 0, 20) as $message) {
                $this->line('  - ' . $message);
            }
        }

        Log::info('inventory:revert-transfer completed', [
            'reference' => $reference,
            'reverted' => $reverted,
            'skipped' => count($skipped),
            'failed' => count($failed),
        ]);

        return empty($failed) ? Command::SUCCESS : Command::FAILURE;
    }
}
