<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            if (!Schema::hasColumn('deliveries', 'sales_proforma_id')) {
                $table->unsignedBigInteger('sales_proforma_id')->nullable()->after('sales_order_id');
                $table->foreign('sales_proforma_id')
                    ->references('id')
                    ->on('sales_proformas')
                    ->onDelete('set null');
                $table->index('sales_proforma_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            if (Schema::hasColumn('deliveries', 'sales_proforma_id')) {
                $table->dropForeign(['sales_proforma_id']);
                $table->dropColumn('sales_proforma_id');
            }
        });
    }
};
