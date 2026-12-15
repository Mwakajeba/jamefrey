<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cmcs_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->onDelete('cascade');
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->unsignedInteger('distance_metres');
            $table->timestamps();

            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'name']);
        });

        Schema::create('cmcs_location_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('cmcs_locations')->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained('cmcs_activities')->cascadeOnDelete();
            $table->unsignedInteger('frequency_per_month');
            $table->timestamps();

            $table->unique(['location_id', 'activity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cmcs_location_activities');
        Schema::dropIfExists('cmcs_locations');
    }
};
