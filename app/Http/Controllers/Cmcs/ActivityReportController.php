<?php

namespace App\Http\Controllers\Cmcs;

use App\Http\Controllers\Controller;
use App\Models\Cmcs\ActivityReport;
use App\Models\Cmcs\ActivityTimetable;
use App\Models\Cmcs\Location;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ActivityReportController extends Controller
{
    public function index(Request $request)
    {
        $companyId = Auth::user()->company_id;
        $month = $this->month($request->input('month'));
        $year = $this->year($request->input('year'));
        $locationId = $request->integer('location_id') ?: null;
        $activityId = $request->integer('activity_id') ?: null;

        $locationOptions = Location::forCompany($companyId)->orderBy('id')->get(['id', 'name']);
        $location = $locationId
            ? Location::forCompany($companyId)->with(['activities' => fn ($query) => $query->orderBy('code')])->find($locationId)
            : null;

        if (!$location) {
            $locationId = null;
            $activityId = null;
        }

        $activities = $location ? $location->activities : collect();
        $activity = $activities->firstWhere('id', $activityId);
        if (!$activity) {
            $activityId = null;
        }

        $plannedDates = collect();
        $reports = collect();
        if ($location && $activity) {
            [$start, $end] = $this->monthBounds($year, $month);
            $plannedDates = ActivityTimetable::forCompany($companyId)
                ->where('location_id', $location->id)
                ->where('activity_id', $activity->id)
                ->whereBetween('performed_on', [$start->toDateString(), $end->toDateString()])
                ->orderBy('performed_on')
                ->get();

            $reports = ActivityReport::forCompany($companyId)
                ->with('tickedBy:id,name')
                ->where('location_id', $location->id)
                ->where('activity_id', $activity->id)
                ->whereBetween('report_date', [$start->toDateString(), $end->toDateString()])
                ->get()
                ->keyBy(fn (ActivityReport $report) => $report->report_date->toDateString());
        }

        $today = now()->startOfDay();
        $performedCount = 0;
        $missedCount = 0;
        $upcomingCount = 0;
        foreach ($plannedDates as $planned) {
            $day = $planned->performed_on->copy()->startOfDay();
            if ($day->gt($today)) {
                $upcomingCount++;
            } elseif ($reports->has($day->toDateString())) {
                $performedCount++;
            } else {
                $missedCount++;
            }
        }

        return view('cmcs.reporting.index', [
            'month' => $month,
            'year' => $year,
            'years' => range(now()->year - 2, now()->year + 1),
            'locationId' => $locationId,
            'activityId' => $activityId,
            'locationOptions' => $locationOptions,
            'location' => $location,
            'activities' => $activities,
            'activity' => $activity,
            'plannedDates' => $plannedDates,
            'reports' => $reports,
            'today' => $today,
            'performedCount' => $performedCount,
            'missedCount' => $missedCount,
            'upcomingCount' => $upcomingCount,
        ]);
    }

    public function store(Request $request)
    {
        $companyId = Auth::user()->company_id;

        $validated = $request->validate([
            'month' => ['required', 'integer', 'between:1,12'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'location_id' => [
                'required',
                'integer',
                Rule::exists('cmcs_locations', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'activity_id' => ['required', 'integer'],
            'dates' => ['nullable', 'array'],
            'dates.*' => ['date_format:Y-m-d', 'distinct'],
        ]);

        $location = Location::forCompany($companyId)->findOrFail($validated['location_id']);
        $assigned = $location->activities()->where('cmcs_activities.id', $validated['activity_id'])->exists();
        if (!$assigned) {
            return back()->withErrors(['activity_id' => 'This activity is not assigned to the selected location.'])->withInput();
        }

        [$start, $end] = $this->monthBounds((int) $validated['year'], (int) $validated['month']);
        $today = now()->startOfDay();

        $planned = ActivityTimetable::forCompany($companyId)
            ->where('location_id', $location->id)
            ->where('activity_id', $validated['activity_id'])
            ->whereBetween('performed_on', [$start->toDateString(), $end->toDateString()])
            ->orderBy('performed_on')
            ->get()
            ->mapWithKeys(fn (ActivityTimetable $row) => [$row->performed_on->toDateString() => $row->performed_on->copy()->startOfDay()]);

        $selected = collect($validated['dates'] ?? [])->unique()->values();
        foreach ($selected as $date) {
            if (!$planned->has($date)) {
                return back()->withErrors(['dates' => 'Only planned dates for this activity can be reported.'])->withInput();
            }
            if ($planned->get($date)->gt($today)) {
                return back()->withErrors(['dates' => 'Future dates cannot be reported.'])->withInput();
            }
        }

        $editable = $planned->filter(fn (Carbon $day) => $day->lte($today))->keys();

        DB::transaction(function () use ($companyId, $location, $validated, $editable, $selected) {
            $removable = $editable->diff($selected);
            if ($removable->isNotEmpty()) {
                ActivityReport::forCompany($companyId)
                    ->where('location_id', $location->id)
                    ->where('activity_id', $validated['activity_id'])
                    ->whereIn('report_date', $removable->all())
                    ->delete();
            }

            $existing = ActivityReport::forCompany($companyId)
                ->where('location_id', $location->id)
                ->where('activity_id', $validated['activity_id'])
                ->whereIn('report_date', $selected->all())
                ->pluck('report_date')
                ->map(fn ($date) => Carbon::parse($date)->toDateString());

            foreach ($selected->diff($existing) as $date) {
                ActivityReport::create([
                    'company_id' => $companyId,
                    'branch_id' => session('branch_id') ?: Auth::user()->branch_id,
                    'location_id' => $location->id,
                    'activity_id' => $validated['activity_id'],
                    'report_date' => $date,
                    'ticked_by' => Auth::id(),
                    'ticked_at' => now(),
                ]);
            }
        });

        return redirect()
            ->route('cmcs.reporting.index', [
                'month' => $validated['month'],
                'year' => $validated['year'],
                'location_id' => $location->id,
                'activity_id' => $validated['activity_id'],
            ])
            ->with('success', 'Performed dates saved.');
    }

    private function month(mixed $value): int
    {
        $month = (int) $value;

        return $month >= 1 && $month <= 12 ? $month : (int) now()->month;
    }

    private function year(mixed $value): int
    {
        $year = (int) $value;

        return $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
    }

    private function monthBounds(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }
}
