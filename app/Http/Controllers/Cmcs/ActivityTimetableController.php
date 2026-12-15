<?php

namespace App\Http\Controllers\Cmcs;

use App\Http\Controllers\Controller;
use App\Models\Cmcs\ActivityTimetable;
use App\Models\Cmcs\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ActivityTimetableController extends Controller
{
    public function index(Request $request)
    {
        $locations = Location::forCompany(Auth::user()->company_id)
            ->orderBy('id')
            ->get(['id', 'name']);

        return view('cmcs.timetable.index', [
            'locations' => $locations,
            'selectedLocationId' => $request->integer('location_id') ?: null,
        ]);
    }

    public function activities(Request $request)
    {
        $validated = $request->validate([
            'location_id' => [
                'required',
                'integer',
                Rule::exists('cmcs_locations', 'id')->where(fn ($query) => $query->where('company_id', Auth::user()->company_id)),
            ],
        ]);

        $location = $this->findLocation((int) $validated['location_id']);

        $dates = ActivityTimetable::forCompany(Auth::user()->company_id)
            ->where('location_id', $location->id)
            ->orderBy('performed_on')
            ->get()
            ->groupBy('activity_id');

        $activities = $location->activities()
            ->orderBy('code')
            ->get()
            ->map(function ($activity) use ($dates) {
                return [
                    'id' => $activity->id,
                    'code' => $activity->code,
                    'description' => $activity->description,
                    'frequency_per_month' => (int) $activity->pivot->frequency_per_month,
                    'dates' => ($dates->get($activity->id) ?? collect())
                        ->map(fn ($row) => $row->performed_on->format('Y-m-d'))
                        ->values(),
                ];
            })
            ->values();

        return response()->json([
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
            ],
            'activities' => $activities,
        ]);
    }

    public function store(Request $request)
    {
        $companyId = Auth::user()->company_id;

        $validated = $request->validate([
            'location_id' => [
                'required',
                'integer',
                Rule::exists('cmcs_locations', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'schedules' => ['nullable', 'array'],
            'schedules.*.activity_id' => ['required', 'integer', 'distinct'],
            'schedules.*.dates' => ['nullable', 'array'],
            'schedules.*.dates.*' => ['required', 'date_format:Y-m-d', 'distinct'],
        ]);

        $location = $this->findLocation((int) $validated['location_id']);
        $location->load('activities');
        $assigned = $location->activities->keyBy('id');
        $schedules = $validated['schedules'] ?? [];

        foreach ($schedules as $index => $schedule) {
            $activity = $assigned->get((int) $schedule['activity_id']);
            if (!$activity) {
                return back()
                    ->withErrors(["schedules.$index.activity_id" => 'This activity is not assigned to the selected location.'])
                    ->withInput();
            }

            $dates = array_values($schedule['dates'] ?? []);
            $frequency = (int) $activity->pivot->frequency_per_month;
            if (count($dates) > $frequency) {
                return back()
                    ->withErrors(["schedules.$index.dates" => $activity->code.' can have at most '.$frequency.' date'.($frequency === 1 ? '' : 's').'. That is its frequency per month.'])
                    ->withInput();
            }
        }

        DB::transaction(function () use ($location, $assigned, $schedules) {
            ActivityTimetable::where('location_id', $location->id)
                ->whereIn('activity_id', $assigned->keys())
                ->delete();

            foreach ($schedules as $schedule) {
                foreach ($schedule['dates'] ?? [] as $date) {
                    ActivityTimetable::create([
                        'company_id' => Auth::user()->company_id,
                        'branch_id' => session('branch_id') ?: Auth::user()->branch_id,
                        'location_id' => $location->id,
                        'activity_id' => $schedule['activity_id'],
                        'performed_on' => $date,
                        'created_by' => Auth::id(),
                    ]);
                }
            }
        });

        return redirect()
            ->route('cmcs.timetable.index', [
                'location_id' => $location->id,
            ])
            ->with('success', 'Activity timetable saved.');
    }

    private function findLocation(int $id): Location
    {
        return Location::forCompany(Auth::user()->company_id)->findOrFail($id);
    }
}
