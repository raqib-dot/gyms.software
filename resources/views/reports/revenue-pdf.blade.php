<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Revenue Report</title>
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

    <h1>{{ $payload['meta']['gym_name'] }} — Revenue Report</h1>
    <p class="sub">{{ $payload['filters']['range_label'] }} · Generated {{ now()->format('j M Y, H:i') }}</p>

    <h2>Key figures</h2>
    <table>
        <tr><th>Metric</th><th class="num">Value</th><th class="num">Change ({{ ltrim($payload['filters']['compare_label'], 'vs ') }})</th></tr>
        @foreach ($payload['kpis'] as $kpi)
            <tr>
                <td>{{ $kpi['label'] }}</td>
                <td class="num">
                    @if ($kpi['format'] === 'money') {{ $money($kpi['value']) }}
                    @elseif ($kpi['format'] === 'growth') {{ $kpi['value'] === null ? 'N/A' : ($kpi['value'] > 0 ? '+' : '').$kpi['value'].'%' }}
                    @else {{ number_format((float) $kpi['value']) }}
                    @endif
                </td>
                <td class="num">
                    @if ($kpi['delta'] ?? null)
                        <span class="{{ $kpi['delta']['direction'] }}">{{ $kpi['delta']['direction'] === 'down' ? '−' : '+' }}{{ $kpi['delta']['pct'] }}{{ $kpi['delta']['unit'] }}</span>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @endforeach
    </table>

    @foreach ([
        'Revenue by payment method' => $payload['method_breakdown'],
        'Revenue by category' => $payload['category_breakdown'],
        'Revenue by source' => $payload['source_breakdown'],
    ] as $title => $breakdown)
        @if (count($breakdown['items']))
            <h2>{{ $title }}</h2>
            <table>
                <tr><th>&nbsp;</th><th class="num">Revenue</th><th class="num">Share</th></tr>
                @foreach ($breakdown['items'] as $item)
                    <tr>
                        <td>{{ $item['label'] }}</td>
                        <td class="num">{{ $money($item['amount']) }}</td>
                        <td class="num">{{ $item['pct'] }}%</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>Total</strong></td>
                    <td class="num"><strong>{{ $money($breakdown['total']) }}</strong></td>
                    <td class="num"></td>
                </tr>
            </table>
        @endif
    @endforeach

    <h2>Daily breakdown</h2>
    <table>
        <tr>
            <th>Date</th>
            <th class="num">Transactions</th>
            <th class="num">Gross</th>
            <th class="num">Refunds</th>
            <th class="num">Net</th>
            <th class="num">Avg</th>
            <th class="num">Memberships</th>
            <th class="num">Classes</th>
            <th class="num">Shop</th>
        </tr>
        @foreach ($payload['breakdown_rows'] as $row)
            <tr>
                <td>{{ $row['label'] }}</td>
                <td class="num">{{ number_format($row['count']) }}</td>
                <td class="num">{{ $money($row['gross']) }}</td>
                <td class="num">{{ $money($row['refunds']) }}</td>
                <td class="num">{{ $money($row['net']) }}</td>
                <td class="num">{{ $money($row['avg']) }}</td>
                <td class="num">{{ $money($row['memberships']) }}</td>
                <td class="num">{{ $money($row['classes']) }}</td>
                <td class="num">{{ $money($row['shop']) }}</td>
            </tr>
        @endforeach
    </table>
</body>
</html>
