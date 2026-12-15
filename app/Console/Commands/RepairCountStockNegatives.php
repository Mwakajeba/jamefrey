<?php

namespace App\Console\Commands;

use App\Models\Inventory\CountAdjustment;
use App\Models\Inventory\CountEntry;
use App\Models\Inventory\CountSession;
use App\Models\Inventory\Movement;
use App\Models\Inventory\StockLevel;
use App\Services\InventoryStockService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RepairCountStockNegatives extends Command
{
    protected $signature = 'inventory:repair-count-stock
                            {--session= : Count session number, e.g. CNT-20261111-0001}
                            {--dry-run : Show what would change without writing}';

    protected $description = 'Repair stock distorted by count complete posting against inflated system qty (opening-balance fallback)';

    public function handle(InventoryStockService $stockService): int
    {
        $sessionNumber = $this->option('session');
        $dryRun = (bool) $this->option('dry-run');

        $query = CountSession::query()->where('status', 'completed');
        if ($sessionNumber) {
            $query->where('session_number', $sessionNumber);
        }

        $sessions = $query->orderByDesc('id')->get();
        if ($sessions->isEmpty()) {
            $this->error($sessionNumber
                ? "No completed session found for {$sessionNumber}"
                : 'No completed count sessions found.');
            return self::FAILURE;
        }

        if ($dryRun) {
            $this->warn('DRY RUN — no changes will be saved.');
        }

        $totalFixed = 0;
        $totalZeroed = 0;
        $totalSkipped = 0;

        foreach ($sessions as $session) {
            $this->info("Session {$session->session_number} (location {$session->inventory_location_id})");

            $result = $this->repairSession($session, $stockService, $dryRun);
            $totalFixed += $result['fixed'];
            $totalZeroed += $result['zeroed'];
            $totalSkipped += $result['skipped'];

            $this->line("  fixed={$result['fixed']} zeroed={$result['zeroed']} skipped={$result['skipped']} remaining_negatives={$result['negatives']}");
        }

        $this->newLine();
        $this->info("Done. fixed={$totalFixed} zeroed={$totalZeroed} skipped={$totalSkipped}");
        if ($dryRun) {
            $this->warn('Re-run without --dry-run to apply.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{fixed:int,zeroed:int,skipped:int,negatives:int}
     */
    private function repairSession(CountSession $session, InventoryStockService $stockService, bool $dryRun): array
    {
        $locId = (int) $session->inventory_location_id;
        $fixed = 0;
        $zeroed = 0;
        $skipped = 0;

        $adjustments = CountAdjustment::with(['variance.entry', 'item'])
            ->where('count_session_id', $session->id)
            ->whereNotNull('movement_id')
            ->get();

        if ($adjustments->isEmpty()) {
            return ['fixed' => 0, 'zeroed' => 0, 'skipped' => 0, 'negatives' => $this->countNegatives($session, $stockService)];
        }

        // Align stock as-of count end to physical; leave movements created after count end alone
        // (including backdated POS/purchases whose movement_date is before count end).
        $countEnd = $session->count_end_time;
        $countEndTs = $countEnd ? $countEnd->format('Y-m-d H:i:s') : null;

        $runner = function () use ($adjustments, $session, $stockService, $locId, $dryRun, $countEndTs, &$fixed, &$zeroed, &$skipped) {
            foreach ($adjustments as $adj) {
                $entry = $adj->variance->entry
                    ?? CountEntry::where('count_session_id', $session->id)
                        ->where('item_id', $adj->item_id)
                        ->first();

                if (!$entry || $entry->physical_quantity === null) {
                    $skipped++;
                    continue;
                }

                $physical = (float) $entry->physical_quantity;
                $movement = Movement::find($adj->movement_id);
                if (!$movement) {
                    $skipped++;
                    continue;
                }

                $live = (float) $stockService->getItemStockAtLocation($adj->item_id, $locId);
                $currentNeeded = in_array($movement->movement_type, ['adjustment_out', 'sold', 'transfer_out', 'write_off'], true)
                    ? -(float) $movement->quantity
                    : (float) $movement->quantity;
                $stockWithoutAdj = $live - $currentNeeded;

                $postCountNet = 0.0;
                if ($countEndTs) {
                    $postCountNet = (float) Movement::query()
                        ->where('item_id', $adj->item_id)
                        ->where('location_id', $locId)
                        ->where('id', '!=', $movement->id)
                        ->where('created_at', '>', $countEndTs)
                        ->selectRaw('
                            SUM(CASE
                                WHEN movement_type IN ("opening_balance", "transfer_in", "purchased", "adjustment_in")
                                THEN quantity
                                WHEN movement_type IN ("transfer_out", "sold", "adjustment_out", "write_off")
                                THEN -quantity
                                ELSE 0
                            END) as net
                        ')
                        ->value('net');
                }

                $stockAtCount = $stockWithoutAdj - $postCountNet;
                $needed = round($physical - $stockAtCount, 2);

                $code = $adj->item->code ?? ('#'.$adj->item_id);

                if (abs($needed - $currentNeeded) < 0.0001) {
                    $skipped++;
                    continue;
                }

                if (abs($needed) < 0.0001) {
                    $this->line("  ZERO {$code}: remove false adjustment (physical={$physical}, at_count={$stockAtCount}, post={$postCountNet})");
                    if (!$dryRun) {
                        $movement->delete();
                        $adj->movement_id = null;
                        $adj->adjustment_quantity = 0;
                        $adj->adjustment_value = 0;
                        $adj->save();
                        $stockService->recalculateMovementBalances((int) $adj->item_id, $locId);
                    }
                    $zeroed++;
                    $fixed++;
                    continue;
                }

                $newType = $needed > 0 ? 'adjustment_in' : 'adjustment_out';
                $newQty = abs($needed);
                $this->line("  FIX  {$code}: needed={$needed} physical={$physical} at_count={$stockAtCount} post={$postCountNet} was={$currentNeeded}");

                if (!$dryRun) {
                    $unitCost = (float) $movement->unit_cost;
                    $movement->movement_type = $newType;
                    $movement->quantity = $newQty;
                    $movement->total_cost = round($newQty * $unitCost, 2);
                    $movement->save();

                    $adj->adjustment_type = $needed > 0 ? 'surplus' : 'shortage';
                    $adj->adjustment_quantity = $needed;
                    $adj->adjustment_value = round($newQty * $unitCost, 2);
                    $adj->save();

                    $stockService->recalculateMovementBalances((int) $adj->item_id, $locId);

                    $final = (float) $stockService->getItemStockAtLocation($adj->item_id, $locId);
                    $stockLevel = StockLevel::where('item_id', $adj->item_id)
                        ->where('inventory_location_id', $locId)
                        ->first();
                    if ($stockLevel) {
                        $stockLevel->quantity = $final;
                        $stockLevel->save();
                    }
                }

                $fixed++;
            }
        };

        if ($dryRun) {
            $runner();
        } else {
            try {
                DB::transaction($runner);
            } catch (Throwable $e) {
                $this->error('  Failed: '.$e->getMessage());
                return ['fixed' => 0, 'zeroed' => 0, 'skipped' => $skipped, 'negatives' => -1];
            }
        }

        return [
            'fixed' => $fixed,
            'zeroed' => $zeroed,
            'skipped' => $skipped,
            'negatives' => $this->countNegatives($session, $stockService),
        ];
    }

    private function countNegatives(CountSession $session, InventoryStockService $stockService): int
    {
        $locId = (int) $session->inventory_location_id;
        $neg = 0;

        CountEntry::query()
            ->where('count_session_id', $session->id)
            ->whereNotNull('physical_quantity')
            ->orderBy('id')
            ->select(['id', 'item_id'])
            ->chunkById(200, function ($entries) use ($stockService, $locId, &$neg) {
                foreach ($entries as $entry) {
                    if ($stockService->getItemStockAtLocation($entry->item_id, $locId) < -0.0001) {
                        $neg++;
                    }
                }
            });

        return $neg;
    }
}
