@extends('layouts.main')

@section('title', 'Edit Location')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'Locations', 'url' => route('cmcs.locations.index'), 'icon' => 'bx bx-map'],
            ['label' => 'Edit Location', 'url' => '#', 'icon' => 'bx bx-edit']
        ]" />
        <h6 class="mb-0 text-uppercase">EDIT LOCATION</h6>
        <hr />
        <div class="card">
            <div class="card-body">
                @include('cmcs.locations.form')
            </div>
        </div>
    </div>
</div>
@endsection
