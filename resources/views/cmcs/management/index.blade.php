@extends('layouts.main')

@section('title', 'CMCS - Management')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'CMCS - Management', 'url' => '#', 'icon' => 'bx bx-grid-alt']
        ]" />
        <h6 class="mb-0 text-uppercase">CMCS - MANAGEMENT</h6>
        <hr />

        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6 col-lg-4 mb-4">
                                <div class="card border-primary h-100">
                                    <div class="card-body text-center">
                                        <div class="mb-3">
                                            <i class="bx bx-task fs-1 text-primary"></i>
                                        </div>
                                        <h5 class="card-title">Activities</h5>
                                        <p class="card-text">Plan and track CMCS activities.</p>
                                        <a href="{{ route('cmcs.activities.index') }}" class="btn btn-primary">
                                            <i class="bx bx-list-ul me-1"></i> Manage Activities
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 col-lg-4 mb-4">
                                <div class="card border-success h-100">
                                    <div class="card-body text-center">
                                        <div class="mb-3">
                                            <i class="bx bx-map fs-1 text-success"></i>
                                        </div>
                                        <h5 class="card-title">Locations</h5>
                                        <p class="card-text">Assign activities with a monthly frequency and distance.</p>
                                        <a href="{{ route('cmcs.locations.index') }}" class="btn btn-success">
                                            <i class="bx bx-map me-1"></i> Manage Locations
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 col-lg-4 mb-4">
                                <div class="card border-warning h-100">
                                    <div class="card-body text-center">
                                        <div class="mb-3">
                                            <i class="bx bx-calendar fs-1 text-warning"></i>
                                        </div>
                                        <h5 class="card-title">Activity TimeTable per Location</h5>
                                        <p class="card-text">Select a location and set the dates each activity will be performed.</p>
                                        <a href="{{ route('cmcs.timetable.index') }}" class="btn btn-warning">
                                            <i class="bx bx-calendar me-1"></i> Open TimeTable
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 col-lg-4 mb-4">
                                <div class="card border-secondary h-100">
                                    <div class="card-body text-center">
                                        <div class="mb-3">
                                            <i class="bx bx-receipt fs-1 text-secondary"></i>
                                        </div>
                                        <h5 class="card-title">Monthly Activity per Location Report</h5>
                                        <p class="card-text">Select a month and year to see each location’s activities, reported frequency, unit price, and totals.</p>
                                        <a href="{{ route('cmcs.monthly-report.index') }}" class="btn btn-secondary">
                                            <i class="bx bx-receipt me-1"></i> View Report
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 col-lg-4 mb-4">
                                <div class="card border-dark h-100">
                                    <div class="card-body text-center">
                                        <div class="mb-3">
                                            <i class="bx bx-grid-alt fs-1 text-dark"></i>
                                        </div>
                                        <h5 class="card-title">All Locations Activity Days</h5>
                                        <p class="card-text">Select a month and year to see every location, its activities, and the days reported or not reported.</p>
                                        <a href="{{ route('cmcs.monthly-report.days') }}" class="btn btn-dark">
                                            <i class="bx bx-grid-alt me-1"></i> View Days
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 col-lg-4 mb-4">
                                <div class="card border-info h-100">
                                    <div class="card-body text-center">
                                        <div class="mb-3">
                                            <i class="bx bx-bar-chart-alt-2 fs-1 text-info"></i>
                                        </div>
                                        <h5 class="card-title">Activity Reporting</h5>
                                        <p class="card-text">Choose a month, location, and activity, then report the planned dates that were performed.</p>
                                        <a href="{{ route('cmcs.reporting.index') }}" class="btn btn-info">
                                            <i class="bx bx-bar-chart-alt-2 me-1"></i> View Reports
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
