@extends('layouts.main')

@section('title', 'POS Sales List')

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Sales Management', 'url' => route('sales.index'), 'icon' => 'bx bx-shopping-bag'],
            ['label' => 'POS Sales List', 'url' => '#', 'icon' => 'bx bx-list-ul']
        ]" />

        <div class="row mb-4">
            <div class="col-xl-3 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 border-primary">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">Total Sales</p>
                                <h4 class="my-1 text-primary" id="posTotalSales">…</h4>
                                <p class="mb-0 font-13">
                                    <span class="text-primary"><i class="bx bx-receipt align-middle"></i> All POS sales</span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle bg-gradient-primary text-white ms-auto">
                                <i class="bx bx-receipt"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 border-success">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">Total Amount</p>
                                <h4 class="my-1 text-success" id="posTotalAmount">…</h4>
                                <p class="mb-0 font-13">
                                    <span class="text-success"><i class="bx bx-dollar align-middle"></i> Total revenue</span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle bg-gradient-success text-white ms-auto">
                                <i class="bx bx-dollar"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 border-info">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">Today's Sales</p>
                                <h4 class="my-1 text-info" id="posTodaySales">…</h4>
                                <p class="mb-0 font-13">
                                    <span class="text-info"><i class="bx bx-calendar align-middle"></i> <span id="posTodayAmount">…</span></span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle bg-gradient-info text-white ms-auto">
                                <i class="bx bx-calendar"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 border-warning">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">This Month</p>
                                <h4 class="my-1 text-warning" id="posThisMonthSales">…</h4>
                                <p class="mb-0 font-13">
                                    <span class="text-warning"><i class="bx bx-trending-up align-middle"></i> <span id="posThisMonthAmount">…</span></span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle bg-gradient-warning text-white ms-auto">
                                <i class="bx bx-trending-up"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h4 class="mb-0">POS Sales List</h4>
                            <a href="{{ route('sales.pos.index') }}" class="btn btn-primary">
                                <i class="bx bx-plus me-1"></i> New POS Sale
                            </a>
                        </div>

                        <div class="row g-3 mb-3 align-items-end">
                            <div class="col-md-3">
                                <label for="start_date" class="form-label">Date From</label>
                                <input type="date" id="start_date" class="form-control">
                            </div>
                            <div class="col-md-3">
                                <label for="end_date" class="form-label">Date To</label>
                                <input type="date" id="end_date" class="form-control">
                            </div>
                            <div class="col-md-3">
                                <label for="payment_method" class="form-label">Payment Method</label>
                                <select id="payment_method" class="form-select">
                                    <option value="">All Methods</option>
                                    <option value="cash">Cash</option>
                                    <option value="card">Card</option>
                                    <option value="bank">Bank</option>
                                    <option value="mobile_money">Mobile Money</option>
                                </select>
                            </div>
                            <div class="col-md-3 d-flex gap-2">
                                <button type="button" id="apply_filters" class="btn btn-primary">
                                    <i class="bx bx-filter-alt me-1"></i> Apply
                                </button>
                                <button type="button" id="clear_filters" class="btn btn-outline-secondary">
                                    <i class="bx bx-reset me-1"></i> Clear
                                </button>
                            </div>
                        </div>

                        <div class="pos-sales-table-wrapper">
                            <table id="pos-sales-table" class="table table-striped table-bordered nowrap w-100">
                                <thead>
                                    <tr>
                                        <th>Sale #</th>
                                        <th>Customer</th>
                                        <th>Date</th>
                                        <th>Items</th>
                                        <th>Total Amount</th>
                                        <th>Payment Method</th>
                                        <th>Operator</th>
                                        <th>Expiry Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/plugins/datatable/css/dataTables.bootstrap5.min.css') }}">
<style>
    .badge {
        font-size: 0.75rem;
    }

    #pos-sales-table thead th {
        font-weight: 600;
        background-color: #f8f9fa;
        white-space: nowrap;
    }

    .pos-sales-table-wrapper {
        width: 100%;
    }

    #pos-sales-table_wrapper .dataTables_scrollHead,
    #pos-sales-table_wrapper .dataTables_scrollBody {
        border-bottom: 1px solid #dee2e6;
    }

    #pos-sales-table_wrapper .dataTables_scrollBody {
        overflow-x: auto !important;
    }

    #pos-sales-table_wrapper .dataTables_length,
    #pos-sales-table_wrapper .dataTables_filter {
        margin-bottom: 1rem;
    }

    #pos-sales-table_wrapper .dataTables_info,
    #pos-sales-table_wrapper .dataTables_paginate {
        margin-top: 1rem;
    }
