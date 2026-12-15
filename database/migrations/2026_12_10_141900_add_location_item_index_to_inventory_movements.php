<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('inventory_movements')) {
            return;
        }

        if (! Schema::hasColumn('inventory_movements', 'location_id') || ! Schema::hasColumn('inventory_movements', 'item_id')) {
            return;
        }

        if (Schema::hasIndex('inventory_movements', 'inventory_movements_location_id_item_id_index')) {
            return;
        }

        try {
            Schema::table('inventory_movements', function (Blueprint $table) {
                $table->index(['location_id', 'item_id']);
            });
        } catch (\Throwable $e) {
            if (! Schema::hasIndex('inventory_movements', 'inventory_movements_location_id_item_id_index')) {
                throw $e;
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('inventory_movements')) {
            return;
        }

        if (! Schema::hasIndex('inventory_movements', 'inventory_movements_location_id_item_id_index')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropIndex(['location_id', 'item_id']);
        });
    }
};