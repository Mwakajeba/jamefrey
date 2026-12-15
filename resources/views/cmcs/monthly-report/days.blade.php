@extends('layouts.main')

@section('title', 'All Locations Activity Days')

@push('styles')
<style>
    .day-grid th,
    .day-grid td {
        vertical-align: middle;
        text-align: center;
        padding: 6px 4px;
        font-size: 12px;
    }

    .day-grid .activity-col {
        position: sticky;
        left: 0;
        z-index: 1;
        min-width: 260px;
        text-align: left;
        background: #fff;
        font-weight: 600;
    }

    .day-grid thead .activity-col,
    .day-grid .location-head .activity-col {
        background: #f5f5f5;
        z-index: 2;
    }

    .day-grid .day-head,
    .day-grid .location-head td {
        background: #f5f5f5;
        font-weight: 700;
    }

    .day-grid .location-head td {
        text-align: left;
        text-transform: uppercase;
    }

    .day-box {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 22px;
        height: 22px;
        border-radius: 4px;
        color: #fff;
        font-weight: 700;
        line-height: 1;
    }

    .day-y { background: #198754; cursor: help; }
    .day-n { background: #dc3545; }

    .day-legend {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-right: 16px;
        font-size: 13px;
    }

    .day-legend .swatch {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 22px;
        height: 22px;
        border-radius: 4px;
        font-weight: 700;
        color: #fff;
        font-size: 12px;
    }
</style>
@endpush

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'All Locations Activity Days', 'url' => '#', 'icon' => 'bx bx-grid-alt']
        ]" />
        <h6 class="mb-0 text-uppercase">ALL LOCATIONS ACTIVITY DAYS</h6>
        <p class="text-muted mb-3">Select a month and year to see every location and activity. A reported day is a green Y. A planned day that was not reported is a red N. Hover a Y to see who reported it.</p>

        <div class="card mb-3">
            <div class="card-body">
                <form method="GET" action="{{ route('cmcs.monthly-report.days') }}" class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label" for="month">Month</label>
                        <select class="form-select" id="month" name="month">
                            @foreach(range(1, 12) as $monthNumber)
                            <option value="{{ $monthNumber }}" @selected((int) $month === $monthNumber)>{{ \Carbon\Carbon::create((int) $year, $monthNumber, 1)->format('F') }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="year">Year</label>
                        <select class="form-select" id="year" name="year">
                            @foreach($years as $yearNumber)
                            <option value="{{ $yearNumber }}" @selected((int) $year === (int) $yearNumber)>{{ $yearNumber }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 d-flex gap-2">
                        <button type="submit" class="btn btn-dark">
                            <i class="bx bx-search me-1"></i>Show
                        </button>
                        <a href="{{ route('cmcs.monthly-report.days-pdf', ['month' => $month, 'year' => $year]) }}" class="btn btn-danger">
                            <i class="bx bxs-file-pdf me-1"></i>Export PDF
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <div class="mb-3">
            <span class="day-legend"><span class="swatch day-box day-y">Y</span> Reported</span>
            <span class="day-legend"><span class="swatch day-box day-n">N</span> Not reported</span>
            <span class="day-legend"><span class="swatch" style="background:#f5f5f5;color:#666;border:1px solid #ddd;"></span> Not on the timetable</span>
        </div>

        <div class="card">
            <div class="card-body">
                <h6 class="mb-3">{{ \Carbon\Carbon::create((int) $year, (int) $month, 1)->format('F Y') }}</h6>
                <div class="table-responsive">
                    <table class="table table-bordered day-grid mb-0">
                        <thead>
                            <tr>
                                <th class="activity-col">Activity/Days</th>
                                @foreach($days as $day)
                                <th class="day-head">{{ $day }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($locations as $location)
                                <tr class="location-head">
                                    <td class="activity-col" colspan="{{ count($days) + 1 }}">{{ $location['name'] }}</td>
                                </tr>
                                @forelse($location['activities'] as $activity)
                                    <tr>
                                        <td class="activity-col">{{ $activity['code'] }} — {{ $activity['description'] }}</td>
                                        @foreach($days as $day)
                                            @php $cell = $activity['cells'][$day]; @endphp
                                            <td>
                                                @if($cell['mark'] === 'Y')
                                                    <span class="day-box day-y" title="Reported by {{ $cell['by'] }}">Y</span>
                                                @elseif($cell['mark'] === 'N')
                                                    <span class="day-box day-n">N</span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr>
                                        <td class="activity-col text-muted">No activities assigned.</td>
                                        @foreach($days as $day)
                                        <td></td>
                                        @endforeach
                                    </tr>
                                @endforelse
                            @empty
                                <tr>
                                    <td colspan="{{ count($days) + 1 }}" class="text-center text-muted py-4">No locations found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
