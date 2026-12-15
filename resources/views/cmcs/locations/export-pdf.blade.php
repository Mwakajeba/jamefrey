<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Locations and Activities</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #000;
            margin: 0;
            padding: 18px 22px;
        }

        @include('cmcs.partials.pdf-letterhead-styles')

        .title { font-size: 14px; }
        .subtitle { font-size: 12px; }

        table.data {
            width: 100%;
            border-collapse: collapse;
        }

        table.data th, table.data td {
            border: 1px solid #183060;
            padding: 6px 8px;
            vertical-align: middle;
        }

        table.data th {
            text-align: center;
            font-weight: bold;
            font-size: 11px;
            background-color: #183060;
            color: #ffffff;
        }

        table.data td.location {
            background-color: #a07830;
            color: #ffffff;
            font-weight: bold;
            text-transform: uppercase;
        }

        .activity {
            padding-left: 10px;
        }

        .center {
            text-align: center;
            width: 18%;
        }

        .empty {
            text-align: center;
            padding: 18px;
        }
    </style>
</head>
<body>
    @include('cmcs.partials.pdf-letterhead')
    <p class="title">Contact water collection system cleaning</p>
    <p class="subtitle">Frequencies</p>

    <table class="data">
        <thead>
            <tr>
                <th style="width: 64%;">Location and Activities</th>
                <th class="center">Frequency per month</th>
                <th class="center">Estimated distance to waste oil storage location (metres)</th>
            </tr>
        </thead>
        <tbody>
            @forelse($locations as $location)
                <tr>
                    <td class="location">{{ $location->name }}</td>
                    <td class="location"></td>
                    <td class="location"></td>
                </tr>
                @foreach($location->activities as $activity)
                    <tr>
                        <td class="activity">{{ $activity->description }}</td>
                        <td class="center">{{ (int) $activity->pivot->frequency_per_month }}</td>
                        <td class="center">{{ (int) $activity->pivot->distance_metres }}</td>
                    </tr>
                @endforeach
            @empty
                <tr>
                    <td colspan="3" class="empty">No locations found.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
