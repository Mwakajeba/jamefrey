@extends('layouts.main')

@section('title', 'Double Entries - ' . $account_name)

@push('styles')
<style>
    .widgets-icons-2 {
        width: 56px;
        height: 56px;
        display: flex;
        align-items: center;
        justify-content: center;
        background-color: #ededed;
        font-size: 27px;
    }
    
    .bg-gradient-primary {
        background: linear-gradient(45deg, #0d6efd, #0a58ca) !important;
    }
    
    .bg-gradient-success {
        background: linear-gradient(45deg, #198754, #146c43) !important;
    }
    
    .bg-gradient-danger {
        background: linear-gradient(45deg, #dc3545, #bb2d3b) !important;
    }
    
    .bg-gradient-info {
        background: linear-gradient(45deg, #0dcaf0, #0aa2c0) !important;
    }
    
    .card {
        transition: transform 0.2s ease-in-out, box-shadow 0.2s ease-in-out;
    }
    
    .card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
    }
    
    .radius-10 {
        border-radius: 10px;
    }
    
    .border-start {
        border-left-width: 3px !important;
    }
</style>
@endpush

@section('content')
<div class="page-wrapper">
    <div class="page-content">
        <!-- Breadcrumb -->
        <x-breadcrumbs-with-icons :links="[
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'bx bx-home'],
            ['label' => 'Double Entries - ' . $account_name, 'url' => '#', 'icon' => 'bx bx-list-ul']
        ]" />

        <!-- Page Header -->
        <div class="row">
            <div class="col-12">
                <div class="card border-top border-0 border-4 border-primary">
                    <div class="card-body p-4">
                        <div class="row align-items-center">
                            <div class="col-md-8">
                                <div class="card-title d-flex align-items-center">
                                    <div><i class="bx bx-book-open me-1 font-22 text-primary"></i></div>
                                    <h5 class="mb-0 text-primary">Double Entries</h5>
                                </div>
                                <p class="mb-0 text-muted">All transactions for {{ $account_name }}</p>
                            </div>
                            <div class="col-md-4 text-end">
                                <div class="d-flex gap-2 justify-content-end">
                                    <button onclick="exportDoubleEntries()" class="btn btn-outline-success" id="exportBtn">
                                        <i class="bx bx-download me-1"></i> Export CSV
                                    </button>
                                    <button onclick="printDoubleEntries()" class="btn btn-outline-info" id="printBtn">
                                        <i class="bx bx-printer me-1"></i> Print
                                    </button>
                                    <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary">
                                        <i class="bx bx-arrow-back me-1"></i> Back to Dashboard
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Account Information -->
        <div class="row">
            <div class="col-12">
                <div class="card radius-10 border-0 shadow-sm">
                    <div class="card-header bg-transparent border-0">
                        <h6 class="mb-0"><i class="bx bx-info-circle me-2"></i>Account Information</h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-3">
                                <div class="info-item">
                                    <label class="form-label fw-bold">Account Name</label>
                                    <p class="form-control-plaintext">{{ $account_name }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="info-item">
                                    <label class="form-label fw-bold">Account Code</label>
                                    <p class="form-control-plaintext">{{ $chartAccount->account_code ?? 'N/A' }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="info-item">
                                    <label class="form-label fw-bold">Account Class</label>
                                    <p class="form-control-plaintext">{{ $chartAccount->accountClassGroup->accountClass->name ?? 'N/A' }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="info-item">
                                    <label class="form-label fw-bold">Account Group</label>
                                    <p class="form-control-plaintext">{{ $chartAccount->accountClassGroup->name ?? 'N/A' }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Summary Cards -->
        <div class="row">
            <div class="col-xl-4 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 border-success">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">Total Debit</p>
                                <h4 class="my-1 text-success">{{ number_format($totalDebit, 2) }}</h4>
                                <p class="mb-0 font-13">
                                    <span class="text-success"><i class="bx bx-trending-up align-middle"></i> All debits</span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle bg-gradient-success text-white ms-auto">
                                <i class="bx bx-trending-up"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 border-danger">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">Total Credit</p>
                                <h4 class="my-1 text-danger">{{ number_format($totalCredit, 2) }}</h4>
                                <p class="mb-0 font-13">
                                    <span class="text-danger"><i class="bx bx-trending-down align-middle"></i> All credits</span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle bg-gradient-danger text-white ms-auto">
                                <i class="bx bx-trending-down"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="card radius-10 border-start border-0 border-3 {{ $balance >= 0 ? 'border-success' : 'border-danger' }}">
                    <div class="card-body">
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1">
                                <p class="mb-0 text-secondary">Balance</p>
                                <h4 class="my-1 {{ $balance >= 0 ? 'text-success' : 'text-danger' }}">
                                    {{ number_format($balance, 2) }}
                                </h4>
                                <p class="mb-0 font-13">
                                    <span class="{{ $balance >= 0 ? 'text-success' : 'text-danger' }}"><i class="bx bx-balance align-middle"></i> Account balance</span>
                                </p>
                            </div>
                            <div class="widgets-icons-2 rounded-circle {{ $balance >= 0 ? 'bg-gradient-success' : 'bg-gradient-danger' }} text-white ms-auto">
                                <i class="bx bx-balance"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>



        <!-- Transactions Table -->
        <div class="row">
            <div class="col-12">
                <div class="card radius-10 border-0 shadow-sm">
                    <div class="card-header bg-transparent border-0">
                        <h6 class="mb-0"><i class="bx bx-list-ul me-2"></i>Transaction History</h6>
                    </div>
                    <div class="card-body">
                        <!-- Help Information -->
                        <div class="alert alert-info mb-3">
                            <div class="d-flex align-items-center">
                                <i class="bx bx-info-circle me-2"></i>
                                <div>
                                    <strong>Tip:</strong> Click on any <strong class="text-success">Debit</strong> or <strong class="text-danger">Credit</strong> amount to view the complete double entry details for that transaction.
                                </div>
                            </div>
                        </div>
                        
                        <!-- Loading Overlay -->
                        <div id="tableLoadingOverlay" class="position-relative">
                        <div class="table-responsive">
                                <table id="doubleEntriesTable" class="table table-bordered table-striped nowrap w-100">
                                <thead class="table-light">
                                    <tr>
                                        <th>Date</th>
                                        <th>Reference</th>
                                        <th>Description</th>
                                        <th>Type</th>
                                        <th class="text-end">Debit</th>
                                        <th class="text-end">Credit</th>
                                        <th class="text-end">Running Balance</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {{-- Loaded via DataTables Ajax --}}
                                </tbody>
                            </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Balance Summary -->
        <div class="row">
            <div class="col-12">
                <div class="card radius-10 border-0 shadow-sm">
                    <div class="card-header bg-transparent border-0">
                        <h6 class="mb-0"><i class="bx bx-calculator me-2"></i>Account Balance Summary</h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-4">
                                <div class="alert alert-info mb-0">
                                    <div class="d-flex align-items-center">
                                        <i class="bx bx-trending-up me-2"></i>
                                        <div>
                                            <strong>Total Debits:</strong> {{ number_format($totalDebit, 2) }}
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="alert alert-warning mb-0">
                                    <div class="d-flex align-items-center">
                                        <i class="bx bx-trending-down me-2"></i>
                                        <div>
                                            <strong>Total Credits:</strong> {{ number_format($totalCredit, 2) }}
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
</div>
@endsection

@push('styles')
<style>
.info-item {
    margin-bottom: 1rem;
}

.info-item label {
    font-size: 0.875rem;
    color: #6c757d;
    margin-bottom: 0.25rem;
}

.info-item p {
    font-size: 1rem;
    color: #212529;
    margin-bottom: 0;
}

/* Custom DataTables styling */
.dataTables_processing {
    background: rgba(255, 255, 255, 0.9);
    border: 1px solid #ddd;
    border-radius: 8px;
    padding: 20px;
    font-size: 16px;
    z-index: 9999;
}

.dataTables_length label,
.dataTables_filter label {
    font-weight: 500;
    margin-bottom: 0;
}

.dataTables_filter input {
    border-radius: 6px;
    border: 1px solid #ddd;
    padding: 8px 12px;
    margin-left: 8px;
}

.table-responsive .table {
    margin-bottom: 0;
}

/* Custom styling for transaction amounts */
.text-success {
    color: #28a745 !important;
}

.text-danger {
    color: #dc3545 !important;
}

/* Badge styling */
.badge {
    font-size: 0.75em;
    padding: 0.375rem 0.75rem;
}

/* Loading overlay styles */
#tableLoadingOverlay {
    position: relative;
}

.loading-overlay {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: rgba(255, 255, 255, 0.8);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 1000;
    border-radius: 8px;
}

.loading-spinner {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
}

.spinner-border-custom {
    width: 3rem;
    height: 3rem;
    border: 0.3em solid #007bff;
    border-right-color: transparent;
    border-radius: 50%;
    animation: spinner-border 0.75s linear infinite;
}

@keyframes spinner-border {
    to { transform: rotate(360deg); }
}

/* Button loading states */
.btn-loading {
    position: relative;
    pointer-events: none;
}

.btn-loading::after {
    content: "";
    position: absolute;
    width: 16px;
    height: 16px;
    top: 50%;
    left: 50%;
    margin-left: -8px;
    margin-top: -8px;
    border: 2px solid transparent;
    border-top-color: #ffffff;
    border-radius: 50%;
    animation: spinner-border 0.75s linear infinite;
}

/* Search highlight */
.highlight {
    background-color: #fff3cd;
    padding: 2px 4px;
    border-radius: 3px;
}
</style>
@endpush

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
$(document).ready(function() {
    const dataUrl = @json(route('accounting.transactions.doubleEntries.data', $accountEncodedId));

    window.doubleEntriesTable = $('#doubleEntriesTable').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
        order: [[0, 'desc']],
        ajax: {
            url: dataUrl,
            type: 'GET',
            error: function() {
                Swal.fire({
                    title: 'Error!',
                    text: 'Failed to load transactions. Please refresh the page.',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            }
        },
        columns: [
            { data: 'formatted_date', name: 'formatted_date', orderable: true, searchable: true },
            { data: 'reference_html', name: 'reference_html', orderable: false, searchable: true },
            { data: 'description_limited', name: 'description_limited', orderable: true, searchable: true },
            { data: 'type_badge', name: 'type_badge', orderable: true, searchable: true },
            { data: 'debit_html', name: 'debit_html', className: 'text-end', orderable: true, searchable: false },
            { data: 'credit_html', name: 'credit_html', className: 'text-end', orderable: true, searchable: false },
            { data: 'running_balance_html', name: 'running_balance_html', className: 'text-end', orderable: true, searchable: false }
        ],
        columnDefs: [
            { targets: [0, 1, 2], responsivePriority: 1 }
        ],
        dom: '<"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>' +
             '<"row"<"col-sm-12"tr>>' +
             '<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>',
        language: {
                search: "",
                searchPlaceholder: "Search transactions...",
            lengthMenu: "Show _MENU_ transactions per page",
            info: "Showing _START_ to _END_ of _TOTAL_ transactions",
                infoEmpty: "Showing 0 to 0 of 0 transactions",
                infoFiltered: "(filtered from _MAX_ total transactions)",
                emptyTable: "No transactions found for this account",
                zeroRecords: "No matching transactions found",
                processing: '<div class="loading-spinner"><div class="spinner-border-custom"></div><div>Loading transactions...</div></div>',
            paginate: {
                first: "First",
                last: "Last",
                next: "Next",
                previous: "Previous"
            }
        },
        drawCallback: function() {
                $('[data-bs-toggle="tooltip"]').tooltip();
                $('#tableLoadingOverlay .loading-overlay').remove();
            }
        });

    window.refreshTable = function() {
        window.doubleEntriesTable.ajax.reload(null, false);
    };
});

function escapeCsv(value) {
    const text = (value ?? '').toString().trim();
    if (text === '' || text === '-') {
        return '';
    }
    if (text.includes(',') || text.includes('"') || text.includes('\n')) {
        return '"' + text.replace(/"/g, '""') + '"';
    }
    return text;
}

function fetchAllDoubleEntries(callback) {
    const table = window.doubleEntriesTable;
    const params = table.ajax.params();
    params.start = 0;
    params.length = -1;

    $.ajax({
        url: table.ajax.url(),
        type: 'GET',
        data: params,
        success: callback,
        error: function() {
            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: 'Failed to load all transactions.'
            });
        }
    });
}

function exportDoubleEntries() {
    const btn = document.getElementById('exportBtn');
    const originalText = btn.innerHTML;
    
    btn.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i> Exporting...';
    btn.disabled = true;
    
    fetchAllDoubleEntries(function(json) {
        let csv = 'Date,Reference,Description,Type,Debit,Credit,Running Balance\n';
        (json.data || []).forEach(function(row) {
            csv += [
                escapeCsv($('<div>').html(row.formatted_date).text()),
                escapeCsv($('<div>').html(row.reference_html).text()),
                escapeCsv($('<div>').html(row.description_limited).text()),
                escapeCsv($('<div>').html(row.type_badge).text()),
                escapeCsv($('<div>').html(row.debit_html).text()),
                escapeCsv($('<div>').html(row.credit_html).text()),
                escapeCsv($('<div>').html(row.running_balance_html).text())
            ].join(',') + '\n';
        });

        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'double-entries-{{ $account_name }}-{{ date("Y-m-d") }}.csv';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        
        btn.innerHTML = originalText;
        btn.disabled = false;
        
        Swal.fire({
            icon: 'success',
            title: 'Export Successful!',
            text: 'CSV file has been downloaded.',
            timer: 2000,
            showConfirmButton: false
        });
    });
}

function printDoubleEntries() {
    const btn = document.getElementById('printBtn');
    const originalText = btn.innerHTML;
    
    btn.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i> Preparing...';
    btn.disabled = true;
    
    fetchAllDoubleEntries(function(json) {
        let rowsHtml = '';
        (json.data || []).forEach(function(row) {
            rowsHtml += '<tr>' +
                '<td>' + row.formatted_date + '</td>' +
                '<td>' + row.reference_html + '</td>' +
                '<td>' + row.description_limited + '</td>' +
                '<td>' + row.type_badge + '</td>' +
                '<td class="text-end">' + row.debit_html + '</td>' +
                '<td class="text-end">' + row.credit_html + '</td>' +
                '<td class="text-end">' + row.running_balance_html + '</td>' +
                '</tr>';
        });

        const printWindow = window.open('', '_blank');
        printWindow.document.write(`
            <!DOCTYPE html>
            <html>
            <head>
                <title>Double Entries - {{ $account_name }}</title>
                <style>
                    body { font-family: Arial, sans-serif; margin: 20px; }
                    table { width: 100%; border-collapse: collapse; margin-top: 20px; }
                    th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
                    th { background-color: #f2f2f2; font-weight: bold; }
                    .text-end { text-align: right; }
                    .text-success { color: #28a745; }
                    .text-danger { color: #dc3545; }
                    .badge { padding: 4px 8px; border-radius: 4px; font-size: 12px; }
                    .bg-primary { background-color: #007bff; color: white; }
                    .bg-success { background-color: #28a745; color: white; }
                    .bg-info { background-color: #17a2b8; color: white; }
                    .bg-warning { background-color: #ffc107; color: black; }
                    @media print {
                        body { margin: 0; }
                        table { font-size: 12px; }
                    }
                </style>
            </head>
            <body>
                <h1>Double Entries - {{ $account_name }}</h1>
                <p><strong>Account Code:</strong> {{ $chartAccount->account_code ?? 'N/A' }}</p>
                <p><strong>Account Class:</strong> {{ $chartAccount->accountClassGroup->accountClass->name ?? 'N/A' }}</p>
                <p><strong>Generated:</strong> {{ date('d-m-Y H:i:s') }}</p>
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Reference</th>
                            <th>Description</th>
                            <th>Type</th>
                            <th class="text-end">Debit</th>
                            <th class="text-end">Credit</th>
                            <th class="text-end">Running Balance</th>
                        </tr>
                    </thead>
                    <tbody>${rowsHtml}</tbody>
                </table>
            </body>
            </html>
        `);
        printWindow.document.close();
        printWindow.print();
        
        btn.innerHTML = originalText;
        btn.disabled = false;
        
        setTimeout(function() {
            printWindow.close();
        }, 1000);
    });
}
</script>
@endpush
