<?php

namespace App\Console\Commands;

use App\Models\GlTransaction;
use App\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixDuplicatePaymentVoucherInvoiceGl extends Command
{
    protected $signature = 'payments:fix-duplicate-voucher-invoice-gl
                            {--dry-run : Show duplicates without deleting}';

    protected $description = 'Remove duplicate GL postings from Payment Voucher linked invoice payments (keep parent voucher GL)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info('DRY RUN — no changes will be made.');
        }

        $linkedPayments = Payment::query()
            ->where('reference_type', 'purchase_invoice')
            ->where('reference', 'like', '%-INV-%')
            ->orderBy('id')
            ->get();

        $voucherRefs = [];
        $paymentCount = 0;
        $glDeleted = 0;

        DB::beginTransaction();
        try {
            foreach ($linkedPayments as $linked) {
                if (!$linked->isPaymentVoucherLinkedInvoicePayment()) {
                    continue;
                }

                $invPos = strpos($linked->reference, '-INV-');
                $parentReference = substr($linked->reference, 0, $invPos);
                $parent = Payment::where('reference', $parentReference)
                    ->where('reference_type', 'manual')
                    ->first();

                if (!$parent || !$parent->glTransactions()->exists()) {
                    continue;
                }

                $glQuery = GlTransaction::where('transaction_type', 'payment')
                    ->where('transaction_id', $linked->id);
                $count = (clone $glQuery)->count();

                if ($count === 0) {
                    continue;
                }

                $this->line(sprintf(
                    'Voucher %s → linked %s: remove %d GL row(s) (amount %s)',
                    $parent->reference,
                    $linked->reference,
                    $count,
                    number_format((float) $linked->amount, 2)
                ));

                if (!$dryRun) {
                    $glQuery->delete();
                }

                $voucherRefs[$parent->reference] = true;
                $paymentCount++;
                $glDeleted += $count;
            }

            if ($dryRun) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Failed: ' . $e->getMessage());

            return 1;
        }

        $this->info(sprintf(
            '%s %d linked invoice payment(s) across %d voucher(s); %d GL transaction(s) %s.',
            $dryRun ? 'Would clean' : 'Cleaned',
            $paymentCount,
            count($voucherRefs),
            $glDeleted,
            $dryRun ? 'would be deleted' : 'deleted'
        ));

        return 0;
    }
}
