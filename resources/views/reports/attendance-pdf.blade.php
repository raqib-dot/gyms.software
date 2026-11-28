<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Attendance Report</title>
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
    <h1>{{ $payload['meta']['gym_name'] }} — Attendance Report</h1>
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
                    @elseif ($kpi['format'] === 'minutes') {{ $kpi['value'] }} min
                    @elseif ($kpi['format'] === 'text') {{ $kpi['value'] }}
                    @elseif ($kpi['format'] === 'decimal') {{ number_format((float) $kpi['value'], 1) }}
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

    <h2>Check-in methods</h2>
    <table>
        <tr><th>Method</th><th class="num">Check-ins</th><th class="num">Share</th></tr>
        @foreach ($payload['methods']['items'] as $item)
            <tr>
                <td>{{ $item['label'] }}</td>
                <td class="num">{{ number_format($item['count']) }}</td>
                <td class="num">{{ $item['pct'] }}%</td>
            </tr>
        @endforeach
        <tr>
            <td><strong>Total</strong></td>
            <td class="num"><strong>{{ number_format($payload['methods']['total']) }}</strong></td>
            <td class="num"></td>
        </tr>
    </table>

    <h2>Check-ins by day of week</h2>
    <table>
        <tr><th>Day</th><th class="num">Check-ins</th></tr>
        @foreach ($payload['by_weekday']['items'] as $item)
            <tr>
                <td>{{ $item['full_label'] }}</td>
                <td class="num">{{ number_format($item['count']) }}</td>
            </tr>
        @endforeach
    </table>

    <h2>Daily breakdown</h2>
    <table>
        <tr>
            <th>Date</th>
            <th class="num">Check-ins</th>
            <th class="num">Unique Members</th>
            <th class="num">Avg. Duration</th>
            <th class="num">Peak Time</th>
            @foreach ($payload['breakdown']['method_columns'] as $column)
                <th class="num">{{ $column['label'] }}</th>
            @endforeach
        </tr>
        @foreach ($payload['breakdown']['rows'] as $row)
            <tr>
                <td>{{ $row['label'] }}</td>
                <td class="num">{{ number_format($row['checkins']) }}</td>
                <td class="num">{{ number_format($row['unique']) }}</td>
                <td class="num">{{ $row['avg_duration'] === null ? '—' : $row['avg_duration'].' min' }}</td>
                <td class="num">{{ $row['peak_label'] ?? '—' }}</td>
                @foreach ($payload['breakdown']['method_columns'] as $column)
                    <td class="num">{{ number_format($row['methods'][$column['key']]['count']) }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>
    @if ($payload['breakdown']['truncated'])
        <p class="sub">Showing the most recent 31 days. The CSV export carries the full range.</p>
    @endif
</body>
</html>
