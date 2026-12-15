<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Count Adjustments - {{ $session->session_number }}</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 12mm;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10px;
            color: #000;
            background-color: #ffffff;
        }

        .text-right { text-align: right; }
        .text-center { text-align: center; }

        .logo-section { margin-bottom: 8px; }
        .company-logo { max-height: 70px; max-width: 110px; }
        .company-name { font-size: 16px; font-weight: bold; color: #1e40af; }
        .company-details { font-size: 9px; }

        .status-bar {
            background-color: #1e3a8a;
            color: #ffffff;
            padding: 7px;
            font-weight: bold;
            margin-top: 8px;
            text-align: center;
        }

        .doc-title {
            font-weight: bold;
            text-align: center;
            font-size: 16px;
            margin: 8px 0 4px;
            color: #1e40af;
        }

        hr {
            border: none;
            border-top: 2px solid #3b82f6;
            margin: 6px 0;
        }

        .info-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9px;
            margin-bottom: 10px;
        }

        .info-table td {
            border: 1px solid #cbd5e1;
            padding: 4px 6px;
        }

        .info-table td.label {
            background-color: #dbeafe;
            color: #1e40af;
            font-weight: bold;
            width: 14%;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9px;
            margin-top: 6px;
        }

        .items-table th,
        .items-table td {
            border: 1px solid #cbd5e1;
            padding: 4px 5px;
        }

        .items-table th {
            text-align: center;
            font-weight: bold;
            background-color: #1e3a8a;
            color: #ffffff;
        }

        .items-table tbody tr:nth-child(even) td {
            background-color: #dbeafe;
        }

        .totals-table {
            width: 40%;
            margin-left: auto;
            border-collapse: collapse;
            font-size: 9px;
            margin-top: 10px;
        }

        .totals-table td {
            padding: 4px 6px;
            border: 1px solid #cbd5e1;
        }

        .totals-table td.label {
            background-color: #dbeafe;
            color: #1e40af;
            font-weight: bold;
        }

        .totals-table tr.grand td {
            background-color: #1e3a8a;
            color: #ffffff;
            font-weight: bold;
        }

        .footer {
            margin-top: 18px;
            font-size: 9px;
            color: #555;
        }

        .signature {
            width: 100%;
            margin-top: 28px;
        }

        .signature td {
            width: 33%;
            text-align: center;
            font-size: 9px;
            padding: 0 12px;
        }

        .signature-line {
            border-top: 1px solid #333;
            margin-top: 36px;
            padding-top: 5px;
            font-weight: bold;
            color: #1e40af;
        }
    </style>
