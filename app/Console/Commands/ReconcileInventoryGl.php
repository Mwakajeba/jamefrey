<?php

namespace App\Console\Commands;

use App\Models\Inventory\Item;
use App\Models\SystemSetting;
use App\Services\InventoryCostService;
use App\Services\InventoryStockService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles the GL inventory control account (default 1170 Merchandise Inventory)
 * to the inventory subledger value (stock on hand x FIFO/fallback cost).
 *
 * Usage:
 *   php artisan inventory:reconcile-gl --company=1 --dry-run
 *   php artisan inventory:reconcile-gl --company=1
 *   php artisan inventory:reconcile-gl --company=1 --orphan-ob=60000
 */
class ReconcileInventoryGl extends Command
{
    protected $signature = 'inventory:reconcile-gl
        {--company= : Company ID to reconcile (required)}
        {--branch= : Branch ID for the journal (defaults to first branch of company)}
        {--user= : User ID recorded on the journal (defaults to first admin/user of company)}
        {--orphan-ob=0 : Amount of orphan opening balance to reverse to Retained Earnings (default account 3001)}
        {--dry-run : Show what would be posted without writing}
        {--force : Post even if a reconciliation journal already exists}';

    protected $description = 'Post a balanced journal so GL inventory control account equals the inventory subledger value';

    public function handle(InventoryStockService $stockService, InventoryCostService $costService): int
    {
        $companyId = (int) $this->option('company');
        if (!$companyId) {
            $this->error('--company is required.');
            return self::FAILURE;
        }

        $inventoryAccountId = (int) SystemSetting::getValue('inventory_default_inventory_account');
        $lossAccountId = (int) SystemSetting::getValue('inventory_loss_expense_account');
        $gainAccountId = (int) SystemSetting::getValue('inventory_gain_income_account');
        $retainedAccountId = (int) SystemSetting::getValue('inventory_default_opening_balance_account');

        if (!$inventoryAccountId || !$lossAccountId || !$gainAccountId || !$retainedAccountId) {
            $this->error('Inventory GL accounts are not configured in Settings > Inventory (inventory, loss, gain, opening balance).');
            return self::FAILURE;
        }

        $glBalance = $this->glBalance($inventoryAccountId, $companyId);
        $subledger = $this->subledgerValue($companyId, $stockService, $costService);
        $difference = round($glBalance - $subledger, 2);
        $orphanOb = round((float) $this->option('orphan-ob'), 2);

        $this->table(['Item', 'Amount (TZS)'], [
            ['GL inventory control balance', number_format($glBalance, 2)],
            ['Inventory subledger value', number_format($subledger, 2)],
            ['Difference (GL - subledger)', number_format($difference, 2)],
            ['Orphan opening balance to reverse', number_format($orphanOb, 2)],
        ]);

        if (abs($difference) < 0.005) {
            $this->info('Nothing to reconcile. GL equals subledger.');
            return self::SUCCESS;
        }

        $alreadyPosted = DB::table('journals')
            ->where('reference_type', 'Inventory Reconciliation')
            ->whereIn('branch_id', $this->companyBranchIds($companyId))
            ->exists();

        if ($alreadyPosted && !$this->option('force')) {
            $this->error('A reconciliation journal already exists for this company. Re-run with --force to post another one.');
            return self::FAILURE;
        }

        $branchId = (int) ($this->option('branch') ?: DB::table('branches')->where('company_id', $companyId)->value('id'));
        $userId = (int) ($this->option('user') ?: DB::table('users')->where('company_id', $companyId)->orderBy('id')->value('id'));
        if (!$branchId || !$userId) {
            $this->error('Could not resolve branch or user for this company. Pass --branch and --user.');
            return self::FAILURE;
        }

        // Lines: [account_id, nature, amount, description]
        // Let D = GL - subledger (difference), O = orphan opening balance reversed to retained earnings,
        // R = D - O (remaining variance, goes to loss if R > 0 or gain if R < 0).
        // Inventory control account is credited by D (or debited by |D| if D < 0).
        $lines = [];
        $remaining = round($difference - $orphanOb, 2);

        if ($orphanOb > 0) {
            $lines[] = [$retainedAccountId, 'debit', $orphanOb, 'Reverse orphan opening balance (deleted item)'];
        }

        if ($remaining > 0.005) {
            $lines[] = [$lossAccountId, 'debit', $remaining, 'Inventory reconciliation variance (count adjustments / FIFO costing)'];
        } elseif ($remaining < -0.005) {
            $lines[] = [$gainAccountId, 'credit', abs($remaining), 'Inventory reconciliation variance (count adjustments / FIFO costing)'];
        }

        // Balancing line on inventory control account
        $lines[] = [
            $inventoryAccountId,
            $difference > 0 ? 'credit' : 'debit',
            abs($difference),
            'Reconcile Merchandise Inventory GL to inventory subledger',
        ];

        // Sanity: debits == credits
        $dr = round(array_sum(array_map(fn ($l) => $l[1] === 'debit' ? $l[2] : 0, $lines)), 2);
        $cr = round(array_sum(array_map(fn ($l) => $l[1] === 'credit' ? $l[2] : 0, $lines)), 2);
        if (abs($dr - $cr) > 0.005) {
            $this->error("Unbalanced journal: debit {$dr} vs credit {$cr}. Nothing posted.");
            return self::FAILURE;
        }

        $this->table(['Account ID', 'Nature', 'Amount', 'Description'], array_map(
            fn ($l) => [$l[0], $l[1], number_format($l[2], 2), $l[3]],
            $lines
        ));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing posted.');
            return self::SUCCESS;
        }

