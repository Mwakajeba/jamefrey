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
        if (Schema::hasTable('sales_invoices')) {
            DB::statement("ALTER TABLE sales_invoices MODIFY COLUMN status ENUM('draft', 'sent', 'paid', 'overdue', 'cancelled', 'returned') NOT NULL DEFAULT 'draft'");
        }

        if (Schema::hasTable('credit_notes')) {
            DB::statement("ALTER TABLE credit_notes MODIFY COLUMN status ENUM('draft', 'issued', 'applied', 'refunded', 'cancelled', 'pending_approval', 'reversed') NOT NULL DEFAULT 'draft'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('sales_invoices')) {
            // Move any returned invoices back to a safe status before shrinking the enum
            DB::table('sales_invoices')->where('status', 'returned')->update(['status' => 'sent']);
            DB::statement("ALTER TABLE sales_invoices MODIFY COLUMN status ENUM('draft', 'sent', 'paid', 'overdue', 'cancelled') NOT NULL DEFAULT 'draft'");
        }

        if (Schema::hasTable('credit_notes')) {
            DB::table('credit_notes')->where('status', 'reversed')->update(['status' => 'cancelled']);
            DB::statement("ALTER TABLE credit_notes MODIFY COLUMN status ENUM('draft', 'issued', 'applied', 'refunded', 'cancelled', 'pending_approval') NOT NULL DEFAULT 'draft'");
        }
    }
};
