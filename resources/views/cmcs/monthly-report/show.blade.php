@extends('layouts.main')

@section('title', $location->name.' — Monthly days')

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

    .day-grid thead .activity-col {
        background: #f5f5f5;
        z-index: 2;
    }

    .day-grid .day-head {
        min-width: 32px;
        background: #f5f5f5;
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

    .day-y {
        background: #198754;
        cursor: help;
    }

    .day-n {
        background: #dc3545;
    }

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
            ['label' => 'Monthly Activity per Location Report', 'url' => route('cmcs.monthly-report.index', ['month' => $month, 'year' => $year]), 'icon' => 'bx bx-receipt'],
            ['label' => $location->name, 'url' => '#', 'icon' => 'bx bx-map']
        ]" />
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h6 class="mb-1 text-uppercase">{{ $location->name }}</h6>
                <p class="text-muted mb-0">{{ \Carbon\Carbon::create((int) $year, (int) $month, 1)->format('F Y') }}. A planned day that was reported is a green Y. A planned day that was not reported is a red N. Days that are not on the timetable are left empty.</p>
            </div>
            <a href="{{ route('cmcs.monthly-report.index', ['month' => $month, 'year' => $year]) }}" class="btn btn-secondary">
                <i class="bx bx-arrow-back me-1"></i>Back
            </a>
        </div>

        <div class="mb-3">
            <span class="day-legend"><span class="swatch day-box day-y">Y</span> Reported</span>
            <span class="day-legend"><span class="swatch day-box day-n">N</span> Not reported</span>
            <span class="day-legend"><span class="swatch" style="background:#f5f5f5;color:#666;border:1px solid #ddd;"></span> Not on the timetable</span>
        </div>

        <div class="card">
            <div class="card-body">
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
                            @forelse($activities as $activity)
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
                                <td class="activity-col">No activities assigned.</td>
                                @foreach($days as $day)
                                <td></td>
                                @endforeach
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
