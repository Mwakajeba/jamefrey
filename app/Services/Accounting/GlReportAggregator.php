<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;

/**
 * Shared helpers for accounting reports (mirrors SalesReportAggregator boost pattern).
 */
class GlReportAggregator
{
    public static function boost(): void
    {
        @ini_set('max_execution_time', '0');
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);
        DB::connection()->disableQueryLog();
    }
}
