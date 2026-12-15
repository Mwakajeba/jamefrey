<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('sales_invoices')) {
            return;
        }

        DB::statement("ALTER TABLE sales_invoices MODIFY COLUMN status ENUM('draft', 'sent', 'paid', 'overdue', 'cancelled', 'returned', 'partially_returned') NOT NULL DEFAULT 'draft'");

        // Sync existing invoices that already have active return/exchange credit notes
        $invoiceIds = DB::table('credit_notes')
            ->whereIn('type', ['return', 'exchange'])
            ->whereIn('status', ['issued', 'applied', 'refunded'])
            ->whereNull('deleted_at')
            ->selectRaw('DISTINCT COALESCE(sales_invoice_id, reference_invoice_id) as invoice_id')
            ->pluck('invoice_id')
            ->filter()
            ->unique()
            ->values();

        foreach ($invoiceIds as $invoiceId) {
            $invoiceQty = (float) DB::table('sales_invoice_items')
                ->where('sales_invoice_id', $invoiceId)
                ->whereNull('deleted_at')
                ->sum('quantity');

            $creditNoteIds = DB::table('credit_notes')
                ->where(function ($query) use ($invoiceId) {
                    $query->where('sales_invoice_id', $invoiceId)
                        ->orWhere('reference_invoice_id', $invoiceId);
                })
                ->whereIn('type', ['return', 'exchange'])
                ->whereIn('status', ['issued', 'applied', 'refunded'])
                ->whereNull('deleted_at')
                ->pluck('id');

            $returnedQty = (float) DB::table('credit_note_items')
                ->whereIn('credit_note_id', $creditNoteIds)
                ->whereNull('deleted_at')
                ->where(function ($query) {
                    $query->where('is_replacement', 0)
                        ->orWhereNull('is_replacement');
                })
                ->sum('quantity');

            $status = ($invoiceQty > 0 && ($returnedQty + 0.0001) >= $invoiceQty)
                ? 'returned'
                : 'partially_returned';

            // Amount fallback when invoice has no quantity lines
            if ($invoiceQty <= 0) {
                $invoiceTotal = abs((float) DB::table('sales_invoices')->where('id', $invoiceId)->value('total_amount'));
                $creditedTotal = abs((float) DB::table('credit_notes')->whereIn('id', $creditNoteIds)->sum('total_amount'));
                $status = ($invoiceTotal > 0 && ($creditedTotal + 0.01) >= $invoiceTotal)
                    ? 'returned'
                    : 'partially_returned';
            }

            DB::table('sales_invoices')
                ->where('id', $invoiceId)
                ->whereNotIn('status', ['cancelled', 'draft'])
                ->update(['status' => $status]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('sales_invoices')) {
            return;
        }

        DB::table('sales_invoices')
            ->where('status', 'partially_returned')
            ->update(['status' => 'returned']);

        DB::statement("ALTER TABLE sales_invoices MODIFY COLUMN status ENUM('draft', 'sent', 'paid', 'overdue', 'cancelled', 'returned') NOT NULL DEFAULT 'draft'");
    }
};
