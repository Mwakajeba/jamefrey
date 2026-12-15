<?php

namespace App\Http\Controllers\Cmcs;

use App\Http\Controllers\Controller;
use App\Models\Cmcs\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Yajra\DataTables\Facades\DataTables;

class ActivityController extends Controller
{
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $activities = Activity::forCompany(Auth::user()->company_id)
                ->select(['id', 'code', 'description', 'unit_price', 'unit_cost', 'created_at']);

            return DataTables::of($activities)
                ->editColumn('unit_price', function (Activity $activity) {
                    return format_currency($activity->unit_price);
                })
                ->editColumn('unit_cost', function (Activity $activity) {
                    return $activity->unit_cost !== null
                        ? format_currency($activity->unit_cost)
                        : '—';
                })
                ->make(true);
        }

        return view('cmcs.activities.index');
    }

    public function create()
    {
        return view('cmcs.activities.create');
    }

    public function store(Request $request)
    {
        $companyId = Auth::user()->company_id;

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('cmcs_activities', 'code')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'description' => ['required', 'string'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        Activity::create([
            'company_id' => $companyId,
            'branch_id' => session('branch_id') ?: Auth::user()->branch_id,
            'created_by' => Auth::id(),
            'code' => $validated['code'],
            'description' => $validated['description'],
            'unit_price' => $validated['unit_price'],
            'unit_cost' => $request->filled('unit_cost') ? $validated['unit_cost'] : null,
        ]);

        return redirect()
            ->route('cmcs.activities.index')
            ->with('success', 'Activity created successfully.');
    }
}
