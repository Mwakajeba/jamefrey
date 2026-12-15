@extends('layouts.main')

@section('title', 'Create Location')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'Locations', 'url' => route('cmcs.locations.index'), 'icon' => 'bx bx-map'],
            ['label' => 'Create Location', 'url' => '#', 'icon' => 'bx bx-plus']
        ]" />
        <h6 class="mb-0 text-uppercase">CREATE LOCATION</h6>
        <hr />
        <div class="card">
            <div class="card-body">
                @include('cmcs.locations.form')
            </div>
        </div>
    </div>
</div>
@endsection
