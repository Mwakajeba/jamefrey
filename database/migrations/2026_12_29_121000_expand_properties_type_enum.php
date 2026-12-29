<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `properties` MODIFY COLUMN `type` ENUM('hotel', 'building', 'apartment', 'house', 'commercial', 'office', 'retail', 'warehouse', 'residential') NOT NULL");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('properties')->where('type', 'residential')->update(['type' => 'house']);
            DB::table('properties')->whereIn('type', ['retail', 'warehouse'])->update(['type' => 'commercial']);

            DB::statement("ALTER TABLE `properties` MODIFY COLUMN `type` ENUM('hotel', 'building', 'apartment', 'house', 'commercial', 'office') NOT NULL");
        }
    }
};
