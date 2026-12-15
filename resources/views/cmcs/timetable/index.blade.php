@extends('layouts.main')

@section('title', 'Activity TimeTable per Location')

@section('content')
@php
    $locationValue = old('location_id', $selectedLocationId);
@endphp
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'Activity TimeTable per Location', 'url' => '#', 'icon' => 'bx bx-calendar']
        ]" />
        <h6 class="mb-0 text-uppercase">ACTIVITY TIMETABLE PER LOCATION</h6>
        <hr />

        @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bx bx-check-circle me-2"></i>
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        @endif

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

        <div class="card">
            <div class="card-body">
                <form id="timetable-form" action="{{ route('cmcs.timetable.store') }}" method="POST">
                    @csrf
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="location_id">Location <span class="text-danger">*</span></label>
                            <select name="location_id" id="location_id" class="form-select @error('location_id') is-invalid @enderror" required>
                                <option value="">Select location</option>
                                @foreach($locations as $location)
                                <option value="{{ $location->id }}" @selected((string) $locationValue === (string) $location->id)>
                                    {{ $location->name }}
                                </option>
                                @endforeach
                            </select>
                            @error('location_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>

                    <p class="text-muted small">Activities come from the selected location. Add a date for each time the activity will be performed. A frequency of 3 means up to 3 dates, because that activity is performed 3 times in the month.</p>

                    <div id="timetable-status" class="alert alert-light border d-none"></div>
                    <div id="activity-schedules"></div>

                    <div class="mt-3">
                        <button type="submit" class="btn btn-warning px-5" id="save-timetable" disabled>
                            <i class="bx bx-save me-1"></i>Save TimeTable
                        </button>
                        <a href="{{ route('cmcs.management.index') }}" class="btn btn-secondary px-5 ms-2">
                            <i class="bx bx-x me-1"></i>Cancel
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

@php
    $timetableConfig = [
        'activitiesUrl' => route('cmcs.timetable.activities'),
        'oldSchedules' => old('schedules', []),
    ];
@endphp
<script type="application/json" id="timetable-config">@json($timetableConfig)</script>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('DOMContentLoaded', function () {
    var config = JSON.parse(document.getElementById('timetable-config').textContent || '{}');
    var locationSelect = document.getElementById('location_id');
    var container = document.getElementById('activity-schedules');
    var status = document.getElementById('timetable-status');
    var saveButton = document.getElementById('save-timetable');
    var requestToken = 0;

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function setStatus(message, kind) {
        status.className = 'alert border';
        status.classList.add(kind === 'danger' ? 'alert-danger' : 'alert-light');
        status.textContent = message;
    }

    function oldDatesFor(activityId) {
        var schedules = config.oldSchedules || [];
        for (var i = 0; i < schedules.length; i++) {
            if (String(schedules[i].activity_id) === String(activityId)) {
                return schedules[i].dates || [];
            }
        }
        return null;
    }

    function dateCount(block) {
        return block.querySelectorAll('.date-row').length;
    }

    function refreshLimit(block) {
        var frequency = parseInt(block.getAttribute('data-frequency'), 10) || 0;
        var count = dateCount(block);
        var addButton = block.querySelector('.add-date');
        var counter = block.querySelector('.date-count');
        counter.textContent = count + ' of ' + frequency;
        addButton.disabled = count >= frequency;
    }

    function bindRemove(button) {
        button.addEventListener('click', function () {
            var block = button.closest('.activity-block');
            button.closest('.date-row').remove();
            refreshLimit(block);
        });
    }

    function addDateRow(block, value) {
        var frequency = parseInt(block.getAttribute('data-frequency'), 10) || 0;
        if (dateCount(block) >= frequency) {
            refreshLimit(block);
            return;
        }

        var index = block.getAttribute('data-index');
        var row = document.createElement('div');
        row.className = 'row date-row align-items-end mb-2';
        row.innerHTML =
            '<div class="col-md-4">' +
                '<label class="form-label">Date <span class="text-danger">*</span></label>' +
                '<input type="date" name="schedules[' + index + '][dates][]" class="form-control" value="' + escapeHtml(value || '') + '" required>' +
            '</div>' +
            '<div class="col-md-2">' +
                '<button type="button" class="btn btn-outline-danger w-100 remove-date"><i class="bx bx-trash me-1"></i>Remove</button>' +
            '</div>';
        block.querySelector('.date-rows').appendChild(row);
        bindRemove(row.querySelector('.remove-date'));
        refreshLimit(block);
    }

    function renderActivities(activities) {
        container.innerHTML = '';
        if (!activities.length) {
            setStatus('This location has no assigned activities.', 'light');
            saveButton.disabled = true;
            return;
        }

        status.className = 'alert alert-light border d-none';
        activities.forEach(function (activity, index) {
            var saved = oldDatesFor(activity.id);
            var dates = saved === null ? (activity.dates || []) : saved;
            var block = document.createElement('div');
            block.className = 'activity-block border rounded p-3 mb-3';
            block.setAttribute('data-frequency', activity.frequency_per_month);
            block.setAttribute('data-index', index);
            block.innerHTML =
                '<input type="hidden" name="schedules[' + index + '][activity_id]" value="' + activity.id + '">' +
                '<div class="d-flex flex-wrap align-items-start justify-content-between gap-2">' +
                    '<div>' +
                        '<h6 class="mb-1">' + escapeHtml(activity.code) + ' — ' + escapeHtml(activity.description) + '</h6>' +
                        '<div class="text-muted small">Frequency ' + activity.frequency_per_month + ' per month. Dates added: <span class="date-count">0 of ' + activity.frequency_per_month + '</span>.</div>' +
                    '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-warning add-date"><i class="bx bx-plus me-1"></i>Add date</button>' +
                '</div>' +
                '<div class="date-rows mt-3"></div>';
            container.appendChild(block);
            block.querySelector('.add-date').addEventListener('click', function () {
                addDateRow(block, '');
            });
            dates.forEach(function (date) {
                addDateRow(block, date);
            });
            refreshLimit(block);
        });
        config.oldSchedules = [];
        saveButton.disabled = false;
    }

    function loadActivities() {
        var locationId = locationSelect.value;
        container.innerHTML = '';
        saveButton.disabled = true;

        if (!locationId) {
            setStatus('Select a location to load its activities.', 'light');
            return;
        }

        var token = ++requestToken;
        setStatus('Loading activities…', 'light');

        var url = config.activitiesUrl + '?location_id=' + encodeURIComponent(locationId);
        fetch(url, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Could not load activities.');
            }
            return response.json();
        }).then(function (payload) {
            if (token !== requestToken) {
                return;
            }
            renderActivities(payload.activities || []);
        }).catch(function () {
            if (token !== requestToken) {
                return;
            }
            setStatus('Could not load activities for this location.', 'danger');
        });
    }

    locationSelect.addEventListener('change', loadActivities);
    loadActivities();
});
</script>
@endpush
