<?php

use App\Models\Hotel\Property;
use App\Services\PropertyInventoryService;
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
        Schema::table('properties', function (Blueprint $table) {
            $table->unsignedBigInteger('inventory_item_id')->nullable()->after('created_by');
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->nullOnDelete();
        });

        $service = app(PropertyInventoryService::class);

        Property::query()->orderBy('id')->each(function (Property $property) use ($service) {
            $service->sync($property);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropForeign(['inventory_item_id']);
            $table->dropColumn('inventory_item_id');
        });
    }
};
