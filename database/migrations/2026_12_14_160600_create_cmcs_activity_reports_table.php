<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cmcs_activity_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('location_id')->constrained('cmcs_locations')->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained('cmcs_activities')->cascadeOnDelete();
            $table->date('report_date');
            $table->foreignId('ticked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ticked_at')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'activity_id', 'report_date'], 'cmcs_reports_loc_act_date_uq');
            $table->index(['company_id', 'report_date'], 'cmcs_reports_company_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cmcs_activity_reports');
    }
};
