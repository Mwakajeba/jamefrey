@extends('layouts.main')

@section('title', 'New Count Session')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Inventory Management', 'url' => route('inventory.index'), 'icon' => 'bx bx-package'],
            ['label' => 'Inventory Count', 'url' => route('inventory.counts.index'), 'icon' => 'bx bx-clipboard-check'],
            ['label' => 'New Count Session', 'url' => '#', 'icon' => 'bx bx-plus']
        ]" />

        <div class="row mb-3">
            <div class="col-12">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h4 class="mb-1">
                            <i class="bx bx-clipboard-check me-2 text-primary"></i>New Count Session
                        </h4>
                        <p class="text-muted mb-0">Select a branch and location, then start counting. Completing the session updates stock and GL.</p>
                    </div>
                    <a href="{{ route('inventory.counts.index') }}" class="btn btn-outline-secondary">
                        <i class="bx bx-arrow-back me-1"></i> Back
                    </a>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-lg-8">
                <div class="card radius-10">
                    <div class="card-header bg-transparent border-bottom">
                        <h6 class="mb-0"><i class="bx bx-edit me-2 text-primary"></i>Session details</h6>
                    </div>
                    <div class="card-body">
                        @if($errors->any())
                            <div class="alert alert-danger">
                                <ul class="mb-0">
                                    @foreach($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <form action="{{ route('inventory.counts.sessions.store') }}" method="POST" id="count-session-form">
                            @csrf

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="branch_id" class="form-label fw-bold">Branch <span class="text-danger">*</span></label>
                                    <select class="form-select @error('branch_id') is-invalid @enderror"
                                            id="branch_id"
                                            name="branch_id"
                                            required>
                                        <option value="">Select branch</option>
                                        @foreach($branches as $branch)
                                            <option value="{{ $branch->id }}" {{ (string) old('branch_id', $selectedBranchId) === (string) $branch->id ? 'selected' : '' }}>
                                                {{ $branch->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('branch_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                    <small class="text-muted">Choose the branch to count.</small>
                                </div>
                                <div class="col-md-6">
                                    <label for="inventory_location_id" class="form-label fw-bold">Location <span class="text-danger">*</span></label>
                                    <select class="form-select @error('inventory_location_id') is-invalid @enderror"
                                            id="inventory_location_id"
                                            name="inventory_location_id"
                                            required>
                                        <option value="">Select a branch first</option>
                                    </select>
                                    @error('inventory_location_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                    <small class="text-muted">Items at this location will appear on the count sheet.</small>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-8">
                                    <label for="name" class="form-label fw-bold">Session Name <span class="text-danger">*</span></label>
                                    <input type="text"
                                           class="form-control @error('name') is-invalid @enderror"
                                           id="name"
                                           name="name"
                                           value="{{ old('name') }}"
                                           placeholder="e.g. Main Warehouse count - October 2026"
                                           required>
                                    @error('name')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-md-4">
                                    <label for="count_date" class="form-label fw-bold">Count Date <span class="text-danger">*</span></label>
                                    <input type="date"
                                           class="form-control @error('count_date') is-invalid @enderror"
                                           id="count_date"
                                           name="count_date"
                                           value="{{ old('count_date', now()->toDateString()) }}"
                                           required>
                                    @error('count_date')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>

                            <div class="mb-4">
                                <label for="notes" class="form-label fw-bold">Description</label>
                                <textarea class="form-control @error('notes') is-invalid @enderror"
                                          id="notes"
                                          name="notes"
                                          rows="3"
                                          placeholder="Optional notes for this count">{{ old('notes') }}</textarea>
                                @error('notes')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="d-flex justify-content-end gap-2">
                                <a href="{{ route('inventory.counts.index') }}" class="btn btn-outline-secondary">Cancel</a>
                                <button type="submit" class="btn btn-primary">
                                    <i class="bx bx-check-circle me-1"></i>Start Counting
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card radius-10 border-start border-0 border-3 border-primary h-100">
                    <div class="card-body">
                        <h6 class="mb-3"><i class="bx bx-info-circle me-1 text-primary"></i>How it works</h6>
                        <div class="d-flex mb-3">
                            <div class="flex-shrink-0">
                                <span class="badge bg-primary rounded-circle" style="width: 28px; height: 28px; line-height: 20px;">1</span>
                            </div>
                            <div class="ms-3">
                                <strong>Branch &amp; location</strong>
                                <p class="text-muted small mb-0">Select the branch, then the location whose stock you will count.</p>
                            </div>
                        </div>
                        <div class="d-flex mb-3">
                            <div class="flex-shrink-0">
                                <span class="badge bg-primary rounded-circle" style="width: 28px; height: 28px; line-height: 20px;">2</span>
                            </div>
                            <div class="ms-3">
                                <strong>Count sheet</strong>
                                <p class="text-muted small mb-0">After you save, the sheet lists all items at that location. Enter physical qty or import Excel.</p>
                            </div>
                        </div>
                        <div class="d-flex">
                            <div class="flex-shrink-0">
                                <span class="badge bg-primary rounded-circle" style="width: 28px; height: 28px; line-height: 20px;">3</span>
                            </div>
                            <div class="ms-3">
                                <strong>Complete</strong>
                                <p class="text-muted small mb-0">Complete posts stock adjustments and GL automatically for counted variances.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
$(document).ready(function() {
    const locationsUrl = @json(route('inventory.locations.user-assigned'));
    const defaultLocationId = @json((string) $defaultLocationId);

    function fillLocations(locations, selectedId) {
        const select = $('#inventory_location_id');
        select.empty().append('<option value="">Select location</option>');

        if (!locations || locations.length === 0) {
            select.append('<option value="">No locations found for this branch</option>');
            return;
        }

        locations.forEach(function(location) {
            const option = $('<option></option>').attr('value', location.id).text(location.name);
            if (String(selectedId) === String(location.id)) {
                option.attr('selected', 'selected');
            }
            select.append(option);
        });
    }

    function loadLocations(branchId, selectedLocationId) {
        const select = $('#inventory_location_id');
        select.empty().append('<option value="">Loading locations...</option>').prop('disabled', true);

        if (!branchId) {
            select.empty().append('<option value="">Select a branch first</option>').prop('disabled', false);
            return;
        }

        $.get(locationsUrl, { branch_id: branchId })
            .done(function(data) {
                fillLocations(data, selectedLocationId);
                select.prop('disabled', false);
            })
            .fail(function() {
                select.empty().append('<option value="">Failed to load locations</option>').prop('disabled', false);
            });
    }

    $('#branch_id').on('change', function() {
        loadLocations($(this).val(), '');
    });

    const initialBranchId = $('#branch_id').val();
    if (initialBranchId) {
        loadLocations(initialBranchId, defaultLocationId);
    }
});
</script>
@endpush
