<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cmcs_activity_timetable', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('location_id')->constrained('cmcs_locations')->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained('cmcs_activities')->cascadeOnDelete();
            $table->date('performed_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['location_id', 'activity_id', 'performed_on'], 'cmcs_timetable_loc_act_date_uq');
            $table->index(['company_id', 'location_id', 'performed_on'], 'cmcs_timetable_company_loc_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cmcs_activity_timetable');
    }
};
