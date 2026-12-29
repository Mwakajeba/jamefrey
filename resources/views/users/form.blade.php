@extends('layouts.main')

@section('title', isset($user) ? 'Edit User' : 'Create User')

@section('content')
@php
    $isEdit = isset($user);
    $securityConfig = \App\Services\SystemSettingService::getSecurityConfig();
    $minLength = $securityConfig['password_min_length'] ?? 8;
    $requirements = ["Minimum {$minLength} characters"];
    if ($securityConfig['password_require_uppercase'] ?? true) {
        $requirements[] = 'At least one uppercase letter';
    }
    if ($securityConfig['password_require_numbers'] ?? true) {
        $requirements[] = 'At least one number';
    }
    if ($securityConfig['password_require_special'] ?? true) {
        $requirements[] = 'At least one special character';
    }
@endphp
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'User Management', 'url' => route('users.index'), 'icon' => 'bx bx-user'],
            ['label' => $isEdit ? 'Edit User' : 'Create User', 'url' => '#', 'icon' => $isEdit ? 'bx bx-edit' : 'bx bx-plus']
        ]" />
        <h6 class="mb-0 text-uppercase">{{ $isEdit ? 'EDIT USER' : 'CREATE NEW USER' }}</h6>
        <hr/>
        <div class="card">
            <div class="card-body">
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

                <form action="{{ $isEdit ? route('users.update', $user) : route('users.store') }}" method="POST" id="userForm">
                    @csrf
                    @if($isEdit) @method('PUT') @endif

                    <div class="row">
                        <div class="col-12">
                            <div class="card radius-10 mb-4">
                                <div class="card-header bg-primary text-white">
                                    <h5 class="mb-0"><i class="bx bx-info-circle me-2"></i>Basic Information</h5>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="name">Full Name <span class="text-danger">*</span></label>
                                            <input type="text" name="name" id="name" class="form-control @error('name') is-invalid @enderror"
                                                value="{{ old('name', $user->name ?? '') }}" placeholder="Enter full name" required>
                                            @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="phone">Phone Number <span class="text-danger">*</span></label>
                                            <input type="text" name="phone" id="phone" class="form-control @error('phone') is-invalid @enderror"
                                                value="{{ old('phone', $user->phone ?? '') }}" placeholder="255XXXXXXXXX" required>
                                            <div class="form-text">Format: 255XXXXXXXXX (Tanzania)</div>
                                            @error('phone') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="email">Email Address</label>
                                            <input type="email" name="email" id="email" class="form-control @error('email') is-invalid @enderror"
                                                value="{{ old('email', $user->email ?? '') }}" placeholder="Enter email address">
                                            @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="status">Status <span class="text-danger">*</span></label>
                                            <select name="status" id="status" class="form-control @error('status') is-invalid @enderror" required>
                                                <option value="active" {{ old('status', $user->status ?? 'active') == 'active' ? 'selected' : '' }}>Active</option>
                                                <option value="inactive" {{ old('status', $user->status ?? 'active') == 'inactive' ? 'selected' : '' }}>Inactive</option>
                                            </select>
                                            @error('status') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="card radius-10 mb-4">
                                <div class="card-header bg-warning text-dark">
                                    <h5 class="mb-0"><i class="bx bx-lock-alt me-2"></i>Account Access</h5>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="role_id">Role <span class="text-danger">*</span></label>
                                            <select name="role_id" id="role_id" class="form-control @error('role_id') is-invalid @enderror" required>
                                                <option value="">Select Role</option>
                                                @foreach($roles as $role)
                                                    <option value="{{ $role->id }}"
                                                        {{ old('role_id', $isEdit ? ($user->roles->first()->id ?? '') : '') == $role->id ? 'selected' : '' }}>
                                                        {{ ucfirst($role->name) }}
                                                    </option>
                                                @endforeach
                                            </select>
                                            @error('role_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="password">
                                                Password
                                                @if(! $isEdit)<span class="text-danger">*</span>@else<span class="text-muted">(Optional)</span>@endif
                                            </label>
                                            <div class="input-group">
                                                <input type="password" name="password" id="password" class="form-control @error('password') is-invalid @enderror"
                                                    placeholder="{{ $isEdit ? 'Leave blank to keep current password' : 'Enter password' }}"
                                                    {{ ! $isEdit ? 'required' : '' }}>
                                                <button class="btn btn-outline-secondary" type="button" id="togglePassword">
                                                    <i class="bx bx-show"></i>
                                                </button>
                                            </div>
                                            @error('password') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                                            <x-password-strength-meter input-id="password" />
                                            <div class="form-text">
                                                @if($isEdit)
                                                    Leave blank to keep current password. If filled, password will be updated.
                                                @endif
                                                Password requirements: {{ implode(', ', $requirements) }}
                                            </div>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label" for="password_confirmation">
                                                Confirm Password
                                                @if(! $isEdit)<span class="text-danger">*</span>@else<span class="text-muted">(Required if changing password)</span>@endif
                                            </label>
                                            <div class="input-group">
                                                <input type="password" name="password_confirmation" id="password_confirmation" class="form-control"
                                                    placeholder="Confirm password" {{ ! $isEdit ? 'required' : '' }}>
                                                <button class="btn btn-outline-secondary" type="button" id="toggleConfirmPassword">
                                                    <i class="bx bx-show"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    @if($isEdit && isset($employee))
                    <div class="alert alert-warning">
                        <h6 class="alert-heading"><i class="bx bx-info-circle me-1"></i>Current User Information</h6>
                        <div class="row">
                            <div class="col-md-6">
                                <p class="mb-1"><strong>User ID:</strong> {{ $user->id }}</p>
                                <p class="mb-1"><strong>Employee Number:</strong> {{ $employee->employee_number }}</p>
                                <p class="mb-1"><strong>Created:</strong> {{ $user->created_at->format('M d, Y H:i') }}</p>
                                <p class="mb-1"><strong>Last Updated:</strong> {{ $user->updated_at->format('M d, Y H:i') }}</p>
                            </div>
                            <div class="col-md-6">
                                <p class="mb-1"><strong>Current Branch:</strong> {{ $employee->branch->name ?? 'N/A' }}</p>
                                <p class="mb-1"><strong>Current Role:</strong>
                                    @if($user->roles->first())
                                        <span class="badge bg-primary me-1">{{ ucfirst($user->roles->first()->name) }}</span>
                                    @else
                                        <span class="text-muted">No role assigned</span>
                                    @endif
                                </p>
                                <p class="mb-1"><strong>Status:</strong>
                                    @if($user->status === 'active')
                                        <span class="badge bg-success">Active</span>
                                    @elseif($user->status === 'inactive')
                                        <span class="badge bg-warning">Inactive</span>
                                    @else
                                        <span class="badge bg-danger">Suspended</span>
                                    @endif
                                </p>
                            </div>
                        </div>
                    </div>
                    @endif

                    <hr class="my-4">

                    <div class="d-flex justify-content-between">
                        <a href="{{ route('users.index') }}" class="btn btn-secondary">
                            <i class="bx bx-arrow-back me-1"></i> Back to Users
                        </a>
                        <button type="submit" class="btn btn-primary">
                            <i class="bx bx-save me-1"></i> {{ $isEdit ? 'Update User' : 'Create User' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
function bindPasswordToggle(toggleId, inputId) {
    const toggle = document.getElementById(toggleId);
    const passwordInput = document.getElementById(inputId);

    if (!toggle || !passwordInput) {
        return;
    }

    toggle.addEventListener('click', function() {
        const icon = this.querySelector('i');

        if (passwordInput.type === 'password') {
            passwordInput.type = 'text';
            icon.classList.remove('bx-show');
            icon.classList.add('bx-hide');
        } else {
            passwordInput.type = 'password';
            icon.classList.remove('bx-hide');
            icon.classList.add('bx-show');
        }
    });
}

bindPasswordToggle('togglePassword', 'password');
bindPasswordToggle('toggleConfirmPassword', 'password_confirmation');

const passwordField = document.getElementById('password');
if (passwordField) passwordField.addEventListener('input', function() {
    const confirmField = document.getElementById('password_confirmation');
    if (!confirmField) {
        return;
    }

    if (this.value) {
        confirmField.setAttribute('required', 'required');
    } else if ({{ $isEdit ? 'true' : 'false' }}) {
        confirmField.removeAttribute('required');
        confirmField.value = '';
    }
});

const userForm = document.getElementById('userForm');
if (userForm) userForm.addEventListener('submit', function(e) {
    const password = document.getElementById('password').value;
    const confirmPassword = document.getElementById('password_confirmation').value;
    const role = document.getElementById('role_id').value;
    const isEditMode = {{ $isEdit ? 'true' : 'false' }};

    if (!role) {
        e.preventDefault();
        alert('Please select a role!');
        return false;
    }

    if (!isEditMode && !password) {
        e.preventDefault();
        alert('Password is required for new users!');
        return false;
    }

    if (password) {
        if (!confirmPassword) {
            e.preventDefault();
            alert('Please confirm the password!');
            return false;
        }

        if (password !== confirmPassword) {
            e.preventDefault();
            alert('Passwords do not match!');
            return false;
        }
    } else {
        document.getElementById('password_confirmation').value = '';
    }
});
</script>
@endpush
