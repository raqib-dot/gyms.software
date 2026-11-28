<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Membership Report</title>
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

    <h1>{{ $payload['meta']['gym_name'] }} — Membership Report</h1>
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
                    @if ($kpi['delta'] ?? null)
                        <span class="{{ $kpi['delta']['direction'] }}">{{ $kpi['delta']['direction'] === 'down' ? '−' : '+' }}{{ $kpi['delta']['pct'] }}{{ $kpi['delta']['unit'] }}</span>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @endforeach
    </table>

    <h2>Membership status</h2>
    <table>
        <tr><th>Status</th><th class="num">Memberships</th><th class="num">Share</th></tr>
        @foreach ($payload['status_breakdown']['items'] as $item)
            <tr>
                <td>{{ $item['label'] }}</td>
                <td class="num">{{ number_format($item['count']) }}</td>
                <td class="num">{{ $item['pct'] }}%</td>
            </tr>
        @endforeach
        <tr>
            <td><strong>Total</strong></td>
            <td class="num"><strong>{{ number_format($payload['status_breakdown']['total']) }}</strong></td>
            <td class="num"></td>
        </tr>
    </table>

    <h2>Plan performance</h2>
    <table>
        <tr>
            <th>Plan</th>
            <th class="num">Active</th>
            <th class="num">New</th>
            <th class="num">Cancelled</th>
            <th class="num">Monthly Revenue</th>
            <th class="num">Avg Length</th>
        </tr>
        @foreach ($payload['plans']['items'] as $plan)
            <tr>
                <td>{{ $plan['name'] }}</td>
                <td class="num">{{ number_format($plan['active']) }}</td>
                <td class="num">{{ $plan['new'] > 0 ? '+' : '' }}{{ number_format($plan['new']) }}</td>
                <td class="num">{{ number_format($plan['cancelled']) }}</td>
                <td class="num">{{ $money($plan['mrr']) }}</td>
                <td class="num">{{ $plan['avg_length_months'] === null ? '—' : $plan['avg_length_months'].' mo' }}</td>
            </tr>
        @endforeach
        <tr>
            <td><strong>Total</strong></td>
            <td class="num"><strong>{{ number_format($payload['plans']['active_total']) }}</strong></td>
            <td class="num"></td>
            <td class="num"></td>
            <td class="num"><strong>{{ $money($payload['plans']['mrr_total']) }}</strong></td>
            <td class="num"></td>
        </tr>
    </table>

    <h2>New memberships vs cancellations</h2>
    <table>
        <tr><th>Date</th><th class="num">New</th><th class="num">Cancelled</th></tr>
        @foreach ($payload['growth']['points'] as $point)
            <tr>
                <td>{{ $point['date'] }}</td>
                <td class="num">{{ $point['new'] }}</td>
                <td class="num">{{ $point['cancelled'] }}</td>
            </tr>
        @endforeach
    </table>

    <h2>Upcoming renewals (next 30 days)</h2>
    @if (count($payload['upcoming_renewals']['items']) === 0)
        <p class="sub">No renewals due in the next 30 days.</p>
    @else
        <table>
            <tr><th>Member</th><th>Plan</th><th class="num">Amount</th><th>Renews</th></tr>
            @foreach ($payload['upcoming_renewals']['items'] as $item)
                <tr>
                    <td>{{ $item['name'] }}</td>
                    <td>{{ $item['plan'] }}</td>
                    <td class="num">{{ $money($item['amount']) }}</td>
                    <td>{{ $item['date'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif
</body>
</html>
