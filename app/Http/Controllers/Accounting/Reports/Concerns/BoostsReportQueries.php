<?php

namespace App\Http\Controllers\Accounting\Reports\Concerns;

use App\Services\Accounting\GlReportAggregator;

trait BoostsReportQueries
{
    protected function boostReportQueries(): void
    {
        GlReportAggregator::boost();
    }

    /**
     * Only run heavy report queries after explicit Generate (or when filters require it).
     */
    protected function shouldGenerateReport(\Illuminate\Http\Request $request, bool $defaultWhenFiltersPresent = false): bool
    {
        if ($request->boolean('generate') || $request->has('generate')) {
            return true;
        }

        // Exports always generate
        if ($request->routeIs('*.export*') || $request->isMethod('post')) {
            return true;
        }

        return $defaultWhenFiltersPresent;
    }
}
