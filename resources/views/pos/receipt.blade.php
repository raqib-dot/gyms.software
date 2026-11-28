<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt #{{ $transaction->id }}</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: 'Courier New', monospace;
            font-size: 12px;
            width: 80mm;
            margin: 0 auto;
            padding: 10mm 5mm;
            background: white;
            color: #000;
        }
        .header {
            text-align: center;
            margin-bottom: 15px;
            border-bottom: 1px dashed #000;
            padding-bottom: 15px;
        }
        .header h1 {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 5px;
        }
        .header p {
            font-size: 10px;
            color: #333;
        }
        .meta {
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 1px dashed #000;
        }
        .meta-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 3px;
        }
        .items {
            margin-bottom: 15px;
        }
        .item {
            display: flex;
            justify-content: space-between;
            margin-bottom: 5px;
        }
        .item-name {
            flex: 1;
            padding-right: 10px;
        }
        .item-qty {
            width: 30px;
            text-align: center;
        }
        .item-price {
            width: 60px;
            text-align: right;
        }
        .totals {
            border-top: 1px dashed #000;
            padding-top: 10px;
            margin-bottom: 15px;
        }
        .total-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 3px;
        }
        .total-row.grand {
            font-size: 16px;
            font-weight: bold;
            margin-top: 5px;
            padding-top: 5px;
            border-top: 1px solid #000;
        }
        .payment-info {
            border-top: 1px dashed #000;
            padding-top: 10px;
            margin-bottom: 15px;
        }
        .footer {
            text-align: center;
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px dashed #000;
        }
        .footer p {
            margin-bottom: 3px;
        }
        .barcode {
            text-align: center;
            margin-top: 15px;
            letter-spacing: 3px;
            font-size: 11px;
        }
        @media print {
            body {
                width: 100%;
                padding: 0;
            }
            .no-print {
                display: none;
            }
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $transaction->gym->name }}</h1>
        @if(!empty($receiptData['gym']['address']))
            <p>{{ $receiptData['gym']['address'] }}</p>
        @endif
        @if(!empty($receiptData['gym']['phone']))
            <p>Tel: {{ $receiptData['gym']['phone'] }}</p>
        @endif
        @if(!empty($receiptData['gym']['vat_number']))
            <p>{{ $receiptData['gym']['tax_number_label'] ?? 'VAT no.' }} {{ $receiptData['gym']['vat_number'] }}</p>
        @endif
    </div>

    <div class="meta">
        <div class="meta-row">
            <span>Receipt #:</span>
            <span>{{ $transaction->id }}</span>
        </div>
        <div class="meta-row">
            <span>Date:</span>
            <span>{{ $transaction->created_at->format('d/m/Y H:i') }}</span>
        </div>
        <div class="meta-row">
            <span>Served by:</span>
            <span>{{ $transaction->staff?->first_name ?? 'Staff' }}</span>
        </div>
        @if($transaction->user)
        <div class="meta-row">
            <span>Customer:</span>
            <span>{{ $transaction->user->full_name }}</span>
        </div>
        @endif
        @if($transaction->membership_id)
        <div class="meta-row">
            <span>Membership:</span>
            <span>#{{ $transaction->membership_id }}</span>
        </div>
        @endif
    </div>

    <div class="items">
        <div class="item" style="font-weight: bold; margin-bottom: 8px;">
            <div class="item-name">Item</div>
            <div class="item-qty">Qty</div>
            <div class="item-price">Price</div>
        </div>
        @foreach($transaction->items as $item)
        <div class="item">
            {{-- The name the item was sold under, kept on the line at the time
                 of sale. The product's current name changes when it is
                 renamed, and an old receipt must not change with it. --}}
            <div class="item-name">{{ trim((string) $item->name) !== '' ? $item->name : ($item->product?->name ?? 'Item') }}</div>
            <div class="item-qty">{{ $item->quantity }}</div>
            <div class="item-price">{{ $transaction->formatMoney($item->line_total) }}</div>
        </div>
        @if($item->quantity > 1)
        <div class="item" style="font-size: 10px; color: #666;">
            <div class="item-name" style="padding-left: 10px;">@ {{ $transaction->formatMoney($item->unit_price) }} each</div>
            <div class="item-qty"></div>
            <div class="item-price"></div>
        </div>
        @endif
        @endforeach
    </div>

    <div class="totals">
        <div class="total-row">
            <span>Subtotal:</span>
            <span>{{ $transaction->formatMoney((float) $transaction->subtotal) }}</span>
        </div>
        @if($transaction->discount_amount > 0)
        <div class="total-row">
            <span>Discount:</span>
            <span>-{{ $transaction->formatMoney($transaction->discount_amount) }}</span>
        </div>
        @endif
        @if($transaction->tax_amount > 0)
        @php
            // The rates actually charged, read off the lines that were taxed —
            // transactions has no tax_rate column, so printing one here meant
            // printing "VAT (20%)" next to a 5% amount. One rate is named in
            // the label; a mixed basket says so and lists each rate under it.
            $taxedLines = $transaction->items->filter(fn ($item) => (float) $item->tax_amount > 0);
            $taxRates = $taxedLines
                ->map(fn ($item) => round((float) $item->tax_rate, 2))
                ->unique()
                ->sortDesc()
                ->values();
            $taxByRate = $taxedLines
                ->groupBy(fn ($item) => (string) round((float) $item->tax_rate, 2))
                ->map(fn ($group) => $group->sum(fn ($item) => (float) $item->tax_amount));
        @endphp
        <div class="total-row">
            <span>@if($taxRates->count() === 1) VAT ({{ rtrim(rtrim(number_format($taxRates->first(), 2, '.', ''), '0'), '.') }}%): @else VAT total: @endif</span>
            <span>{{ $transaction->formatMoney($transaction->tax_amount) }}</span>
        </div>
        @if($taxRates->count() > 1)
        @foreach($taxRates as $rate)
        <div class="total-row" style="font-size: 10px; color: #666;">
            <span>VAT ({{ rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') }}%):</span>
            <span>{{ $transaction->formatMoney($taxByRate[(string) $rate] ?? 0) }}</span>
        </div>
        @endforeach
        @endif
        @endif
        <div class="total-row grand">
            <span>TOTAL:</span>
            <span>{{ $transaction->formatMoney($transaction->total_amount) }}</span>
        </div>
    </div>

    @php
        // Every payment taken for the sale, oldest first. Not
        // $transaction->payment: that is the newest row, and after a refund the
        // newest row is the refund itself. Reading it printed a part refund as
        // REFUNDED, dropped what was handed over and the change, and showed
        // only the last leg of a split sale. A declined attempt took nothing.
        $takenPayments = $transaction->payments
            ->filter(fn ($payment) => (float) $payment->amount > 0
                && ! in_array((string) $payment->status, ['failed', 'cancelled', 'canceled'], true)
                && empty((is_array($payment->metadata) ? $payment->metadata : [])['refund_entry']))
            ->sortBy('id')
            ->values();
        $takenTotal = round((float) $takenPayments->sum(fn ($payment) => (float) $payment->amount), 2);
        $refundedTotal = round((float) $takenPayments->sum(fn ($payment) => (float) $payment->refund_amount), 2);

        if ($refundedTotal > 0 && $refundedTotal + 0.0001 >= $takenTotal) {
            $receiptPaymentStatus = 'REFUNDED';
        } elseif ($refundedTotal > 0) {
            $receiptPaymentStatus = 'PART REFUNDED';
        } else {
            $lastStatus = (string) ($takenPayments->last()?->status ?? '');
            $receiptPaymentStatus = $lastStatus === 'succeeded' ? 'PAID' : strtoupper(str_replace('_', ' ', $lastStatus));
        }

        // The note handed over, per cash payment. The till writes it on the
        // payment row; older sales kept it in the metadata.
        $tenderedFor = static function ($payment) {
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];

            return $payment->cash_received ?? ($metadata['amount_tendered'] ?? null);
        };
        $lastTenderedCashId = $takenPayments
            ->filter(fn ($payment) => (string) $payment->payment_method === 'cash' && $tenderedFor($payment) !== null)
            ->last()?->id;

        // The change is the sale's own figure, the one the till showed and
        // printed at the time. It counts a cash tip as money kept. The payment
        // row's cash_change left the tip out, so a 10.00 sale with a 1.00 tip
        // paid with a 20.00 note printed 10.00 back instead of 9.00. Sales from
        // before the till kept their change in the payment's metadata.
        $saleChange = round((float) $transaction->change_given, 2);
        if ($saleChange <= 0) {
            $saleChange = round((float) $takenPayments->sum(function ($payment) {
                $metadata = is_array($payment->metadata) ? $payment->metadata : [];

                return (string) $payment->payment_method === 'cash' ? (float) ($metadata['change'] ?? 0) : 0.0;
            }), 2);
        }

        $receiptTip = round((float) $transaction->tip_amount, 2);
    @endphp
    @if($takenPayments->isNotEmpty())
    <div class="payment-info">
        {{-- TOTAL above is the goods. A tip is paid on top of it, so it is
             shown here for the payments below to add up. --}}
        @if($receiptTip > 0)
        <div class="total-row">
            <span>Tip:</span>
            <span>{{ $transaction->formatMoney($receiptTip) }}</span>
        </div>
        @endif
        @foreach($takenPayments as $takenPayment)
        @php
            $takenMethod = (string) $takenPayment->payment_method;
            $tendered = $tenderedFor($takenPayment);
        @endphp
        <div class="total-row">
            <span>Paid by {{ in_array($takenMethod, ['card', 'card_present', 'stripe_reader', 'stripe_terminal'], true) ? 'card' : str_replace('_', ' ', $takenMethod) }}:</span>
            <span>{{ $transaction->formatMoney($takenPayment->amount) }}</span>
        </div>
        @if($takenMethod === 'cash' && $tendered !== null)
        <div class="total-row">
            <span>Tendered:</span>
            <span>{{ $transaction->formatMoney($tendered) }}</span>
        </div>
        @endif
        @if($takenPayment->id === $lastTenderedCashId)
        <div class="total-row">
            <span>Change:</span>
            <span>{{ $transaction->formatMoney($saleChange) }}</span>
        </div>
        @endif
        @endforeach
        @if($refundedTotal > 0)
        <div class="total-row">
            <span>Refunded:</span>
            <span>-{{ $transaction->formatMoney($refundedTotal) }}</span>
        </div>
        @endif
        <div class="total-row">
            <span>Status:</span>
            <span>{{ $receiptPaymentStatus }}</span>
        </div>
    </div>
    @endif

    <div class="footer">
        <p>Thank you for your purchase!</p>
        <p style="font-size: 10px; color: #666;">Please retain this receipt for your records.</p>
        @if($transaction->gym->website)
        <p style="font-size: 10px; margin-top: 10px;">{{ $transaction->gym->website }}</p>
        @endif
    </div>

    <div class="barcode">
        TXN-{{ str_pad($transaction->id, 8, '0', STR_PAD_LEFT) }}
    </div>

    <div class="no-print" style="text-align: center; margin-top: 30px;">
        <button data-receipt-print style="padding: 10px 30px; font-size: 16px; cursor: pointer; background: #6366f1; color: white; border: none; border-radius: 8px;">
            Print Receipt
        </button>
        <button data-receipt-close style="padding: 10px 30px; font-size: 16px; cursor: pointer; background: #e5e7eb; color: #374151; border: none; border-radius: 8px; margin-left: 10px;">
            Close
        </button>
    </div>

    <script @cspNonce>
        function deriveReceiptFallbackUrl() {
            const params = new URLSearchParams(window.location.search);
            const requestedReturnTo = params.get('return_to') || params.get('return_url');

            if (requestedReturnTo) {
                try {
                    const returnUrl = new URL(requestedReturnTo, window.location.origin);
                    if (returnUrl.origin === window.location.origin) {
                        // Full address, not the bare path: a path such as "//other.site/x" would be read as another site.
                        return returnUrl.href;
                    }
                } catch (error) {
                    // ignore invalid external values
                }
            }

            const path = window.location.pathname || '';
            const kioskReceiptMatch = path.match(/^\/kiosk\/([^/]+)\/pos\/transactions\/\d+\/receipt$/);
            if (kioskReceiptMatch) {
                return `/kiosk/${kioskReceiptMatch[1]}/pos`;
            }

            if (document.referrer) {
                try {
                    const referrerUrl = new URL(document.referrer, window.location.origin);
                    if (referrerUrl.origin === window.location.origin) {
                        return referrerUrl.href;
                    }
                } catch (error) {
                    // ignore invalid referrer URLs
                }
            }

            return '/dashboard';
        }

        function handleCloseReceipt() {
            const initialLocation = window.location.pathname + window.location.search + window.location.hash;
            const fallbackUrl = deriveReceiptFallbackUrl();

            try {
                window.close();
            } catch (error) {
                // no-op; fallback below
            }

            window.setTimeout(function () {
                if (window.closed) {
                    return;
                }

                if (window.history.length > 1) {
                    window.history.back();

                    window.setTimeout(function () {
                        const currentLocation = window.location.pathname + window.location.search + window.location.hash;
                        if (!window.closed && currentLocation === initialLocation) {
                            window.location.replace(fallbackUrl);
                        }
                    }, 220);

                    return;
                }

                window.location.replace(fallbackUrl);
            }, 120);
        }

        // Auto print on load
        window.onload = function() {
            // Uncomment to auto-print
            // window.print();
        };
    
        // Bound here, not inline: the CSP drops inline onclick handlers.
        document.querySelector('[data-receipt-print]')?.addEventListener('click', () => window.print());
        document.querySelector('[data-receipt-close]')?.addEventListener('click', handleCloseReceipt);
    </script>
</body>
</html>
