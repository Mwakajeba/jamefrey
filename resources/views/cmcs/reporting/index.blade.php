@extends('layouts.main')

@section('title', 'Activity Reporting')

@push('styles')
<style>
    .report-stat {
        border: 0;
        border-radius: 12px;
        color: #fff;
    }

    .report-stat .stat-value {
        font-size: 2rem;
        font-weight: 700;
        line-height: 1;
    }

    .report-stat.done { background: #198754; }
    .report-stat.pending { background: #dc3545; }
    .report-stat.upcoming { background: #6c757d; }

    .date-board {
        border: 0;
        border-radius: 12px;
        box-shadow: 0 1px 4px rgba(16, 24, 40, 0.08);
        overflow: hidden;
    }

    .date-board .board-head {
        background: #f5f5f5;
        padding: 16px 18px;
    }

    .report-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin: 12px 16px;
        padding: 14px 16px;
        border-radius: 10px;
        border: 1px solid transparent;
        border-left-width: 6px;
    }

    .report-row.done {
        background: #e8f6ee;
        border-color: #b7e4c7;
        border-left-color: #198754;
    }

    .report-row.pending {
        background: #fdecea;
        border-color: #f5c2c7;
        border-left-color: #dc3545;
    }

    .report-row.future {
        background: #f5f5f5;
        border-color: #e6e6e6;
        border-left-color: #cfcfcf;
        opacity: 0.55;
    }

    .status-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        border-radius: 999px;
        padding: 4px 10px;
        font-size: 12px;
        font-weight: 700;
    }

    .status-pill.done { background: #198754; color: #fff; }
    .status-pill.pending { background: #dc3545; color: #fff; }
    .status-pill.future { background: #adb5bd; color: #fff; }

    .ticker-name { font-weight: 600; }

    .done-switch .form-check-input {
        width: 2.6rem;
        height: 1.35rem;
        cursor: pointer;
    }

    .report-row.future .form-check-input {
        cursor: not-allowed;
    }
</style>
@endpush

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'Activity Reporting', 'url' => '#', 'icon' => 'bx bx-bar-chart-alt-2']
        ]" />
        <h6 class="mb-0 text-uppercase">ACTIVITY REPORTING</h6>
        <p class="text-muted mb-3">Select a month, year, and location. Then choose an activity to see every date planned for it. Check the dates that were performed and save. Future dates stay faint and cannot be reported.</p>

        @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        @endif

        @if($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bx bx-error-circle me-2"></i>
            <ul class="mb-0">
                @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
                @endforeach
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        @endif

        <div class="card mb-3">
            <div class="card-body">
                <form method="GET" action="{{ route('cmcs.reporting.index') }}" id="report-filters" class="row g-3 align-items-end">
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
                    <div class="col-md-4">
                        <label class="form-label" for="location_id">Location</label>
                        <select class="form-select" id="location_id" name="location_id">
                            <option value="">Select location</option>
                            @foreach($locationOptions as $option)
                            <option value="{{ $option->id }}" @selected((string) $locationId === (string) $option->id)>{{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="activity_id">Activity</label>
                        <select class="form-select" id="activity_id" name="activity_id" @disabled(!$location)>
                            <option value="">{{ $location ? 'Select activity' : 'Select a location first' }}</option>
                            @foreach($activities as $option)
                            <option value="{{ $option->id }}" @selected((string) $activityId === (string) $option->id)>{{ $option->code }} — {{ $option->description }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-info text-white">
                            <i class="bx bx-search me-1"></i>Show
                        </button>
                    </div>
                </form>
            </div>
        </div>

        @if($location && $activity)
            <div class="row mb-3">
                <div class="col-md-4 mb-3 mb-md-0">
                    <div class="card report-stat done h-100">
                        <div class="card-body">
                            <div class="small text-uppercase">Performed</div>
                            <div class="stat-value">{{ $performedCount }}</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 mb-3 mb-md-0">
                    <div class="card report-stat pending h-100">
                        <div class="card-body">
                            <div class="small text-uppercase">Not performed</div>
                            <div class="stat-value">{{ $missedCount }}</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card report-stat upcoming h-100">
                        <div class="card-body">
                            <div class="small text-uppercase">Upcoming</div>
                            <div class="stat-value">{{ $upcomingCount }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <form method="POST" action="{{ route('cmcs.reporting.store') }}">
                @csrf
                <input type="hidden" name="month" value="{{ $month }}">
                <input type="hidden" name="year" value="{{ $year }}">
                <input type="hidden" name="location_id" value="{{ $location->id }}">
                <input type="hidden" name="activity_id" value="{{ $activity->id }}">

                <div class="card date-board mb-3">
                    <div class="board-head d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <h6 class="mb-1">{{ $location->name }}</h6>
                            <div class="fw-semibold">{{ $activity->code }} — {{ $activity->description }}</div>
                            <div class="text-muted small">{{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }} · planned dates</div>
                        </div>
                    </div>
                    <div class="card-body px-0 pb-2">
                        @forelse($plannedDates as $planned)
                            @php
                                $day = $planned->performed_on->copy()->startOfDay();
                                $key = $day->toDateString();
                                $isFuture = $day->gt($today);
                                $report = $reports->get($key);
                                $isDone = (bool) $report;
                                $state = $isFuture ? 'future' : ($isDone ? 'done' : 'pending');
                            @endphp
                            <div class="report-row {{ $state }}">
                                <div>
                                    <div class="mb-1">
                                        <span class="status-pill {{ $state }}">
                                            @if($isFuture)
                                                <i class="bx bx-time-five"></i> Upcoming
                                            @elseif($isDone)
                                                <i class="bx bx-check"></i>
                                            @else
                                                <i class="bx bx-x"></i>
                                            @endif
                                        </span>
                                    </div>
                                    <div class="fw-semibold">{{ $day->format('l, d M Y') }}</div>
                                    <div class="small text-muted mt-1">
                                        @if($isFuture)
                                            Future dates cannot be reported
                                        @elseif($isDone)
                                            Reported by <span class="ticker-name">{{ $report->tickedBy?->name ?: 'User' }}</span>
                                            · {{ optional($report->ticked_at)->format('d M Y, H:i') }}
                                        @else
                                            Not reported
                                        @endif
                                    </div>
                                </div>
                                <div class="form-check form-switch done-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch"
                                        name="dates[]" value="{{ $key }}"
                                        id="date-{{ $key }}"
                                        aria-label="{{ $day->format('d M Y') }}"
                                        @checked($isDone && !$isFuture)
                                        @disabled($isFuture)>
                                </div>
                            </div>
                        @empty
                            <p class="text-muted px-3 mb-3">No dates are planned for this activity in {{ \Carbon\Carbon::create($year, $month, 1)->format('F Y') }}.</p>
                        @endforelse
                    </div>
                </div>

                @if($plannedDates->isNotEmpty())
                <button type="submit" class="btn btn-success px-5">
                    <i class="bx bx-save me-1"></i>Save
                </button>
                @endif
            </form>
        @elseif($location)
            <div class="alert alert-light border">Select an activity, then click Show to see its planned dates.</div>
        @endif
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('report-filters');
    var locationSelect = document.getElementById('location_id');
    var activitySelect = document.getElementById('activity_id');

    locationSelect.addEventListener('change', function () {
        activitySelect.value = '';
        form.submit();
    });
});
</script>
@endpush
