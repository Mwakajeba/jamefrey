<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_items', 'pack_size')) {
                $table->decimal('pack_size', 15, 4)->default(1)->after('unit_of_measure');
            }
            if (!Schema::hasColumn('inventory_items', 'pack_cost')) {
                $table->decimal('pack_cost', 15, 2)->default(0)->after('pack_size');
            }
            if (!Schema::hasColumn('inventory_items', 'unit_cost')) {
                $table->decimal('unit_cost', 15, 2)->default(0)->after('pack_cost');
            }
            if (!Schema::hasColumn('inventory_items', 'use_profit_margin')) {
                $table->boolean('use_profit_margin')->default(false)->after('unit_cost');
            }
            if (!Schema::hasColumn('inventory_items', 'profit_margin')) {
                $table->decimal('profit_margin', 8, 2)->nullable()->after('use_profit_margin');
            }
        });

        if (Schema::hasColumn('inventory_items', 'unit_cost')) {
            DB::table('inventory_items')->orderBy('id')->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    if ((float) ($item->unit_cost ?? 0) > 0) {
                        continue;
                    }

                    $costPrice = (float) ($item->cost_price ?? 0);
                    DB::table('inventory_items')->where('id', $item->id)->update([
                        'pack_size' => 1,
                        'pack_cost' => $costPrice,
                        'unit_cost' => $costPrice,
                    ]);
                }
            });
        }

        foreach (['purchase_order_items', 'goods_receipt_items', 'purchase_invoice_items', 'cash_purchase_items'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            $anchorColumn = $this->anchorColumnForPackFields($tableName);

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $anchorColumn) {
                if (!Schema::hasColumn($tableName, 'pack_quantity')) {
                    if ($anchorColumn) {
                        $table->decimal('pack_quantity', 15, 4)->nullable()->after($anchorColumn);
                    } else {
                        $table->decimal('pack_quantity', 15, 4)->nullable();
                    }
                }

                if (!Schema::hasColumn($tableName, 'pack_cost')) {
                    if (Schema::hasColumn($tableName, 'pack_quantity')) {
                        $table->decimal('pack_cost', 15, 2)->nullable()->after('pack_quantity');
                    } else {
                        $table->decimal('pack_cost', 15, 2)->nullable();
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_invoice_items', 'goods_receipt_items', 'purchase_order_items', 'cash_purchase_items'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $columns = [];
                if (Schema::hasColumn($tableName, 'pack_cost')) {
                    $columns[] = 'pack_cost';
                }
                if (Schema::hasColumn($tableName, 'pack_quantity')) {
                    $columns[] = 'pack_quantity';
                }
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        Schema::table('inventory_items', function (Blueprint $table) {
            $columns = [];
            foreach (['profit_margin', 'use_profit_margin', 'unit_cost', 'pack_cost', 'pack_size'] as $column) {
                if (Schema::hasColumn('inventory_items', $column)) {
                    $columns[] = $column;
                }
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }

    private function anchorColumnForPackFields(string $tableName): ?string
    {
        if ($tableName === 'goods_receipt_items' && Schema::hasColumn($tableName, 'quantity_received')) {
            return 'quantity_received';
        }

        if (Schema::hasColumn($tableName, 'quantity')) {
            return 'quantity';
        }

        return null;
    }
};
