@extends('layouts.main')

@section('title', 'Lease Details')

@section('content')
@php
    $tenantName = $lease->tenant?->customer?->name ?? $lease->tenant?->full_name ?? 'N/A';
    $tenantPhone = $lease->tenant?->customer?->phone ?? $lease->tenant?->phone;
    $tenantEmail = $lease->tenant?->customer?->email ?? $lease->tenant?->email;
    $statusColors = [
        'draft' => 'secondary',
        'active' => 'success',
        'expired' => 'danger',
        'terminated' => 'secondary',
        'renewed' => 'info',
    ];
    $paymentColors = [
        'current' => 'success',
        'overdue' => 'danger',
        'partial' => 'warning',
    ];
@endphp
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Property Management', 'url' => route('hotel.management.index'), 'icon' => 'bx bx-buildings'],
            ['label' => 'Leases', 'url' => route('leases.index'), 'icon' => 'bx bx-file'],
            ['label' => 'Details', 'url' => '#', 'icon' => 'bx bx-show']
        ]" />

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>
                {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <h4 class="card-title mb-0">{{ $lease->lease_number ?? ('Lease #' . $lease->id) }}</h4>
                    <p class="text-muted mb-0">{{ $tenantName }} · {{ $lease->property->name ?? 'Property' }}</p>
                </div>
                <div class="d-flex gap-2">
                    <a href="{{ route('leases.index') }}" class="btn btn-outline-secondary"><i class="bx bx-arrow-back me-1"></i> Back</a>
                    <a href="{{ route('leases.edit', $lease) }}" class="btn btn-primary"><i class="bx bx-edit me-1"></i> Edit Lease</a>
                </div>
            </div>
            <div class="card-body">
                <div class="row mb-4">
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <p class="text-muted mb-1">Status</p>
                            <span class="badge bg-{{ $statusColors[$lease->status] ?? 'light' }}">{{ ucfirst($lease->status ?? 'unknown') }}</span>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <p class="text-muted mb-1">Payment</p>
                            <span class="badge bg-{{ $paymentColors[$lease->payment_status] ?? 'light' }}">{{ ucfirst($lease->payment_status ?? 'unknown') }}</span>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <p class="text-muted mb-1">Monthly Rent</p>
                            <h5 class="mb-0">TSh {{ number_format($lease->monthly_rent ?? 0, 0) }}</h5>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <p class="text-muted mb-1">Period</p>
                            <h6 class="mb-0">{{ optional($lease->start_date)->format('M d, Y') }} - {{ optional($lease->end_date)->format('M d, Y') }}</h6>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <h6 class="text-muted mb-3">Lease Details</h6>
                        <table class="table table-borderless">
                            <tr>
                                <td><strong>Lease Number:</strong></td>
                                <td>{{ $lease->lease_number ?? ('#' . $lease->id) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Property:</strong></td>
                                <td>
                                    @if($lease->property)
                                        <a href="{{ route('properties.show', $lease->property) }}">{{ $lease->property->name }}</a>
                                    @else
                                        N/A
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td><strong>Room:</strong></td>
                                <td>
                                    @if($lease->room)
                                        {{ $lease->room->room_number }}{{ $lease->room->room_name ? ' - ' . $lease->room->room_name : '' }}
                                    @else
                                        Whole property
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td><strong>Start Date:</strong></td>
                                <td>{{ optional($lease->start_date)->format('M d, Y') ?? 'N/A' }}</td>
                            </tr>
                            <tr>
                                <td><strong>End Date:</strong></td>
                                <td>{{ optional($lease->end_date)->format('M d, Y') ?? 'N/A' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Rent Due Day:</strong></td>
                                <td>{{ $lease->rent_due_day ?? 'N/A' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Branch:</strong></td>
                                <td>{{ $lease->branch->name ?? 'N/A' }}</td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted mb-3">Tenant</h6>
                        <table class="table table-borderless">
                            <tr>
                                <td><strong>Name:</strong></td>
                                <td>
                                    @if($lease->tenant?->customer)
                                        <a href="{{ route('customers.show', Vinkla\Hashids\Facades\Hashids::encode($lease->tenant->customer->id)) }}">{{ $tenantName }}</a>
                                    @else
                                        {{ $tenantName }}
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <td><strong>Phone:</strong></td>
                                <td>{{ $tenantPhone ?: 'Not specified' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Email:</strong></td>
                                <td>{{ $tenantEmail ?: 'Not specified' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Customer No:</strong></td>
                                <td>{{ $lease->tenant?->customer?->customerNo ?: 'N/A' }}</td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div class="row mt-3">
                    <div class="col-md-6">
                        <h6 class="text-muted mb-3">Financials</h6>
                        <table class="table table-borderless">
                            <tr>
                                <td><strong>Monthly Rent:</strong></td>
                                <td>TSh {{ number_format($lease->monthly_rent ?? 0, 2) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Security Deposit:</strong></td>
                                <td>TSh {{ number_format($lease->security_deposit ?? 0, 2) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Paid Deposit:</strong></td>
                                <td>TSh {{ number_format($lease->paid_deposit ?? 0, 2) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Deposit Balance:</strong></td>
                                <td>TSh {{ number_format($lease->deposit_balance ?? 0, 2) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Late Fee:</strong></td>
                                <td>TSh {{ number_format($lease->late_fee_amount ?? 0, 2) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Grace Days:</strong></td>
                                <td>{{ $lease->late_fee_grace_days ?? 0 }}</td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted mb-3">Terms</h6>
                        <table class="table table-borderless">
                            <tr>
                                <td><strong>Terms & Conditions:</strong></td>
                                <td>{{ $lease->terms_conditions ?: 'None' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Special Conditions:</strong></td>
                                <td>{{ $lease->special_conditions ?: 'None' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Notes:</strong></td>
                                <td>{{ $lease->notes ?: 'None' }}</td>
                            </tr>
                            @if($lease->status === 'terminated')
                                <tr>
                                    <td><strong>Termination Date:</strong></td>
                                    <td>{{ optional($lease->termination_date)->format('M d, Y') ?? 'N/A' }}</td>
                                </tr>
                                <tr>
                                    <td><strong>Termination Reason:</strong></td>
                                    <td>{{ $lease->termination_reason ?: 'N/A' }}</td>
                                </tr>
                            @endif
                            <tr>
                                <td><strong>Created By:</strong></td>
                                <td>{{ $lease->createdBy->name ?? 'N/A' }}</td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