</style>
@endpush

@push('scripts')
<script src="{{ asset('assets/plugins/datatable/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ asset('assets/plugins/datatable/js/dataTables.bootstrap5.min.js') }}"></script>
<script src="{{ asset('assets/plugins/sweetalert2/sweetalert2.min.js') }}"></script>

<script nonce="{{ $cspNonce ?? '' }}">
$(document).ready(function() {
    const money = (n) => 'TZS ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    fetch('{{ route("sales.pos.list-summary") }}')
        .then(r => r.ok ? r.json() : Promise.reject())
        .then(data => {
            $('#posTotalSales').text(Number(data.totalSales || 0).toLocaleString());
            $('#posTotalAmount').text(money(data.totalAmount));
            $('#posTodaySales').text(Number(data.todaySales || 0).toLocaleString());
            $('#posTodayAmount').text(money(data.todayAmount));
            $('#posThisMonthSales').text(Number(data.thisMonthSales || 0).toLocaleString());
            $('#posThisMonthAmount').text(money(data.thisMonthAmount));
        })
        .catch(() => {
            $('#posTotalSales, #posTotalAmount, #posTodaySales, #posTodayAmount, #posThisMonthSales, #posThisMonthAmount').text('—');
        });

    const table = $('#pos-sales-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: {
            url: '{{ route("sales.pos.list") }}',
            type: 'GET',
            data: function(d) {
                d.start_date = $('#start_date').val();
                d.end_date = $('#end_date').val();
                d.payment_method = $('#payment_method').val();
            }
        },
        columns: [
            { data: 'sale_number', name: 'pos_number' },
            { data: 'customer_name', name: 'customer_name' },
            { data: 'sale_date_formatted', name: 'sale_date' },
            { data: 'items_count', name: 'items_count', searchable: false, orderable: false },
            { data: 'total_amount_formatted', name: 'total_amount' },
            { data: 'payment_method_text', name: 'payment_method' },
            { data: 'operator_name', name: 'operator_name', searchable: false, orderable: false },
            { data: 'expiry_date', name: 'expiry_date', orderable: false, searchable: false },
            { data: 'actions', name: 'actions', orderable: false, searchable: false }
        ],
        order: [[2, 'desc']],
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
        searchDelay: 400,
        scrollY: '55vh',
        scrollX: true,
        scrollCollapse: true,
        deferRender: true,
        autoWidth: false,
        infoCallback: function(settings, start, end, max, total) {
            if (total > end) {
                return 'Showing ' + start + ' to ' + end;
            }
            return 'Showing ' + start + ' to ' + end + ' of ' + total + ' entries';
        },
        dom: '<"row mb-2"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>rt<"row mt-2"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>',
        language: {
            processing: '<div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>',
            search: 'Search:',
            lengthMenu: 'Show _MENU_ entries',
            info: 'Showing _START_ to _END_ of _TOTAL_ entries',
            infoEmpty: 'Showing 0 to 0 of 0 entries',
            infoFiltered: '(filtered from _MAX_ total entries)',
            emptyTable: 'No POS sales found',
            zeroRecords: 'No matching POS sales found',
            paginate: {
                first: 'First',
                last: 'Last',
                next: 'Next',
                previous: 'Previous'
            }
        }
    });

    $('#apply_filters').on('click', function() {
        table.ajax.reload();
    });

    $('#clear_filters').on('click', function() {
        $('#start_date').val('');
        $('#end_date').val('');
        $('#payment_method').val('');
        table.ajax.reload();
    });

    window.deletePosSale = function(encodedId) {
        Swal.fire({
            title: 'Are you sure?',
            text: "You won't be able to revert this!",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Yes, delete it!'
        }).then((result) => {
            if (!result.isConfirmed) {
                return;
            }

            $.ajax({
                url: '/sales/pos/' + encodedId + '/void',
                type: 'DELETE',
                data: {
                    _token: '{{ csrf_token() }}'
                },
                success: function(response) {
                    if (response.success) {
                        Swal.fire('Deleted!', response.message, 'success');
                        table.ajax.reload(null, false);
                    } else {
                        Swal.fire('Error!', response.message || response.error || 'Failed to delete POS sale.', 'error');
                    }
                },
                error: function(xhr) {
                    const message = xhr.responseJSON?.message || xhr.responseJSON?.error || 'An error occurred while deleting the POS sale.';
                    Swal.fire('Error!', message, 'error');
                }
            });
        });
    };
});
</script>
@endpush
