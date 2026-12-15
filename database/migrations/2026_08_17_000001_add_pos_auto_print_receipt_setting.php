<?php

use App\Models\SystemSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SystemSetting::updateOrCreate(
            ['key' => 'pos_auto_print_receipt'],
            [
                'value' => '1',
                'type' => 'boolean',
                'group' => 'sales',
                'label' => 'Auto Print POS Receipt',
                'description' => 'Automatically open the thermal receipt print dialog after completing a POS sale.',
                'is_public' => false,
            ]
        );
    }

    public function down(): void
    {
        SystemSetting::where('key', 'pos_auto_print_receipt')->delete();
    }
};
