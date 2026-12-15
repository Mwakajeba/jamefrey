<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>All Locations Activity Days</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 8px;
            color: #000;
            margin: 0;
            padding: 12px 14px;
        }

        @include('cmcs.partials.pdf-letterhead-styles')

        .title { font-size: 13px; }
        .period { font-size: 11px; margin-bottom: 6px; }

        table.data { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.data th, table.data td { border: 1px solid #183060; padding: 2px; text-align: center; vertical-align: middle; }
        table.data th { background-color: #183060; color: #ffffff; font-weight: bold; }
        .activity { text-align: left; width: 180px; }
        table.data .location td { background-color: #a07830; color: #ffffff; font-weight: bold; text-align: left; text-transform: uppercase; }
        .y { background-color: #198754; color: #ffffff; font-weight: bold; }
        .n { background-color: #dc3545; color: #ffffff; font-weight: bold; }
        .legend { margin: 0 0 8px; font-size: 9px; color: #183060; }
        .mark { display: inline-block; width: 12px; text-align: center; color: #ffffff; font-weight: bold; }
    </style>
</head>
<body>
    @include('cmcs.partials.pdf-letterhead')
    <p class="title">All locations activity days</p>
    <p class="period">{{ \Carbon\Carbon::create((int) $year, (int) $month, 1)->format('F Y') }}</p>
    <p class="legend">
        <span class="mark" style="background-color:#198754;">Y</span> Reported
        &nbsp;&nbsp;
        <span class="mark" style="background-color:#dc3545;">N</span> Not reported
        &nbsp;&nbsp;
        Empty = not on the timetable
    </p>

    @forelse($locations as $location)
        <table class="data">
            <thead>
                <tr class="location">
                    <td colspan="{{ count($days) + 1 }}">{{ $location['name'] }}</td>
                </tr>
                <tr>
                    <th class="activity">Activity/Days</th>
                    @foreach($days as $day)
                    <th>{{ $day }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($location['activities'] as $activity)
                    <tr>
                        <td class="activity">{{ $activity['code'] }} — {{ $activity['description'] }}</td>
                        @foreach($days as $day)
                            @php $mark = $activity['cells'][$day]['mark']; @endphp
                            <td class="{{ $mark === 'Y' ? 'y' : ($mark === 'N' ? 'n' : '') }}">{{ $mark }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td class="activity" colspan="{{ count($days) + 1 }}">No activities assigned.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @empty
        <p>No locations found.</p>
    @endforelse
</body>
</html>
