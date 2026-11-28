<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Classes Report</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #0f172a; margin: 28px; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        h2 { font-size: 13px; margin: 22px 0 6px; }
        .sub { color: #5b6a83; margin: 0 0 14px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: 0.04em; color: #5b6a83; padding: 5px 8px; border-bottom: 1.5px solid #dbe3ee; }
        td { padding: 5px 8px; border-bottom: 1px solid #e8edf5; }
        td.num, th.num { text-align: right; }
        .up { color: #15803d; }
        .down { color: #be123c; }
    </style>
</head>
<body>
    <h1>{{ $payload['meta']['gym_name'] }} — Classes Report</h1>
    <p class="sub">{{ $payload['filters']['range_label'] }} · Generated {{ now()->format('j M Y, H:i') }} · {{ $payload['meta']['timezone_note'] }}</p>

    <h2>Key figures</h2>
    <table>
        <tr><th>Metric</th><th class="num">Value</th><th class="num">Change ({{ ltrim($payload['filters']['compare_label'], 'vs ') }})</th></tr>
        @foreach ($payload['kpis'] as $kpi)
            <tr>
                <td>{{ $kpi['label'] }}</td>
                <td class="num">
                    @if ($kpi['value'] === null) N/A
                    @elseif ($kpi['format'] === 'percent') {{ $kpi['value'] }}%
                    @else {{ number_format((float) $kpi['value']) }}
                    @endif
                </td>
                <td class="num">
                    @if ($kpi['delta'] ?? null)
                        <span class="{{ $kpi['delta']['direction'] }}">{{ $kpi['delta']['direction'] === 'down' ? '−' : '+' }}{{ $kpi['delta']['pct'] }}{{ $kpi['delta']['unit'] === 'pts' ? ' pts' : '%' }}</span>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @endforeach
    </table>

    <h2>Booking status</h2>
    <table>
        <tr><th>Status</th><th class="num">Bookings</th><th class="num">Share</th></tr>
        @foreach ($payload['status_donut']['items'] as $item)
            <tr>
                <td>{{ $item['label'] }}</td>
                <td class="num">{{ number_format($item['count']) }}</td>
                <td class="num">{{ $item['pct'] }}%</td>
            </tr>
        @endforeach
        <tr>
            <td><strong>Total</strong></td>
            <td class="num"><strong>{{ number_format($payload['status_donut']['total']) }}</strong></td>
            <td class="num"></td>
        </tr>
    </table>

    <h2>Classes</h2>
    <table>
        <tr>
            <th>Class</th>
            <th class="num">Bookings</th>
            <th class="num">Avg. Fill</th>
            <th class="num">Attendance Rate</th>
            <th class="num">Waitlist</th>
            <th class="num">No Shows</th>
            <th>Performance</th>
        </tr>
        @foreach ($payload['class_table'] as $row)
            <tr>
                <td>{{ $row['name'] }}</td>
                <td class="num">{{ number_format($row['bookings']) }}</td>
                <td class="num">{{ $row['fill'] === null ? '—' : $row['fill'].'%' }}</td>
                <td class="num">{{ $row['attendance_rate'] === null ? '—' : $row['attendance_rate'].'%' }}</td>
                <td class="num">{{ number_format($row['waitlist']) }}</td>
                <td class="num">{{ number_format($row['no_shows']) }}</td>
                <td>{{ $row['performance']['label'] }}</td>
            </tr>
        @endforeach
    </table>

    <h2>Instructors</h2>
    <table>
        <tr><th>Instructor</th><th class="num">Bookings</th><th class="num">Attendance Rate</th></tr>
        @foreach ($payload['instructors'] as $row)
            <tr>
                <td>{{ $row['name'] }}</td>
                <td class="num">{{ number_format($row['bookings']) }}</td>
                <td class="num">{{ $row['attendance_rate'] === null ? '—' : $row['attendance_rate'].'%' }}</td>
            </tr>
        @endforeach
    </table>
</body>
</html>
