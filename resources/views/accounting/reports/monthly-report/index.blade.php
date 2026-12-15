@extends('layouts.main')

@section('title', 'Monthly Accounting Report')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Accounting Reports', 'url' => route('reports.index'), 'icon' => 'bx bx-calculator'],
            ['label' => 'Monthly Report', 'url' => '#', 'icon' => 'bx bx-calendar']
        ]" />

        <h6 class="mb-0 text-uppercase">MONTHLY ACCOUNTING REPORT</h6>
        <hr />

        <div class="row">
            <div class="col-12">
                <div class="card radius-10 border-0 shadow-sm">
                    <div class="card-header bg-transparent border-0">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                            <h6 class="mb-0"><i class="bx bx-filter me-2"></i>Report Filters</h6>
                            <div class="d-flex gap-2">
                                <button type="submit" form="monthlyReportForm" class="btn btn-primary">
                                    <i class="bx bx-search me-1"></i> Generate Report
                                </button>
                                <button type="button" class="btn btn-danger" onclick="exportReport('pdf')">
                                    <i class="bx bx-file-pdf me-1"></i> PDF
                                </button>
                                <button type="button" class="btn btn-success" onclick="exportReport('excel')">
                                    <i class="bx bx-file me-1"></i> Excel
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="{{ route('accounting.reports.monthly-report') }}" id="monthlyReportForm">
                            <input type="hidden" name="generate" value="1">
                            <div class="row">
                                <div class="col-md-3">
                                    <label class="form-label" for="month">Month</label>
                                    <select class="form-select" id="month" name="month" required>
                                        @foreach(range(1, 12) as $m)
                                            <option value="{{ $m }}" {{ (int) $month === $m ? 'selected' : '' }}>
                                                {{ \Carbon\Carbon::create()->month($m)->format('F') }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label" for="year">Year</label>
                                    <select class="form-select" id="year" name="year" required>
                                        @for($y = now()->year; $y >= now()->year - 10; $y--)
                                            <option value="{{ $y }}" {{ (int) $year === $y ? 'selected' : '' }}>{{ $y }}</option>
                                        @endfor
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label" for="branch_id">Branch</label>
                                    <select class="form-select" id="branch_id" name="branch_id">
                                        @if(($branches->count() ?? 0) > 1)
                                            <option value="all" {{ $branchId === 'all' ? 'selected' : '' }}>All My Branches</option>
                                        @endif
                                        @foreach($branches as $branch)
                                            <option value="{{ $branch->id }}" {{ (string) $branchId === (string) $branch->id ? 'selected' : '' }}>
                                                {{ $branch->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        @php
            $summary = $reportData['summary'] ?? [];
            $periodLabel = \Carbon\Carbon::createFromDate($year, $month, 1)->format('F Y');
        @endphp

        <div class="row mt-3">
            <div class="col-md-3 mb-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <small class="text-muted">Total Revenue</small>
                        <h4 class="mb-0 text-success">{{ number_format($summary['total_revenue'] ?? 0, 2) }}</h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <small class="text-muted">Total Expenses</small>
                        <h4 class="mb-0 text-danger">{{ number_format($summary['total_expenses'] ?? 0, 2) }}</h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <small class="text-muted">Net (Revenue − Expenses)</small>
                        <h4 class="mb-0 {{ ($summary['net'] ?? 0) >= 0 ? 'text-success' : 'text-danger' }}">
                            {{ number_format($summary['net'] ?? 0, 2) }}
                        </h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <small class="text-muted">Total Bank Balance (as at {{ \Carbon\Carbon::parse($endDate)->format('d M Y') }})</small>
                        <h4 class="mb-0 text-primary">{{ number_format($summary['total_bank_balance'] ?? 0, 2) }}</h4>
                    </div>
                </div>
            </div>
        </div>

        {{-- Combined monthly report --}}
        <div class="row mt-2 mb-4">
            <div class="col-12">
                <div class="card radius-10 border-0 shadow-sm">
                    <div class="card-header bg-transparent">
                        <h6 class="mb-0"><i class="bx bx-file me-2"></i>Monthly Report — {{ $periodLabel }}</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 18%">Account Code</th>
                                        <th>Account Name</th>
                                        <th class="text-end" style="width: 20%">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr class="table-success">
                                        <td colspan="3"><strong>REVENUE</strong></td>
                                    </tr>
                                    @forelse($reportData['revenues'] as $account)
                                        <tr>
                                            <td>{{ $account->account_code }}</td>
                                            <td>{{ $account->account_name }}</td>
                                            <td class="text-end">{{ number_format($account->total, 2) }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="3" class="text-muted">No revenue for this month.</td>
                                        </tr>
                                    @endforelse
                                    <tr class="table-light">
                                        <td colspan="2" class="text-end"><strong>Total Revenue</strong></td>
                                        <td class="text-end"><strong>{{ number_format($summary['total_revenue'] ?? 0, 2) }}</strong></td>
                                    </tr>

                                    <tr class="table-danger">
                                        <td colspan="3"><strong>EXPENSES</strong></td>
                                    </tr>
                                    @forelse($reportData['expenses'] as $account)
                                        <tr>
                                            <td>{{ $account->account_code }}</td>
                                            <td>{{ $account->account_name }}</td>
                                            <td class="text-end">{{ number_format($account->total, 2) }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="3" class="text-muted">No expenses for this month.</td>
                                        </tr>
                                    @endforelse
                                    <tr class="table-light">
                                        <td colspan="2" class="text-end"><strong>Total Expenses</strong></td>
                                        <td class="text-end"><strong>{{ number_format($summary['total_expenses'] ?? 0, 2) }}</strong></td>
                                    </tr>
                                    <tr class="{{ ($summary['net'] ?? 0) >= 0 ? 'table-success' : 'table-danger' }}">
                                        <td colspan="2" class="text-end"><strong>Net (Revenue − Expenses)</strong></td>
                                        <td class="text-end"><strong>{{ number_format($summary['net'] ?? 0, 2) }}</strong></td>
                                    </tr>

                                    <tr class="table-primary">
                                        <td colspan="3">
                                            <strong>BANK BALANCES as at {{ \Carbon\Carbon::parse($endDate)->format('d M Y') }}</strong>
                                        </td>
                                    </tr>
                                    <tr class="table-light">
                                        <th>Bank Name</th>
                                        <th>GL Account</th>
                                        <th class="text-end">Balance</th>
                                    </tr>
                                    @forelse($reportData['bank_balances'] as $bank)
                                        <tr>
                                            <td>{{ $bank['bank_name'] }}{{ $bank['account_number'] ? ' ('.$bank['account_number'].')' : '' }}</td>
                                            <td>{{ $bank['account_code'] }} — {{ $bank['account_name'] }}</td>
                                            <td class="text-end">{{ number_format($bank['balance'], 2) }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="3" class="text-muted">No bank balances for this month.</td>
                                        </tr>
                                    @endforelse
                                    <tr class="table-primary">
                                        <td colspan="2" class="text-end"><strong>Total Bank Balance</strong></td>
                                        <td class="text-end"><strong>{{ number_format($summary['total_bank_balance'] ?? 0, 2) }}</strong></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
function exportReport(type) {
    const form = document.getElementById('monthlyReportForm');
    const params = new URLSearchParams(new FormData(form));
    params.set('export_type', type);
    window.location.href = '{{ route('accounting.reports.monthly-report.export') }}?' + params.toString();
}
</script>
@endpush
@endsection
