<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Overview Report</title>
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
    @php
        $symbol = $payload['meta']['currency_symbol'] ?? '';
        $money = fn ($value) => $symbol.number_format((float) $value, 2);
    @endphp

    <h1>{{ $payload['meta']['gym_name'] }} — Overview Report</h1>
    <p class="sub">{{ $payload['filters']['range_label'] }} · Generated {{ now()->format('j M Y, H:i') }}</p>

    <h2>Key figures</h2>
    <table>
        <tr><th>Metric</th><th class="num">Value</th><th class="num">Change ({{ ltrim($payload['filters']['compare_label'], 'vs ') }})</th></tr>
        @foreach ($payload['kpis'] as $kpi)
            <tr>
                <td>{{ $kpi['label'] }}</td>
                <td class="num">
                    @if ($kpi['format'] === 'money') {{ $money($kpi['value']) }}
                    @elseif ($kpi['format'] === 'percent') {{ $kpi['value'] === null ? 'N/A' : $kpi['value'].'%' }}
                    @else {{ number_format((float) $kpi['value']) }}
                    @endif
                </td>
                <td class="num">
                    @if ($kpi['delta'])
                        <span class="{{ $kpi['delta']['direction'] }}">{{ $kpi['delta']['direction'] === 'down' ? '−' : '+' }}{{ $kpi['delta']['pct'] }}{{ $kpi['delta']['unit'] }}</span>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @endforeach
    </table>

    <h2>Revenue and check-ins by day</h2>
    <table>
        <tr><th>Date</th><th class="num">Revenue</th><th class="num">Check-ins</th></tr>
        @php $checkins = collect($payload['checkins_by_day']['points'])->keyBy('date'); @endphp
        @foreach ($payload['revenue_trend']['points'] as $point)
            <tr>
                <td>{{ $point['label'] }}</td>
                <td class="num">{{ $money($point['amount']) }}</td>
                <td class="num">{{ number_format((int) ($checkins[$point['date']]['count'] ?? 0)) }}</td>
            </tr>
        @endforeach
        <tr>
            <td><strong>Total</strong></td>
            <td class="num"><strong>{{ $money($payload['revenue_trend']['total']) }}</strong></td>
            <td class="num"><strong>{{ number_format(collect($payload['checkins_by_day']['points'])->sum('count')) }}</strong></td>
        </tr>
    </table>

    @if (count($payload['top_classes']))
        <h2>Top performing classes</h2>
        <table>
            <tr><th>Class</th><th class="num">Bookings</th><th class="num">Occupancy</th><th>Instructor</th></tr>
            @foreach ($payload['top_classes'] as $class)
                <tr>
                    <td>{{ $class['name'] }}</td>
                    <td class="num">{{ number_format($class['bookings']) }}</td>
                    <td class="num">{{ $class['occupancy'] === null ? '—' : $class['occupancy'].'%' }}</td>
                    <td>{{ $class['instructor'] ?? '—' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if (count($payload['membership_breakdown']['items']))
        <h2>Membership breakdown</h2>
        <table>
            <tr><th>Plan</th><th class="num">Active members</th><th class="num">Share</th></tr>
            @foreach ($payload['membership_breakdown']['items'] as $item)
                <tr>
                    <td>{{ $item['name'] }}</td>
                    <td class="num">{{ number_format($item['count']) }}</td>
                    <td class="num">{{ $item['pct'] }}%</td>
                </tr>
            @endforeach
        </table>
    @endif
</body>
</html>
