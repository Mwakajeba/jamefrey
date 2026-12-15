@if($errors->any())
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <i class="bx bx-error-circle me-2"></i>
    Please fix the following errors:
    <ul class="mb-0 mt-2">
        @foreach($errors->all() as $error)
        <li>{{ $error }}</li>
        @endforeach
    </ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
</div>
@endif

<form action="{{ route('cmcs.activities.store') }}" method="POST">
    @csrf

    <div class="row">
        <div class="col-md-6 mb-3">
            <label class="form-label">Code <span class="text-danger">*</span></label>
            <input type="text" name="code" class="form-control @error('code') is-invalid @enderror"
                value="{{ old('code') }}" placeholder="Enter activity code" required>
            @error('code') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>

        <div class="col-md-12 mb-3">
            <label class="form-label">Description <span class="text-danger">*</span></label>
            <textarea name="description" class="form-control @error('description') is-invalid @enderror"
                rows="3" placeholder="Enter activity description" required>{{ old('description') }}</textarea>
            @error('description') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>

        <div class="col-md-6 mb-3">
            <label class="form-label">Unit Price <span class="text-danger">*</span></label>
            <input type="number" name="unit_price" step="0.01" min="0"
                class="form-control @error('unit_price') is-invalid @enderror"
                value="{{ old('unit_price') }}" placeholder="0.00" required>
            @error('unit_price') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>

        <div class="col-md-6 mb-3">
            <label class="form-label">Unit Cost</label>
            <input type="number" name="unit_cost" step="0.01" min="0"
                class="form-control @error('unit_cost') is-invalid @enderror"
                value="{{ old('unit_cost') }}" placeholder="Optional">
            <small class="text-muted">Optional</small>
            @error('unit_cost') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <button type="submit" class="btn btn-primary px-5">
                <i class="bx bx-save me-1"></i>Create Activity
            </button>
            <a href="{{ route('cmcs.activities.index') }}" class="btn btn-secondary px-5 ms-2">
                <i class="bx bx-x me-1"></i>Cancel
            </a>
        </div>
    </div>
</form>
