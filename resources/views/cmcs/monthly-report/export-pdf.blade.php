<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Monthly Activity per Location Report</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #000;
            margin: 0;
            padding: 16px 18px;
        }

        @include('cmcs.partials.pdf-letterhead-styles')

        .title { font-size: 14px; }
        .period { font-size: 12px; }

        table.data { width: 100%; border-collapse: collapse; }
        table.data th, table.data td { border: 1px solid #183060; padding: 5px 6px; vertical-align: middle; }
        table.data th { background-color: #183060; color: #ffffff; text-align: center; }
        table.data .location td { background-color: #a07830; color: #ffffff; font-weight: bold; text-transform: uppercase; }
        table.data .subtotal td { background-color: #f4ead2; color: #183060; font-weight: bold; }
        table.data .grand td { background-color: #183060; color: #ffffff; font-weight: bold; }
        .amount { text-align: right; }
        .count { text-align: center; }
        .empty { text-align: center; padding: 16px; }
    </style>
</head>
<body>
    @include('cmcs.partials.pdf-letterhead')
    <p class="title">Monthly activity per location report</p>
    <p class="period">{{ \Carbon\Carbon::create((int) $year, (int) $month, 1)->format('F Y') }}</p>

    <table class="data">
        <thead>
            <tr>
                <th>Location and activities</th>
                <th class="count">Frequency reported</th>
                <th class="amount">Unit price</th>
                <th class="amount">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse($groups as $group)
                <tr class="location">
                    <td colspan="4">{{ $group['name'] }}</td>
                </tr>
                @forelse($group['rows'] as $row)
                    <tr>
                        <td>{{ $row['code'] }} — {{ $row['description'] }}</td>
                        <td class="count">{{ $row['reported'] }}</td>
                        <td class="amount">{{ format_currency($row['unit_price']) }}</td>
                        <td class="amount">{{ format_currency($row['total']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4">No activities assigned.</td>
                    </tr>
                @endforelse
                @if(count($group['rows']))
                    <tr class="subtotal">
                        <td>Total for {{ $group['name'] }}</td>
                        <td class="count">{{ $group['reported'] }}</td>
                        <td></td>
                        <td class="amount">{{ format_currency($group['total']) }}</td>
                    </tr>
                @endif
            @empty
                <tr>
                    <td colspan="4" class="empty">No locations found.</td>
                </tr>
            @endforelse
        </tbody>
        @if(count($groups))
        <tfoot>
            <tr class="grand">
                <td>Total for all locations</td>
                <td class="count">{{ $grandReported }}</td>
                <td></td>
                <td class="amount">{{ format_currency($grandTotal) }}</td>
            </tr>
        </tfoot>
        @endif
    </table>
</body>
</html>
