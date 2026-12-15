<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monthly Accounting Report — {{ $periodLabel }}</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 10mm;
        }

        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 15px;
            color: #333;
            background: #fff;
        }

        .header {
            margin-bottom: 20px;
            border-bottom: 3px solid #17a2b8;
            padding-bottom: 15px;
        }

        .header-content {
            display: table;
            width: 100%;
        }

        .logo-section,
        .title-section {
            display: table-cell;
            vertical-align: middle;
        }

        .logo-section {
            width: 130px;
        }

        .company-logo {
            max-height: 80px;
            max-width: 120px;
        }

        .title-section {
            text-align: center;
        }

        .header h1 {
            color: #17a2b8;
            margin: 0;
            font-size: 24px;
            font-weight: bold;
        }

        .company-name {
            color: #333;
            margin: 5px 0;
            font-size: 16px;
            font-weight: 600;
        }

        .subtitle {
            color: #666;
            margin-top: 5px;
            font-size: 12px;
        }

        .report-info {
            background: #f8f9fa;
            padding: 12px;
            margin-bottom: 15px;
            border-left: 4px solid #17a2b8;
        }

        .report-info h3 {
            margin: 0 0 8px;
            color: #17a2b8;
            font-size: 16px;
        }

        .info-label {
            font-weight: bold;
            color: #555;
            padding-right: 12px;
        }

        .summary-stats {
            display: table;
            width: 100%;
            margin-bottom: 15px;
            border: 1px solid #dee2e6;
        }

        .stat-item {
            display: table-cell;
            width: 25%;
            text-align: center;
            padding: 12px 8px;
            border-right: 1px solid #dee2e6;
            background: #f8f9fa;
        }

        .stat-item:last-child {
            border-right: none;
        }

        .stat-value {
            font-size: 16px;
            font-weight: bold;
            color: #17a2b8;
        }

        .stat-label {
            font-size: 9px;
            color: #666;
            margin-top: 3px;
            text-transform: uppercase;
            letter-spacing: .3px;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
            background: #fff;
        }

        .data-table thead {
            background: #17a2b8;
            color: #fff;
        }

        .data-table th {
            padding: 8px 6px;
            text-align: left;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: .3px;
        }

        .data-table td {
            padding: 8px 6px;
            border-bottom: 1px solid #dee2e6;
            font-size: 10px;
        }

        .number {
            text-align: right;
            font-family: "Courier New", monospace;
        }

        .account-code {
            font-size: 9px;
            color: #666;
        }

        .section-header {
            background: #17a2b8;
            color: #fff;
            font-weight: bold;
        }

        .expense-header {
            background: #dc3545;
        }

        .bank-header {
            background: #007bff;
        }

        .total-row {
            background: #e9ecef;
            font-weight: bold;
        }

        .total-row td {
            border-top: 2px solid #17a2b8;
        }

        .profit-loss-row {
            background: #343a40;
            color: #fff;
            font-weight: bold;
        }

        .no-data {
            text-align: center;
            color: #666;
            font-style: italic;
        }

        .footer {
            margin-top: 40px;
            text-align: center;
            color: #666;
            font-size: 10px;
            border-top: 1px solid #dee2e6;
            padding-top: 15px;
        }
    </style>