</head>
<body>
    @php
        $company = $company ?? $session->company;
        $branch = $branch ?? optional($session->period)->branch;
        $logoSource = $company->logo ?? ($branch->logo ?? null);
        $logoBase64 = null;
        $logoCandidates = [];
        if ($logoSource) {
            $logoRel = ltrim($logoSource, '/');
            $logoCandidates[] = public_path('storage/' . $logoRel);
            $logoCandidates[] = storage_path('app/public/' . $logoRel);
            $logoCandidates[] = public_path($logoRel);
        }
        $companyId = $company->id ?? null;
        if ($companyId) {
            foreach ([storage_path('app/public/uploads/companies'), public_path('uploads/companies')] as $logoDir) {
                if (!is_dir($logoDir)) {
                    continue;
                }
                $matches = glob($logoDir . '/company_' . $companyId . '_*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) ?: [];
                if ($matches) {
                    usort($matches, function ($a, $b) {
                        return filemtime($b) <=> filemtime($a);
                    });
                    $logoCandidates[] = $matches[0];
                }
            }
        }
        foreach ($logoCandidates as $logoPath) {
            if (!$logoPath || !is_file($logoPath)) {
                continue;
            }
            $imageInfo = @getimagesize($logoPath);
            if ($imageInfo === false) {
                continue;
            }
            $logoBase64 = 'data:' . $imageInfo['mime'] . ';base64,' . base64_encode(file_get_contents($logoPath));
            break;
        }
        $headerName = $company->name ?? ($branch->name ?? 'Company');
        $surplusValue = $adjustments->where('adjustment_type', 'surplus')->sum('adjustment_value');
        $shortageValue = $adjustments->where('adjustment_type', 'shortage')->sum('adjustment_value');
        $netValue = $surplusValue - $shortageValue;
    @endphp

    <div>
        @if($logoBase64)
        <div class="logo-section" style="float: left; width: 45%;">
            <img src="{{ $logoBase64 }}" alt="{{ $headerName }} logo" class="company-logo">
        </div>
        @endif
        <div style="float: right; width: 50%; text-align: left;">
            <div class="company-name">{{ $headerName }}</div>
            <div class="company-details">
                Address: {{ $company->address ?? ($branch->address ?? '') }}<br>
                Phone: {{ $company->phone ?? ($branch->phone ?? '') }}<br>
                Email: {{ $company->email ?? ($branch->email ?? '') }}
            </div>
        </div>
        <div style="clear: both;"></div>

        <div class="status-bar" bgcolor="#1e3a8a" style="background-color:#1e3a8a; color:#ffffff;">
            STATUS : {{ strtoupper($session->status) }}
            &nbsp;|&nbsp; LOCATION : {{ strtoupper($session->location->name ?? 'N/A') }}
        </div>

        <div class="doc-title">INVENTORY COUNT ADJUSTMENTS</div>
        <hr>

        <table class="info-table">
            <tr>
                <td class="label" bgcolor="#dbeafe">Session</td>
                <td>{{ $session->session_number }}</td>
                <td class="label" bgcolor="#dbeafe">Count Date</td>
                <td>{{ $session->snapshot_date ? $session->snapshot_date->format('d-M-Y') : 'N/A' }}</td>
                <td class="label" bgcolor="#dbeafe">Items Adjusted</td>
                <td>{{ $adjustments->count() }}</td>
            </tr>
            <tr>
                <td class="label" bgcolor="#dbeafe">Location</td>
                <td>{{ $session->location->name ?? 'N/A' }}</td>
                <td class="label" bgcolor="#dbeafe">Created By</td>
                <td>{{ $session->createdBy->name ?? 'N/A' }}</td>
                <td class="label" bgcolor="#dbeafe">Printed</td>
                <td>{{ now()->format('d-M-Y H:i') }}</td>
            </tr>
            @if($session->notes)
            <tr>
                <td class="label" bgcolor="#dbeafe">Description</td>
                <td colspan="5">{{ $session->notes }}</td>
            </tr>
            @endif
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">#</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Adj No.</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Code</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Item</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">System Qty</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Physical Qty</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Variance</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Type</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Unit Cost</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Value</th>
                    <th bgcolor="#1e3a8a" style="color:#ffffff;">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($adjustments as $index => $adjustment)
                    @php
                        $variance = $adjustment->variance;
                        $systemQty = $variance->system_quantity ?? null;
                        $physicalQty = $variance->physical_quantity ?? null;
                        $unitCost = $variance->unit_cost ?? null;
                    @endphp
                    <tr>
                        <td class="text-center">{{ $index + 1 }}</td>
                        <td>{{ $adjustment->adjustment_number }}</td>
                        <td>{{ $adjustment->item->code ?? 'N/A' }}</td>
                        <td>{{ $adjustment->item->name ?? 'N/A' }}</td>
                        <td class="text-right">{{ $systemQty !== null ? number_format($systemQty, 2) : '—' }}</td>
                        <td class="text-right">{{ $physicalQty !== null ? number_format($physicalQty, 2) : '—' }}</td>
                        <td class="text-right">{{ number_format($adjustment->adjustment_quantity, 2) }}</td>
                        <td class="text-center">{{ ucfirst($adjustment->adjustment_type) }}</td>
                        <td class="text-right">{{ $unitCost !== null ? number_format($unitCost, 2) : '—' }}</td>
                        <td class="text-right">{{ number_format($adjustment->adjustment_value, 2) }}</td>
                        <td class="text-center">{{ ucfirst(str_replace('_', ' ', $adjustment->status)) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="text-center">No items were adjusted for this count session.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if($adjustments->count() > 0)
        <table class="totals-table">
            <tr>
                <td class="label" bgcolor="#dbeafe">Items Adjusted</td>
                <td class="text-right">{{ $adjustments->count() }}</td>
            </tr>
            <tr>
                <td class="label" bgcolor="#dbeafe">Surplus Value</td>
                <td class="text-right">{{ number_format($surplusValue, 2) }}</td>
            </tr>
            <tr>
                <td class="label" bgcolor="#dbeafe">Shortage Value</td>
                <td class="text-right">{{ number_format($shortageValue, 2) }}</td>
            </tr>
            <tr class="grand">
                <td bgcolor="#1e3a8a" style="color:#ffffff;">Net Adjustment Value</td>
                <td class="text-right" bgcolor="#dbeafe" style="color:#1e3a8a;">{{ number_format($netValue, 2) }}</td>
            </tr>
        </table>
        @endif

        <table class="signature">
            <tr>
                <td>
                    <div class="signature-line">Prepared By</div>
                    {{ $session->createdBy->name ?? '' }}
                </td>
                <td>
                    <div class="signature-line">Checked By</div>
                </td>
                <td>
                    <div class="signature-line">Approved By</div>
                </td>
            </tr>
        </table>

        <div class="footer">
            Printed on {{ now()->format('d-M-Y H:i') }} — {{ $session->session_number }}
        </div>
    </div>
</body>
</html>
