@extends('layouts.main')

@section('title', 'Create Activity')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => route('cmcs.management.index'), 'icon' => 'bx bx-grid-alt'],
            ['label' => 'Activities', 'url' => route('cmcs.activities.index'), 'icon' => 'bx bx-task'],
            ['label' => 'Create Activity', 'url' => '#', 'icon' => 'bx bx-plus']
        ]" />
        <h6 class="mb-0 text-uppercase">CREATE ACTIVITY</h6>
        <hr />
        <div class="card">
            <div class="card-body">
                @include('cmcs.activities.form')
            </div>
        </div>
    </div>
</div>
@endsection
