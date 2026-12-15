@extends('layouts.main')

@section('title', $title)

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => $title, 'url' => '#', 'icon' => $icon]
        ]" />

        <div class="d-flex align-items-center justify-content-between mb-4">
            <div>
                <h6 class="mb-0 text-uppercase">{{ $title }}</h6>
                <p class="mb-0 text-muted">{{ $description }}</p>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="text-center py-5">
                    <i class="{{ $icon }} fs-1 text-muted"></i>
                    <h5 class="mt-3 mb-1">No {{ strtolower($title) }} yet</h5>
                    <p class="text-muted mb-0">Records for this section will appear here.</p>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
