@php
    $isEdit = isset($location) && $location;
    $rows = old('activities', $assignedRows ?? [['activity_id' => '', 'frequency_per_month' => '', 'distance_metres' => '']]);
    $activityOptions = $activities->map(function ($activity) {
        return [
            'id' => $activity->id,
            'label' => $activity->code.' — '.$activity->description,
        ];
    })->values();
@endphp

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

@if($activities->isEmpty())
<div class="alert alert-warning">
    <i class="bx bx-info-circle me-1"></i>
    Create at least one activity before assigning it to a location.
    <a href="{{ route('cmcs.activities.create') }}">Add an activity</a>
</div>
@endif

<form action="{{ $isEdit ? route('cmcs.locations.update', $location->encoded_id) : route('cmcs.locations.store') }}" method="POST">
    @csrf
    @if($isEdit) @method('PUT') @endif

    <div class="row">
        <div class="col-md-12 mb-3">
            <label class="form-label">Location <span class="text-danger">*</span></label>
            <input type="text" name="name" class="form-control @error('name') is-invalid @enderror"
                value="{{ old('name', optional($location)->name) }}" placeholder="Enter location name" required>
            @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
    </div>

    <div class="d-flex align-items-center justify-content-between mb-2">
        <h6 class="mb-0">Assigned activities</h6>
        <button type="button" class="btn btn-sm btn-outline-success" id="add-activity-row" @disabled($activities->isEmpty())>
            <i class="bx bx-plus me-1"></i>Add activity
        </button>
    </div>
    @error('activities') <div class="text-danger small mb-2">{{ $message }}</div> @enderror

    <div id="activity-rows">
        @foreach($rows as $index => $row)
        <div class="row activity-row align-items-end mb-3">
            <div class="col-md-6">
                <label class="form-label">Activity <span class="text-danger">*</span></label>
                <select name="activities[{{ $index }}][activity_id]" class="form-select @error('activities.'.$index.'.activity_id') is-invalid @enderror" required>
                    <option value="">Select activity</option>
                    @foreach($activities as $activity)
                    <option value="{{ $activity->id }}" @selected((string) ($row['activity_id'] ?? '') === (string) $activity->id)>
                        {{ $activity->code }} — {{ $activity->description }}
                    </option>
                    @endforeach
                </select>
                @error('activities.'.$index.'.activity_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-2">
                <label class="form-label">Frequency per month <span class="text-danger">*</span></label>
                <input type="number" name="activities[{{ $index }}][frequency_per_month]" min="0" step="1"
                    class="form-control @error('activities.'.$index.'.frequency_per_month') is-invalid @enderror"
                    value="{{ $row['frequency_per_month'] ?? '' }}" placeholder="0" required>
                @error('activities.'.$index.'.frequency_per_month') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-2">
                <label class="form-label">Distance (m) <span class="text-danger">*</span></label>
                <input type="number" name="activities[{{ $index }}][distance_metres]" min="0" step="1"
                    class="form-control @error('activities.'.$index.'.distance_metres') is-invalid @enderror"
                    value="{{ $row['distance_metres'] ?? '' }}" placeholder="0" required>
                @error('activities.'.$index.'.distance_metres') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-2">
                <button type="button" class="btn btn-outline-danger w-100 remove-activity-row">
                    <i class="bx bx-trash me-1"></i>Remove
                </button>
            </div>
        </div>
        @endforeach
    </div>

    <div class="row mt-2">
        <div class="col-12">
            <button type="submit" class="btn btn-success px-5" @disabled($activities->isEmpty())>
                <i class="bx bx-save me-1"></i>{{ $isEdit ? 'Update' : 'Create' }} Location
            </button>
            <a href="{{ route('cmcs.locations.index') }}" class="btn btn-secondary px-5 ms-2">
                <i class="bx bx-x me-1"></i>Cancel
            </a>
        </div>
    </div>
</form>

<script type="application/json" id="cmcs-activity-options">@json($activityOptions)</script>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', function () {
    var options = JSON.parse(document.getElementById('cmcs-activity-options').textContent || '[]');
    var container = document.getElementById('activity-rows');
    var addButton = document.getElementById('add-activity-row');

    function nextIndex() {
        var highest = -1;
        container.querySelectorAll('.activity-row select').forEach(function (select) {
            var match = select.name.match(/activities\[(\d+)\]/);
            if (match) {
                highest = Math.max(highest, parseInt(match[1], 10));
            }
        });
        return highest + 1;
    }

    function optionMarkup(selectedId) {
        var html = '<option value="">Select activity</option>';
        options.forEach(function (option) {
            var selected = String(option.id) === String(selectedId) ? ' selected' : '';
            html += '<option value="' + option.id + '"' + selected + '>' + option.label.replace(/</g, '&lt;') + '</option>';
        });
        return html;
    }

    function bindRemove(button) {
        button.addEventListener('click', function () {
            var rows = container.querySelectorAll('.activity-row');
            if (rows.length === 1) {
                var select = rows[0].querySelector('select');
                if (select) select.value = '';
                rows[0].querySelectorAll('input').forEach(function (input) {
                    input.value = '';
                });
                return;
            }
            button.closest('.activity-row').remove();
        });
    }

    container.querySelectorAll('.remove-activity-row').forEach(bindRemove);

    addButton.addEventListener('click', function () {
        var index = nextIndex();
        var row = document.createElement('div');
        row.className = 'row activity-row align-items-end mb-3';
        row.innerHTML =
            '<div class="col-md-6">' +
                '<label class="form-label">Activity <span class="text-danger">*</span></label>' +
                '<select name="activities[' + index + '][activity_id]" class="form-select" required>' + optionMarkup('') + '</select>' +
            '</div>' +
            '<div class="col-md-2">' +
                '<label class="form-label">Frequency per month <span class="text-danger">*</span></label>' +
                '<input type="number" name="activities[' + index + '][frequency_per_month]" min="0" step="1" class="form-control" placeholder="0" required>' +
            '</div>' +
            '<div class="col-md-2">' +
                '<label class="form-label">Distance (m) <span class="text-danger">*</span></label>' +
                '<input type="number" name="activities[' + index + '][distance_metres]" min="0" step="1" class="form-control" placeholder="0" required>' +
            '</div>' +
            '<div class="col-md-2">' +
                '<button type="button" class="btn btn-outline-danger w-100 remove-activity-row"><i class="bx bx-trash me-1"></i>Remove</button>' +
            '</div>';
        container.appendChild(row);
        bindRemove(row.querySelector('.remove-activity-row'));
    });
});
</script>
@endpush
