<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('pos_sales', 'ps_list_summary_idx')) {
            return;
        }

        Schema::table('pos_sales', function (Blueprint $table) {
            $table->index(
                ['company_id', 'branch_id', 'deleted_at', 'sale_date', 'total_amount'],
                'ps_list_summary_idx'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('pos_sales', 'ps_list_summary_idx')) {
            return;
        }

        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropIndex('ps_list_summary_idx');
        });
    }
};
