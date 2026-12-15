<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cmcs_location_activities', function (Blueprint $table) {
            $table->unsignedInteger('distance_metres')->default(0)->after('frequency_per_month');
        });

        if (Schema::hasColumn('cmcs_locations', 'distance_metres')) {
            DB::table('cmcs_location_activities')
                ->join('cmcs_locations', 'cmcs_locations.id', '=', 'cmcs_location_activities.location_id')
                ->update([
                    'cmcs_location_activities.distance_metres' => DB::raw('cmcs_locations.distance_metres'),
                ]);

            Schema::table('cmcs_locations', function (Blueprint $table) {
                $table->dropColumn('distance_metres');
            });
        }
    }

    public function down(): void
    {
        Schema::table('cmcs_locations', function (Blueprint $table) {
            $table->unsignedInteger('distance_metres')->default(0);
        });

        Schema::table('cmcs_location_activities', function (Blueprint $table) {
            $table->dropColumn('distance_metres');
        });
    }
};
