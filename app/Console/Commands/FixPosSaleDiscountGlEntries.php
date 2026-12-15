<?php

namespace App\Console\Commands;

use App\Models\GlTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixPosSaleDiscountGlEntries extends Command
{
    protected $signature = 'gl:fix-pos-sale-discount-entries
                            {--dry-run : Show what would be fixed without making changes}
                            {--sale-id= : Fix a single POS sale by ID}
                            {--date-from= : Only fix sales on or after this date (Y-m-d)}
                            {--date-to= : Only fix sales on or before this date (Y-m-d)}';

    protected $description = 'Fix unbalanced POS sale GL entries where discount expense was debited but sales revenue was credited at net instead of gross';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $saleId = $this->option('sale-id');
        $dateFrom = $this->option('date-from');
        $dateTo = $this->option('date-to');

        if ($dryRun) {
            $this->warn('DRY RUN MODE — no changes will be made');
            $this->newLine();
        }

        $imbalanceBefore = $this->glImbalance();
        $this->info('GL imbalance before: ' . number_format($imbalanceBefore, 2));
        $this->newLine();

        $unbalanced = $this->findUnbalancedPosSales($saleId, $dateFrom, $dateTo);

        if ($unbalanced->isEmpty()) {
            $this->info('No unbalanced POS sale journal entries found.');
            return self::SUCCESS;
        }

        $this->info("Found {$unbalanced->count()} unbalanced POS sale(s) to fix.");
        $this->newLine();

        $fixed = 0;
        $skipped = 0;
        $totalAdjusted = 0.0;
        $bar = $this->output->createProgressBar($unbalanced->count());
        $bar->start();

        foreach ($unbalanced as $row) {
            $bar->advance();

            $diff = round((float) $row->diff, 2);
            if ($diff <= 0.01) {
                $skipped++;
                continue;
            }

            $revenueLines = GlTransaction::query()
                ->where('transaction_type', 'pos_sale')
                ->where('transaction_id', $row->transaction_id)
                ->where('nature', 'credit')
                ->where('description', 'like', '%Sales Revenue%')
                ->orderBy('id')
                ->get();

            if ($revenueLines->isEmpty()) {
                $this->newLine();
                $this->warn("  Skipped POS sale #{$row->transaction_id}: no Sales Revenue credit line found.");
                $skipped++;
                continue;
            }

            if (abs($diff - (float) $row->discount_amount) > 0.02) {
                $this->newLine();
                $this->warn("  POS sale #{$row->transaction_id}: imbalance ({$diff}) does not match discount ({$row->discount_amount}). Adjusting by imbalance amount.");
            }

            if ($dryRun) {
                $fixed++;
                $totalAdjusted += $diff;
                continue;
            }

            DB::transaction(function () use ($revenueLines, $diff, &$fixed, &$totalAdjusted) {
                $remaining = $diff;
                $lineCount = $revenueLines->count();

                foreach ($revenueLines as $index => $line) {
                    $isLast = $index === $lineCount - 1;
                    $adjustment = $isLast
                        ? round($remaining, 2)
                        : round($diff * ((float) $line->amount / max($revenueLines->sum('amount'), 0.01)), 2);
                    $remaining -= $adjustment;

                    $line->update([
                        'amount' => round((float) $line->amount + $adjustment, 2),
                    ]);
                }

                $fixed++;
                $totalAdjusted += $diff;
            });
        }

        $bar->finish();
        $this->newLine(2);

        $imbalanceAfter = $dryRun ? $imbalanceBefore - $totalAdjusted : $this->glImbalance();

        if ($dryRun) {
            $this->info("Would fix {$fixed} POS sale(s), adjusting Sales Revenue credits by " . number_format($totalAdjusted, 2) . ' total.');
            if ($skipped > 0) {
                $this->warn("Would skip {$skipped} sale(s).");
            }
            $this->info('Expected GL imbalance after fix: ' . number_format($imbalanceAfter, 2));
        } else {
            $this->info("Fixed {$fixed} POS sale(s), adjusted Sales Revenue credits by " . number_format($totalAdjusted, 2) . ' total.');
            if ($skipped > 0) {
                $this->warn("Skipped {$skipped} sale(s).");
            }
            $this->info('GL imbalance after: ' . number_format($imbalanceAfter, 2));

            if (abs($imbalanceAfter) > 0.02) {
                $this->warn('GL is still out of balance. Other journal entries may need attention.');
                return self::FAILURE;
            }

            $this->info('Balance sheet should now balance (Assets = Equity & Liabilities).');
        }

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, object{transaction_id: int, debits: float, credits: float, diff: float, discount_amount: float, sale_date: string|null}>
     */
    private function findUnbalancedPosSales(?string $saleId, ?string $dateFrom, ?string $dateTo)
    {
        $query = DB::table('gl_transactions as gt')
            ->join('pos_sales as ps', 'ps.id', '=', 'gt.transaction_id')
            ->where('gt.transaction_type', 'pos_sale')
            ->select('gt.transaction_id')
            ->selectRaw('SUM(CASE WHEN gt.nature = "debit" THEN gt.amount ELSE 0 END) as debits')
            ->selectRaw('SUM(CASE WHEN gt.nature = "credit" THEN gt.amount ELSE 0 END) as credits')
            ->selectRaw('SUM(CASE WHEN gt.nature = "debit" THEN gt.amount ELSE 0 END) - SUM(CASE WHEN gt.nature = "credit" THEN gt.amount ELSE 0 END) as diff')
            ->selectRaw('MAX(ps.discount_amount) as discount_amount')
            ->selectRaw('MAX(ps.sale_date) as sale_date')
            ->groupBy('gt.transaction_id')
            ->havingRaw('ABS(SUM(CASE WHEN gt.nature = "debit" THEN gt.amount ELSE 0 END) - SUM(CASE WHEN gt.nature = "credit" THEN gt.amount ELSE 0 END)) > 0.01');

        if ($saleId) {
            $query->where('gt.transaction_id', (int) $saleId);
        }
        if ($dateFrom) {
            $query->whereDate('ps.sale_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('ps.sale_date', '<=', $dateTo);
        }

        return $query->orderBy('gt.transaction_id')->get();
    }

    private function glImbalance(): float
    {
        $tb = DB::table('gl_transactions')
            ->selectRaw('COALESCE(SUM(CASE WHEN nature = "debit" THEN amount ELSE 0 END), 0) as debits')
            ->selectRaw('COALESCE(SUM(CASE WHEN nature = "credit" THEN amount ELSE 0 END), 0) as credits')
            ->first();

        return round((float) $tb->debits - (float) $tb->credits, 2);
    }
}
