<?php

namespace App\Http\Controllers\Cmcs;

use App\Http\Controllers\Controller;
use App\Models\Cmcs\ActivityReport;
use App\Models\Cmcs\ActivityTimetable;
use App\Models\Cmcs\Location;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

class MonthlyActivityReportController extends Controller
{
    public function index(Request $request)
    {
        $month = $this->month($request->input('month'));
        $year = $this->year($request->input('year'));

        return view('cmcs.monthly-report.index', array_merge($this->summary($year, $month), [
            'years' => range(now()->year - 2, now()->year + 1),
        ]));
    }

    public function exportPdf(Request $request)
    {
        $month = $this->month($request->input('month'));
        $year = $this->year($request->input('year'));

        $pdf = Pdf::loadView('cmcs.monthly-report.export-pdf', array_merge($this->summary($year, $month), [
            'company' => current_company(),
        ]))->setPaper('a4', 'portrait');

        return $pdf->download('cmcs-monthly-report-'.$year.'-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT).'.pdf');
    }

    public function show(Request $request, string $location)
    {
        $month = $this->month($request->input('month'));
        $year = $this->year($request->input('year'));
        $locationModel = $this->findLocation($location);
        $board = $this->dayBoards($year, $month, $locationModel->id);

        return view('cmcs.monthly-report.show', [
            'location' => $locationModel,
            'month' => $month,
            'year' => $year,
            'days' => $board['days'],
            'activities' => $board['locations'][0]['activities'] ?? collect(),
        ]);
    }

    public function days(Request $request)
    {
        $month = $this->month($request->input('month'));
        $year = $this->year($request->input('year'));
        $board = $this->dayBoards($year, $month);

        return view('cmcs.monthly-report.days', [
            'month' => $month,
            'year' => $year,
            'years' => range(now()->year - 2, now()->year + 1),
            'days' => $board['days'],
            'locations' => $board['locations'],
        ]);
    }

    public function exportDaysPdf(Request $request)
    {
        $month = $this->month($request->input('month'));
        $year = $this->year($request->input('year'));
        $board = $this->dayBoards($year, $month);

        $pdf = Pdf::loadView('cmcs.monthly-report.days-pdf', [
            'company' => current_company(),
            'month' => $month,
            'year' => $year,
            'days' => $board['days'],
            'locations' => $board['locations'],
        ])->setPaper('a4', 'landscape');

        return $pdf->download('cmcs-activity-days-'.$year.'-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT).'.pdf');
    }

    private function summary(int $year, int $month): array
    {
        $companyId = Auth::user()->company_id;
        [$start, $end] = $this->monthBounds($year, $month);

        $reportedCounts = ActivityReport::forCompany($companyId)
            ->whereBetween('report_date', [$start->toDateString(), $end->toDateString()])
            ->select('location_id', 'activity_id', DB::raw('COUNT(*) as reported_count'))
            ->groupBy('location_id', 'activity_id')
            ->get()
            ->keyBy(fn ($row) => $row->location_id.'-'.$row->activity_id);

        $locations = Location::forCompany($companyId)
            ->with(['activities' => fn ($query) => $query->orderBy('code')])
            ->orderBy('id')
            ->get();

        $groups = [];
        $grandReported = 0;
        $grandTotal = 0.0;

        foreach ($locations as $location) {
            $rows = [];
            $locationReported = 0;
            $locationTotal = 0.0;

            foreach ($location->activities as $activity) {
                $reported = (int) ($reportedCounts->get($location->id.'-'.$activity->id)->reported_count ?? 0);
                $unitPrice = (float) $activity->unit_price;
                $total = $reported * $unitPrice;

                $rows[] = [
                    'code' => $activity->code,
                    'description' => $activity->description,
                    'reported' => $reported,
                    'unit_price' => $unitPrice,
                    'total' => $total,
                ];

                $locationReported += $reported;
                $locationTotal += $total;
            }

            $groups[] = [
                'name' => $location->name,
                'encoded_id' => $location->encoded_id,
                'rows' => $rows,
                'reported' => $locationReported,
                'total' => $locationTotal,
            ];

            $grandReported += $locationReported;
            $grandTotal += $locationTotal;
        }

        return [
            'month' => $month,
            'year' => $year,
            'groups' => $groups,
            'grandReported' => $grandReported,
            'grandTotal' => $grandTotal,
        ];
    }

    private function dayBoards(int $year, int $month, ?int $locationId = null): array
    {
        $companyId = Auth::user()->company_id;
        [$start, $end] = $this->monthBounds($year, $month);

        $locations = Location::forCompany($companyId)
            ->with(['activities' => fn ($query) => $query->orderBy('code')])
            ->when($locationId, fn ($query) => $query->where('id', $locationId))
            ->orderBy('id')
            ->get();

        $locationIds = $locations->pluck('id');

        $planned = ActivityTimetable::forCompany($companyId)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('performed_on', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy(fn ($row) => $row->location_id.'-'.$row->activity_id)
            ->map(fn ($rows) => $rows->map(fn ($row) => (int) $row->performed_on->day)->flip());

        $reported = ActivityReport::forCompany($companyId)
            ->with('tickedBy:id,name')
            ->whereIn('location_id', $locationIds)
            ->whereBetween('report_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy(fn ($row) => $row->location_id.'-'.$row->activity_id)
            ->map(fn ($rows) => $rows->keyBy(fn ($row) => (int) $row->report_date->day));

        $days = range(1, $start->daysInMonth);

        $boards = $locations->map(function (Location $location) use ($days, $planned, $reported) {
            $activities = $location->activities->map(function ($activity) use ($location, $days, $planned, $reported) {
                $key = $location->id.'-'.$activity->id;
                $plannedDays = $planned->get($key, collect());
                $reportedDays = $reported->get($key, collect());
                $cells = [];

                foreach ($days as $day) {
                    if (!$plannedDays->has($day)) {
                        $cells[$day] = ['mark' => '', 'by' => null];
                    } elseif ($reportedDays->has($day)) {
                        $report = $reportedDays->get($day);
                        $cells[$day] = [
                            'mark' => 'Y',
                            'by' => $report->tickedBy?->name ?: 'User',
                        ];
                    } else {
                        $cells[$day] = ['mark' => 'N', 'by' => null];
                    }
                }

                return [
                    'code' => $activity->code,
                    'description' => $activity->description,
                    'cells' => $cells,
                ];
            });

            return [
                'name' => $location->name,
                'activities' => $activities,
            ];
        });

        return [
            'days' => $days,
            'locations' => $boards,
        ];
    }

    private function findLocation(string $encodedId): Location
    {
        $id = Hashids::decode($encodedId)[0] ?? null;
        if (!$id) {
            abort(404);
        }

        return Location::forCompany(Auth::user()->company_id)->findOrFail($id);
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