</head>
<body>
    @php
        $summary = $reportData['summary'] ?? [];
        $logoData = null;
        if ($company && !empty($company->logo)) {
            $logoPath = storage_path('app/public/' . $company->logo);
            if (file_exists($logoPath)) {
                $logoData = 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath));
            }
        }
    @endphp

    <div class="header">
        <div class="header-content">
            @if($logoData)
                <div class="logo-section">
                    <img src="{{ $logoData }}" alt="{{ $company->name ?? 'Company' }} Logo" class="company-logo">
                </div>
            @endif
            <div class="title-section">
                <h1>Monthly Accounting Report</h1>
                <div class="company-name">{{ $company->name ?? 'Company' }}</div>
                <div class="subtitle">Generated on {{ now()->format('F d, Y \a\t g:i A') }}</div>
            </div>
        </div>
    </div>

    <div class="report-info">
        <h3>Report Parameters</h3>
        <span class="info-label">Period:</span>
        <span>{{ $periodLabel }} ({{ \Carbon\Carbon::parse($startDate)->format('M d, Y') }} - {{ \Carbon\Carbon::parse($endDate)->format('M d, Y') }})</span>
        <br>
        <span class="info-label">Reporting Type:</span>
        <span>Accrual Basis</span>
    </div>

    <div class="summary-stats">
        <div class="stat-item">
            <div class="stat-value" style="color: #28a745;">{{ number_format($summary['total_revenue'] ?? 0, 2) }}</div>
            <div class="stat-label">Total Revenue</div>
        </div>
        <div class="stat-item">
            <div class="stat-value" style="color: #dc3545;">{{ number_format($summary['total_expenses'] ?? 0, 2) }}</div>
            <div class="stat-label">Total Expenses</div>
        </div>
        <div class="stat-item">
            <div class="stat-value" style="color: {{ ($summary['net'] ?? 0) >= 0 ? '#28a745' : '#dc3545' }};">{{ number_format($summary['net'] ?? 0, 2) }}</div>
            <div class="stat-label">Net Income</div>
        </div>
        <div class="stat-item">
            <div class="stat-value">{{ number_format($summary['total_bank_balance'] ?? 0, 2) }}</div>
            <div class="stat-label">Total Bank Balance</div>
        </div>
    </div>

    <table class="data-table">
        <thead>
            <tr>
                <th>Account</th>
                <th class="number">Current Period</th>
            </tr>
        </thead>
        <tbody>
            <tr class="section-header">
                <td colspan="2">REVENUE</td>
            </tr>
            @forelse($reportData['revenues'] as $account)
                <tr>
                    <td style="padding-left: 40px;">
                        <span class="account-code">{{ $account->account_code }} - </span>
                        {{ $account->account_name }}
                    </td>
                    <td class="number">{{ number_format($account->total, 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="no-data">No revenue for this month.</td></tr>
            @endforelse
            <tr class="total-row">
                <td><strong>Total Revenue</strong></td>
                <td class="number"><strong>{{ number_format($summary['total_revenue'] ?? 0, 2) }}</strong></td>
            </tr>

            <tr class="section-header expense-header">
                <td colspan="2">EXPENSES</td>
            </tr>
            @forelse($reportData['expenses'] as $account)
                <tr>
                    <td style="padding-left: 40px;">
                        <span class="account-code">{{ $account->account_code }} - </span>
                        {{ $account->account_name }}
                    </td>
                    <td class="number">{{ number_format($account->total, 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="no-data">No expenses for this month.</td></tr>
            @endforelse
            <tr class="total-row">
                <td><strong>Total Expenses</strong></td>
                <td class="number"><strong>{{ number_format($summary['total_expenses'] ?? 0, 2) }}</strong></td>
            </tr>
            <tr class="profit-loss-row">
                <td><strong>Net Income</strong></td>
                <td class="number"><strong>{{ number_format($summary['net'] ?? 0, 2) }}</strong></td>
            </tr>

            <tr class="section-header bank-header">
                <td colspan="2">BANK BALANCES AS AT {{ \Carbon\Carbon::parse($endDate)->format('M d, Y') }}</td>
            </tr>
            @forelse($reportData['bank_balances'] as $bank)
                <tr>
                    <td style="padding-left: 40px;">
                        <span class="account-code">{{ $bank['account_code'] }} - </span>
                        {{ $bank['bank_name'] }}
                        @if($bank['account_number'])
                            ({{ $bank['account_number'] }})
                        @endif
                    </td>
                    <td class="number">{{ number_format($bank['balance'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="no-data">No non-zero bank balances as at month-end.</td></tr>
            @endforelse
            <tr class="total-row">
                <td><strong>Total Bank Balance</strong></td>
                <td class="number"><strong>{{ number_format($summary['total_bank_balance'] ?? 0, 2) }}</strong></td>
            </tr>
        </tbody>
    </table>

    <div class="footer">
        <p>This report was generated by Smart Accounting System</p>
        <p>Report ID: {{ strtoupper(uniqid()) }}</p>
    </div>
</body>
</html>
