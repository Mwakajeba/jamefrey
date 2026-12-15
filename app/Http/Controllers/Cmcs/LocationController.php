<?php

namespace App\Http\Controllers\Cmcs;

use App\Http\Controllers\Controller;
use App\Models\Cmcs\Activity;
use App\Models\Cmcs\Location;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Vinkla\Hashids\Facades\Hashids;
use Yajra\DataTables\Facades\DataTables;

class LocationController extends Controller
{
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $locations = Location::forCompany(Auth::user()->company_id)
                ->with(['activities' => function ($query) {
                    $query->orderBy('code');
                }]);

            return DataTables::of($locations)
                ->order(function ($query) {
                    $query->reorder()->orderBy('cmcs_locations.id');
                })
                ->addColumn('activities_list', function (Location $location) {
                    if ($location->activities->isEmpty()) {
                        return '<span class="text-muted">No activities assigned</span>';
                    }

                    $items = $location->activities->map(function (Activity $activity) {
                        $frequency = (int) $activity->pivot->frequency_per_month;
                        $distance = number_format((int) $activity->pivot->distance_metres);

                        return '<li class="mb-1">'
                            .e($activity->code).' — '.e($activity->description)
                            .' <span class="badge rounded-pill bg-light-success text-success">'
                            .$frequency.' / month</span>'
                            .' <span class="badge rounded-pill bg-light-primary text-primary">'
                            .$distance.' m</span></li>';
                    })->implode('');

                    return '<ul class="mb-0 ps-3">'.$items.'</ul>';
                })
                ->addColumn('actions', function (Location $location) {
                    return '<a href="'.route('cmcs.locations.edit', $location->encoded_id).'" class="btn btn-sm btn-outline-primary" title="Edit"><i class="bx bx-edit"></i></a>';
                })
                ->filter(function ($query) use ($request) {
                    $keyword = $request->input('search.value');
                    if (!$keyword) {
                        return;
                    }

                    $query->where(function ($inner) use ($keyword) {
                        $inner->where('name', 'like', '%'.$keyword.'%')
                            ->orWhereHas('activities', function ($activities) use ($keyword) {
                                $activities->where('code', 'like', '%'.$keyword.'%')
                                    ->orWhere('description', 'like', '%'.$keyword.'%')
                                    ->orWhere('cmcs_location_activities.distance_metres', 'like', '%'.$keyword.'%')
                                    ->orWhere('cmcs_location_activities.frequency_per_month', 'like', '%'.$keyword.'%');
                            });
                    });
                }, false)
                ->rawColumns(['activities_list', 'actions'])
                ->make(true);
        }

        return view('cmcs.locations.index');
    }

    public function exportPdf()
    {
        $locations = Location::forCompany(Auth::user()->company_id)
            ->with(['activities' => function ($query) {
                $query->orderBy('code');
            }])
            ->orderBy('id')
            ->get();

        $pdf = Pdf::loadView('cmcs.locations.export-pdf', [
            'locations' => $locations,
            'company' => current_company(),
        ])->setPaper('a4', 'portrait');

        return $pdf->download('cmcs-locations-'.now()->format('Y-m-d').'.pdf');
    }

    public function create()
    {
        return view('cmcs.locations.create', [
            'activities' => $this->companyActivities(),
            'location' => null,
            'assignedRows' => [['activity_id' => '', 'frequency_per_month' => '', 'distance_metres' => '']],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateLocation($request);

        DB::transaction(function () use ($validated) {
            $location = Location::create([
                'company_id' => Auth::user()->company_id,
                'branch_id' => session('branch_id') ?: Auth::user()->branch_id,
                'created_by' => Auth::id(),
                'name' => $validated['name'],
            ]);

            $location->activities()->sync($this->assignmentSync($validated['activities']));
        });

        return redirect()
            ->route('cmcs.locations.index')
            ->with('success', 'Location created successfully.');
    }

    public function edit(string $encodedId)
    {
        $location = $this->findLocation($encodedId);
        $location->load('activities');

        $assignedRows = $location->activities->map(function (Activity $activity) {
            return [
                'activity_id' => $activity->id,
                'frequency_per_month' => $activity->pivot->frequency_per_month,
                'distance_metres' => $activity->pivot->distance_metres,
            ];
        })->values()->all();

        return view('cmcs.locations.edit', [
            'activities' => $this->companyActivities(),
            'location' => $location,
            'assignedRows' => $assignedRows ?: [['activity_id' => '', 'frequency_per_month' => '', 'distance_metres' => '']],
        ]);
    }

    public function update(Request $request, string $encodedId)
    {
        $location = $this->findLocation($encodedId);
        $validated = $this->validateLocation($request, $location);

        DB::transaction(function () use ($location, $validated) {
            $location->update([
                'name' => $validated['name'],
            ]);

            $location->activities()->sync($this->assignmentSync($validated['activities']));
        });

        return redirect()
            ->route('cmcs.locations.index')
            ->with('success', 'Location updated successfully.');
    }

    private function companyActivities()
    {
        return Activity::forCompany(Auth::user()->company_id)
            ->orderBy('code')
            ->get(['id', 'code', 'description']);
    }

    private function findLocation(string $encodedId): Location
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        return Location::forCompany(Auth::user()->company_id)->findOrFail($id);
    }

    private function validateLocation(Request $request, ?Location $location = null): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('cmcs_locations', 'name')
                    ->where(fn ($query) => $query->where('company_id', $companyId))
                    ->ignore($location?->id),
            ],
            'activities' => ['required', 'array', 'min:1'],
            'activities.*.activity_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('cmcs_activities', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'activities.*.frequency_per_month' => ['required', 'integer', 'min:0'],
            'activities.*.distance_metres' => ['required', 'integer', 'min:0'],
        ]);
    }

    private function assignmentSync(array $activities): array
    {
        $sync = [];
        foreach ($activities as $activity) {
            $sync[$activity['activity_id']] = [
                'frequency_per_month' => $activity['frequency_per_month'],
                'distance_metres' => $activity['distance_metres'],
            ];
        }

        return $sync;
    }
}
