@extends('layouts.main')

@section('title', 'Edit Lease')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Property Management', 'url' => route('hotel.management.index'), 'icon' => 'bx bx-buildings'],
            ['label' => 'Leases', 'url' => route('leases.index'), 'icon' => 'bx bx-file'],
            ['label' => 'Edit', 'url' => '#', 'icon' => 'bx bx-edit']
        ]" />

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>
                {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if(session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>
                {{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <h4 class="card-title mb-0">Edit Lease {{ $lease->lease_number ?? ('#' . $lease->id) }}</h4>
                    <p class="text-muted mb-0">Update the lease details below</p>
                </div>
                <a href="{{ route('leases.index') }}" class="btn btn-outline-secondary"><i class="bx bx-arrow-back me-1"></i> Back</a>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('leases.update', $lease) }}">
                    @csrf
                    @method('PUT')

                    <h6 class="text-uppercase text-muted mb-3">Lease Details</h6>
                    <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Property <span class="text-danger">*</span></label>
                                <select name="property_id" class="form-select select2-single @error('property_id') is-invalid @enderror" required>
                                    <option value="">Select Property</option>
                                    @foreach(($properties ?? []) as $property)
                                        <option value="{{ $property->id }}" {{ old('property_id', $lease->property_id) == $property->id ? 'selected' : '' }}>{{ $property->name }}</option>
                                    @endforeach
                                </select>
                                @error('property_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Room</label>
                                <select name="room_id" class="form-select select2-single @error('room_id') is-invalid @enderror">
                                    <option value="">Select Room (optional)</option>
                                    @foreach(($rooms ?? []) as $room)
                                        <option value="{{ $room->id }}" {{ old('room_id', $lease->room_id) == $room->id ? 'selected' : '' }}>
                                            {{ $room->room_number }}{{ $room->room_name ? ' - ' . $room->room_name : '' }} ({{ ucfirst($room->room_type) }})
                                        </option>
                                    @endforeach
                                </select>
                                @error('room_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Tenant <span class="text-danger">*</span></label>
                                <select name="customer_id" class="form-select select2-single @error('customer_id') is-invalid @enderror" required>
                                    <option value="">Select Customer</option>
                                    @foreach(($customers ?? []) as $customer)
                                        <option value="{{ $customer->id }}" {{ old('customer_id', $selectedCustomerId) == $customer->id ? 'selected' : '' }}>{{ $customer->name }}{{ $customer->phone ? ' (' . $customer->phone . ')' : '' }}</option>
                                    @endforeach
                                </select>
                                @error('customer_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @if(($customers ?? collect())->isEmpty())
                                    <small class="text-muted">No customers found. <a href="{{ route('customers.create') }}">Add a customer</a> first.</small>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Start Date <span class="text-danger">*</span></label>
                                <input type="date" name="start_date" class="form-control @error('start_date') is-invalid @enderror" value="{{ old('start_date', optional($lease->start_date)->format('Y-m-d')) }}" required>
                                @error('start_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">End Date <span class="text-danger">*</span></label>
                                <input type="date" name="end_date" class="form-control @error('end_date') is-invalid @enderror" value="{{ old('end_date', optional($lease->end_date)->format('Y-m-d')) }}" required>
                                @error('end_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Rent Due Day <span class="text-danger">*</span></label>
                                <input type="number" name="rent_due_day" class="form-control @error('rent_due_day') is-invalid @enderror" min="1" max="31" value="{{ old('rent_due_day', $lease->rent_due_day) }}" required>
                                @error('rent_due_day')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Status <span class="text-danger">*</span></label>
                                <select name="status" class="form-select @error('status') is-invalid @enderror" required>
                                    @foreach(['draft' => 'Draft', 'active' => 'Active', 'expired' => 'Expired', 'terminated' => 'Terminated', 'renewed' => 'Renewed'] as $value => $label)
                                        <option value="{{ $value }}" {{ old('status', $lease->status) == $value ? 'selected' : '' }}>{{ $label }}</option>
                                    @endforeach
                                </select>
                                @error('status')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Payment Status <span class="text-danger">*</span></label>
                                <select name="payment_status" class="form-select @error('payment_status') is-invalid @enderror" required>
                                    @foreach(['current' => 'Current', 'overdue' => 'Overdue', 'partial' => 'Partial'] as $value => $label)
                                        <option value="{{ $value }}" {{ old('payment_status', $lease->payment_status) == $value ? 'selected' : '' }}>{{ $label }}</option>
                                    @endforeach
                                </select>
                                @error('payment_status')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>

                    <h6 class="text-uppercase text-muted mb-3">Financials</h6>
                    <div class="row">
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Monthly Rent (TSh) <span class="text-danger">*</span></label>
                                <input type="number" name="monthly_rent" class="form-control @error('monthly_rent') is-invalid @enderror" min="0" value="{{ old('monthly_rent', $lease->monthly_rent) }}" required>
                                @error('monthly_rent')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Security Deposit (TSh)</label>
                                <input type="number" name="security_deposit" class="form-control @error('security_deposit') is-invalid @enderror" min="0" value="{{ old('security_deposit', $lease->security_deposit) }}">
                                @error('security_deposit')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label class="form-label">Late Fee (TSh) / Grace Days</label>
                                <div class="input-group">
                                    <input type="number" name="late_fee_amount" class="form-control @error('late_fee_amount') is-invalid @enderror" min="0" placeholder="0" value="{{ old('late_fee_amount', $lease->late_fee_amount) }}">
                                    <input type="number" name="late_fee_grace_days" class="form-control @error('late_fee_grace_days') is-invalid @enderror" min="0" placeholder="Grace Days" value="{{ old('late_fee_grace_days', $lease->late_fee_grace_days) }}">
                                </div>
                                @error('late_fee_amount')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                @error('late_fee_grace_days')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>

                    <h6 class="text-uppercase text-muted mb-3">Terms</h6>
                    <div class="mb-3">
                        <label class="form-label">Terms & Conditions</label>
                        <textarea name="terms_conditions" rows="3" class="form-control @error('terms_conditions') is-invalid @enderror" placeholder="Enter general terms...">{{ old('terms_conditions', $lease->terms_conditions) }}</textarea>
                        @error('terms_conditions')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Special Conditions</label>
                        <textarea name="special_conditions" rows="2" class="form-control @error('special_conditions') is-invalid @enderror" placeholder="Any special conditions...">{{ old('special_conditions', $lease->special_conditions) }}</textarea>
                        @error('special_conditions')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <textarea name="notes" rows="2" class="form-control @error('notes') is-invalid @enderror" placeholder="Internal notes...">{{ old('notes', $lease->notes) }}</textarea>
                        @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i> Update Lease</button>
                        <a href="{{ route('leases.index') }}" class="btn btn-secondary"><i class="bx bx-x me-1"></i> Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', function() {
    if (typeof $ !== 'undefined' && $.fn.select2) {
        $('.select2-single').select2();
    }
});
</script>
@endpush
