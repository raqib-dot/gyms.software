<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $receipt['title'] ?? 'Receipt' }} {{ $receipt['receipt_number'] }}</title>
    {{-- Laid out with tables: the PDF renderer does not support flexbox. --}}
    <style>
        body { font-family: "DejaVu Sans", sans-serif; color: #0f172a; font-size: 11px; margin: 0; }
        h1 { font-size: 16px; margin: 0 0 4px; }
        .head { text-align: center; padding-bottom: 12px; border-bottom: 1px dashed #b8c3d4; }
        .head p { margin: 2px 0; color: #5b6a83; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 3px 0; vertical-align: top; }
        .label { color: #5b6a83; }
        .value { text-align: right; font-weight: bold; }
        .section { padding: 10px 0; border-bottom: 1px dashed #b8c3d4; }
        .total td { font-size: 13px; font-weight: bold; padding-top: 10px; }
        .status { text-align: center; margin-top: 12px; font-size: 10px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
    </style>
</head>
<body>
    <div class="head">
        <h1>{{ $receipt['gym']['name'] }}</h1>
        @if(!empty($receipt['gym']['address']))
            <p>{{ $receipt['gym']['address'] }}</p>
        @endif
        @if(!empty($receipt['gym']['phone']) || !empty($receipt['gym']['email']))
            <p>{{ trim(($receipt['gym']['phone'] ?? '').' · '.($receipt['gym']['email'] ?? ''), ' ·') }}</p>
        @endif
        @if(!empty($receipt['gym']['vat_number']))
            <p>{{ $receipt['gym']['tax_number_label'] ?? 'VAT no.' }} {{ $receipt['gym']['vat_number'] }}</p>
        @endif
    </div>

    <div class="section">
        <table>
            <tr><td class="label">{{ $receipt['title'] ?? 'Receipt' }}</td><td class="value">{{ $receipt['receipt_number'] }}</td></tr>
            @if(!empty($receipt['refund_for']))
                <tr><td class="label">Refund for</td><td class="value">{{ $receipt['refund_for'] }}</td></tr>
            @endif
            @if(!empty($receipt['sale_number']) && $receipt['sale_number'] !== $receipt['receipt_number'])
                <tr><td class="label">Sale</td><td class="value">{{ $receipt['sale_number'] }}</td></tr>
            @endif
            <tr><td class="label">Payment</td><td class="value">{{ $payment->payment_reference }}</td></tr>
            <tr><td class="label">Date</td><td class="value">{{ $receipt['date'] }}</td></tr>
            <tr><td class="label">Customer</td><td class="value">{{ $receipt['customer']['name'] }}</td></tr>
            @if(!empty($receipt['customer']['membership_number']))
                <tr><td class="label">Member no.</td><td class="value">{{ $receipt['customer']['membership_number'] }}</td></tr>
            @endif
            <tr><td class="label">Paid by</td><td class="value">{{ $receipt['payment_method'] }}</td></tr>
        </table>
    </div>

    @if(($receipt['items'] ?? []) !== [])
        <div class="section">
            <table>
                @foreach($receipt['items'] as $item)
                    <tr><td>{{ $item['quantity'] }} × {{ $item['description'] }}</td><td class="value">{{ $item['total'] }}</td></tr>
                @endforeach
            </table>
        </div>
    @endif

    <table>
        @foreach($receipt['tax_lines'] ?? [] as $taxLine)
            <tr><td class="label">{{ $taxLine['label'] }}</td><td class="value">{{ $taxLine['amount'] }}</td></tr>
        @endforeach
        <tr class="total"><td>{{ !empty($receipt['is_refund']) ? 'Total refunded' : 'Total' }}</td><td class="value">{{ $receipt['total'] }}</td></tr>
        @if(!empty($receipt['refunded']))
            <tr><td class="label">Refunded</td><td class="value">{{ $receipt['refunded'] }}</td></tr>
        @endif
    </table>

    <p class="status">{{ ucfirst($receipt['status']) }}</p>
</body>
</html>
