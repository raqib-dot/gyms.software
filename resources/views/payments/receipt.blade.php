<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $receipt['title'] ?? 'Receipt' }} {{ $receipt['receipt_number'] }}</title>
    <style @cspNonce>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: "Plus Jakarta Sans", Inter, ui-sans-serif, system-ui, sans-serif;
            background: #f4f6fa;
            color: #0f172a;
            padding: 32px 16px;
        }
        .receipt {
            max-width: 420px;
            margin: 0 auto;
            background: #ffffff;
            border: 1px solid #e8edf5;
            border-radius: 14px;
            padding: 28px;
        }
        .head { text-align: center; padding-bottom: 18px; border-bottom: 1px dashed #dbe3ee; }
        .head h1 { font-size: 18px; letter-spacing: -0.01em; }
        .head p { font-size: 12px; color: #5b6a83; margin-top: 3px; }
        .rows { padding: 16px 0; border-bottom: 1px dashed #dbe3ee; }
        .row { display: flex; justify-content: space-between; gap: 12px; font-size: 12.5px; padding: 4px 0; }
        .row .label { color: #5b6a83; }
        .row .value { font-weight: 600; text-align: right; overflow-wrap: anywhere; }
        .items { padding: 16px 0; border-bottom: 1px dashed #dbe3ee; }
        .item { display: flex; justify-content: space-between; font-size: 12.5px; padding: 4px 0; }
        .tax { display: flex; justify-content: space-between; padding: 12px 0 0; font-size: 12.5px; color: #5b6a83; }
        .total { display: flex; justify-content: space-between; padding: 16px 0 0; font-size: 15px; font-weight: 700; }
        .status { text-align: center; margin-top: 16px; font-size: 11px; font-weight: 700; letter-spacing: 0.12em; text-transform: uppercase; color: #15803d; }
        .status[data-status="failed"] { color: #be123c; }
        .actions { max-width: 420px; margin: 16px auto 0; display: flex; justify-content: center; }
        .actions button {
            font: inherit; font-size: 13px; font-weight: 600; cursor: pointer;
            padding: 8px 18px; border-radius: 9px; border: 1px solid #dbe3ee; background: #ffffff;
        }
        @media print {
            body { background: #ffffff; padding: 0; }
            .receipt { border: 0; }
            .actions { display: none; }
        }
    </style>
</head>
<body>
    <div class="receipt">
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

        <div class="rows">
            <div class="row"><span class="label">{{ $receipt['title'] ?? 'Receipt' }}</span><span class="value">{{ $receipt['receipt_number'] }}</span></div>
            @if(!empty($receipt['refund_for']))
                <div class="row"><span class="label">Refund for</span><span class="value">{{ $receipt['refund_for'] }}</span></div>
            @endif
            @if(!empty($receipt['sale_number']) && $receipt['sale_number'] !== $receipt['receipt_number'])
                <div class="row"><span class="label">Sale</span><span class="value">{{ $receipt['sale_number'] }}</span></div>
            @endif
            <div class="row"><span class="label">Payment</span><span class="value">{{ $payment->payment_reference }}</span></div>
            <div class="row"><span class="label">Date</span><span class="value">{{ $receipt['date'] }}</span></div>
            <div class="row"><span class="label">Customer</span><span class="value">{{ $receipt['customer']['name'] }}</span></div>
            @if(!empty($receipt['customer']['membership_number']))
                <div class="row"><span class="label">Member no.</span><span class="value">{{ $receipt['customer']['membership_number'] }}</span></div>
            @endif
            <div class="row"><span class="label">Paid by</span><span class="value">{{ $receipt['payment_method'] }}</span></div>
        </div>

        @if($receipt['items'] !== [])
            <div class="items">
                @foreach($receipt['items'] as $item)
                    <div class="item">
                        <span>{{ $item['quantity'] }} × {{ $item['description'] }}</span>
                        <span>{{ $item['total'] }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        @foreach($receipt['tax_lines'] ?? [] as $taxLine)
            <div class="tax"><span>{{ $taxLine['label'] }}</span><span>{{ $taxLine['amount'] }}</span></div>
        @endforeach

        <div class="total"><span>{{ !empty($receipt['is_refund']) ? 'Total refunded' : 'Total' }}</span><span>{{ $receipt['total'] }}</span></div>
        @if(!empty($receipt['refunded']))
            <div class="tax"><span>Refunded</span><span>{{ $receipt['refunded'] }}</span></div>
        @endif

        <p class="status" data-status="{{ $receipt['status'] }}">{{ ucfirst($receipt['status']) }}</p>
    </div>

    <div class="actions">
        <button type="button" id="receipt-print">Print or save as PDF</button>
    </div>

    <script @cspNonce>
        document.getElementById('receipt-print').addEventListener('click', function () {
            window.print();
        });
    </script>
</body>
</html>