        $now = now();
        $date = $now->toDateString() . ' 00:00:00';

        DB::transaction(function () use ($lines, $companyId, $branchId, $userId, $now, $date, $difference) {
            $journalId = DB::table('journals')->insertGetId([
                'date' => $date,
                'reference' => 'INV-RECON-' . $now->format('YmdHis'),
                'reference_type' => 'Inventory Reconciliation',
                'customer_id' => null,
                'description' => sprintf('Reconcile GL inventory control to subledger (difference %s TZS)', number_format($difference, 2, '.', '')),
                'user_id' => $userId,
                'approved' => 1,
                'approved_by' => $userId,
                'approved_at' => $now,
                'attachment' => null,
                'branch_id' => $branchId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($lines as [$accountId, $nature, $amount, $description]) {
                DB::table('journal_items')->insert([
                    'journal_id' => $journalId,
                    'chart_account_id' => $accountId,
                    'amount' => $amount,
                    'nature' => $nature,
                    'description' => $description,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('gl_transactions')->insert([
                    'chart_account_id' => $accountId,
                    'customer_id' => null,
                    'supplier_id' => null,
                    'amount' => $amount,
                    'nature' => $nature,
                    'transaction_id' => $journalId,
                    'transaction_type' => 'journal',
                    'date' => $date,
                    'description' => $description,
                    'branch_id' => $branchId,
                    'user_id' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->info("Posted journal ID {$journalId}.");
        });

        $newGl = $this->glBalance((int) SystemSetting::getValue('inventory_default_inventory_account'), $companyId);
        $this->info('GL inventory control after posting: ' . number_format($newGl, 2));
        $this->call('cache:clear');

        return self::SUCCESS;
    }

    /** Net debit balance of the inventory control account (all branches of company). */
    private function glBalance(int $accountId, int $companyId): float
    {
        $branchIds = $this->companyBranchIds($companyId);

        return (float) DB::table('gl_transactions')
            ->where('chart_account_id', $accountId)
            ->whereIn('branch_id', $branchIds)
            ->selectRaw("COALESCE(SUM(CASE WHEN nature = 'debit' THEN amount ELSE -amount END), 0) AS bal")
            ->value('bal');
    }

    /** Same valuation rule as Dashboard / Stock Valuation / Stock on Hand. */
    private function subledgerValue(int $companyId, InventoryStockService $stockService, InventoryCostService $costService): float
    {
        $costMethod = SystemSetting::getValue('inventory_cost_method', 'fifo');
        $total = 0.0;

        Item::where('company_id', $companyId)->get()->each(function (Item $item) use (&$total, $stockService, $costService, $costMethod) {
            $stock = $stockService->getItemTotalStock($item->id);
            if ($stock <= 0) {
                return;
            }

            $unitCost = (float) $item->resolveUnitCost();
            if ($costMethod === 'fifo') {
                $fifo = $costService->getInventoryValue($item->id)['average_cost'];
                if ($fifo > 0) {
                    $unitCost = (float) $fifo;
                }
            }

            $total += $stock * $unitCost;
        });

        return round($total, 2);
    }

    private function companyBranchIds(int $companyId): array
    {
        return DB::table('branches')->where('company_id', $companyId)->pluck('id')->all();
    }
}
