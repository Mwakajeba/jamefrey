@extends('layouts.main')

@section('title', 'Monthly Activity per Location Report')

@push('styles')
<style>
    .monthly-report th,
    .monthly-report td {
        vertical-align: middle;
    }

    .monthly-report .location-row td {
        background: #f5f5f5;
        font-weight: 700;
        text-transform: uppercase;
    }

    .monthly-report .location-link {
        color: #000;
        text-decoration: none;
    }

    .monthly-report .subtotal-row td {
        background: #fff8e8;
        font-weight: 600;
    }

    .monthly-report .grand-row td {
        background: #1f4b6e;
        color: #fff;
        font-weight: 700;
    }

    .monthly-report .amount {
        text-align: right;
        white-space: nowrap;
    }

    .monthly-report .count {
        text-align: center;
        width: 160px;
    }
</style>
@endpush

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'Monthly Activity per Location Report', 'url' => '#', 'icon' => 'bx bx-receipt']
        ]" />
        <h6 class="mb-0 text-uppercase">MONTHLY ACTIVITY PER LOCATION REPORT</h6>
        <p class="text-muted mb-3">Select a month and year. The report lists every location and its activities, the number of times each activity was reported, the unit price, and the total.</p>

        <div class="card mb-3">
            <div class="card-body">
                <form method="GET" action="{{ route('cmcs.monthly-report.index') }}" class="row g-3 align-items-end">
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
                        <button type="submit" class="btn btn-secondary">
                            <i class="bx bx-search me-1"></i>Show
                        </button>
                        <a href="{{ route('cmcs.monthly-report.export-pdf', ['month' => $month, 'year' => $year]) }}" class="btn btn-danger">
                            <i class="bx bxs-file-pdf me-1"></i>Export PDF
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h6 class="mb-3">{{ \Carbon\Carbon::create((int) $year, (int) $month, 1)->format('F Y') }}</h6>
                <div class="table-responsive">
                    <table class="table table-bordered monthly-report mb-0">
                        <thead>
                            <tr>
                                <th>Location and activities</th>
                                <th class="count">Frequency reported</th>
                                <th class="amount">Unit price</th>
                                <th class="amount">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($groups as $group)
                                <tr class="location-row">
                                    <td colspan="4">
                                        <a class="location-link" href="{{ route('cmcs.monthly-report.show', ['location' => $group['encoded_id'], 'month' => $month, 'year' => $year]) }}">{{ $group['name'] }}</a>
                                    </td>
                                </tr>
                                @forelse($group['rows'] as $row)
                                    <tr>
                                        <td>{{ $row['code'] }} — {{ $row['description'] }}</td>
                                        <td class="count">{{ $row['reported'] }}</td>
                                        <td class="amount">{{ format_currency($row['unit_price']) }}</td>
                                        <td class="amount">{{ format_currency($row['total']) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="text-muted">No activities assigned.</td>
                                    </tr>
                                @endforelse
                                @if(count($group['rows']))
                                    <tr class="subtotal-row">
                                        <td>Total for {{ $group['name'] }}</td>
                                        <td class="count">{{ $group['reported'] }}</td>
                                        <td></td>
                                        <td class="amount">{{ format_currency($group['total']) }}</td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-4">No locations found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                        @if(count($groups))
                        <tfoot>
                            <tr class="grand-row">
                                <td>Total for all locations</td>
                                <td class="count">{{ $grandReported }}</td>
                                <td></td>
                                <td class="amount">{{ format_currency($grandTotal) }}</td>
                            </tr>
                        </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
