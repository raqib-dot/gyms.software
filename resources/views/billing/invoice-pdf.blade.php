<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ data_get($invoice, 'invoice.number') }}</title>
    <style>
        @page {
            margin: 28px 30px;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            color: #14213d;
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 11px;
            line-height: 1.45;
            background: #ffffff;
        }

        .page {
            width: 100%;
        }

        .header {
            width: 100%;
            border-bottom: 2px solid #0f6bff;
            padding-bottom: 18px;
            margin-bottom: 18px;
        }

        .header-table,
        .meta-table,
        .summary-table,
        .items-table,
        .detail-table {
            width: 100%;
            border-collapse: collapse;
        }

        .brand-cell {
            width: 55%;
            vertical-align: top;
        }

        .invoice-cell {
            width: 45%;
            vertical-align: top;
            text-align: right;
        }

        .logo {
            width: 132px;
            height: auto;
            margin-bottom: 10px;
        }

        .brand-name {
            color: #0f6bff;
            font-size: 26px;
            font-weight: 800;
            letter-spacing: 0;
            margin-bottom: 6px;
        }

        .muted {
            color: #65718b;
        }

        .eyebrow {
            color: #0f6bff;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .8px;
            text-transform: uppercase;
        }

        h1 {
            margin: 3px 0 8px;
            color: #0b1324;
            font-size: 30px;
            line-height: 1;
        }

        h2 {
            margin: 0 0 8px;
            color: #0b1324;
            font-size: 15px;
        }

        h3 {
            margin: 0 0 7px;
            color: #0b1324;
            font-size: 12px;
        }

        .status {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 999px;
            color: #046c4e;
            background: #dff8ec;
            font-weight: 800;
            text-transform: uppercase;
            font-size: 9px;
        }

        .panel {
            border: 1px solid #d9e3f2;
            border-radius: 10px;
            padding: 14px;
            margin-bottom: 14px;
            background: #ffffff;
        }

        .soft-panel {
            border: 1px solid #d8e8ff;
            border-radius: 10px;
            padding: 14px;
            margin-bottom: 14px;
            background: #f6faff;
        }

        .two-col td {
            width: 50%;
            vertical-align: top;
        }

        .two-col td:first-child {
            padding-right: 8px;
        }

        .two-col td:last-child {
            padding-left: 8px;
        }

        .meta-table td {
            padding: 4px 0;
        }

        .meta-label {
            color: #65718b;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .meta-value {
            color: #0b1324;
            font-weight: 700;
        }

        .summary-table td {
            vertical-align: top;
            padding: 11px 13px;
            border: 1px solid #d8e8ff;
            background: #f6faff;
        }

        .summary-value {
            margin-top: 4px;
            color: #0b1324;
            font-size: 17px;
            font-weight: 800;
        }

        .items-table th {
            padding: 9px 8px;
            color: #65718b;
            font-size: 9px;
            font-weight: 800;
            text-align: left;
            text-transform: uppercase;
            border-bottom: 1px solid #d9e3f2;
            background: #f8fafc;
        }

        .items-table td {
            padding: 10px 8px;
            border-bottom: 1px solid #edf2f7;
            vertical-align: top;
        }

        .items-table .right,
        .detail-table .right {
            text-align: right;
        }

        .items-table .center {
            text-align: center;
        }

        .line-title {
            color: #0b1324;
            font-weight: 800;
        }

        .total-row td {
            padding-top: 12px;
            border-bottom: 0;
            color: #0b1324;
            font-size: 14px;
            font-weight: 800;
        }

        .detail-table th {
            padding: 7px 8px;
            color: #65718b;
            font-size: 9px;
            font-weight: 800;
            text-align: left;
            text-transform: uppercase;
            border-bottom: 1px solid #d9e3f2;
            background: #f8fafc;
        }

        .detail-table td {
            padding: 7px 8px;
            border-bottom: 1px solid #edf2f7;
        }

        .check {
            color: #059669;
            font-weight: 800;
        }

        .dash {
            color: #94a3b8;
            font-weight: 800;
        }

        .footer {
            margin-top: 14px;
            padding-top: 12px;
            border-top: 1px solid #d9e3f2;
            color: #65718b;
            font-size: 9px;
        }
    </style>
</head>
<body>
    <div class="page">
        <div class="header">
            <table class="header-table">
                <tr>
                    <td class="brand-cell">
                        @if(data_get($invoice, 'brand.logo_data_uri'))
                            <img class="logo" src="{{ data_get($invoice, 'brand.logo_data_uri') }}" alt="{{ data_get($invoice, 'brand.name', 'gyms.software') }}">
                        @else
                            <div class="brand-name">{{ data_get($invoice, 'brand.name', 'gyms.software') }}</div>
                        @endif
                        <div class="muted">Professional gym management, membership, kiosk and billing software.</div>
                        <div class="muted">{{ data_get($invoice, 'brand.email') }} | {{ data_get($invoice, 'brand.website') }}</div>
                    </td>
                    <td class="invoice-cell">
                        <div class="eyebrow">Billing document</div>
                        <h1>Invoice</h1>
                        <div class="status">{{ data_get($invoice, 'invoice.status') }}</div>
                    </td>
                </tr>
            </table>
        </div>

        <table class="two-col" style="width: 100%; border-collapse: collapse;">
            <tr>
                <td>
                    <div class="panel">
                        <h2>Bill To</h2>
                        <div class="meta-value">{{ data_get($invoice, 'customer.gym_name') }}</div>
                        <div>{{ data_get($invoice, 'customer.owner_name') }}</div>
                        <div>{{ data_get($invoice, 'customer.owner_email') }}</div>
                        @if(data_get($invoice, 'customer.address'))
                            <div class="muted" style="margin-top: 6px;">{{ data_get($invoice, 'customer.address') }}</div>
                        @endif
                    </div>
                </td>
                <td>
                    <div class="panel">
                        <h2>Invoice Details</h2>
                        <table class="meta-table">
                            <tr>
                                <td class="meta-label">Invoice No.</td>
                                <td class="meta-value" style="text-align: right;">{{ data_get($invoice, 'invoice.number') }}</td>
                            </tr>
                            <tr>
                                <td class="meta-label">Paid At</td>
                                <td class="meta-value" style="text-align: right;">{{ data_get($invoice, 'invoice.issued_at_label') }}</td>
                            </tr>
                            <tr>
                                <td class="meta-label">Generated</td>
                                <td class="meta-value" style="text-align: right;">{{ data_get($invoice, 'invoice.generated_at_label') }}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <table class="summary-table" style="margin-bottom: 14px;">
            <tr>
                <td>
                    <div class="meta-label">Paid Today</div>
                    <div class="summary-value">{{ data_get($invoice, 'totals.paid_today_label') }}</div>
                    <div class="muted">Initial launch package commitment payment.</div>
                </td>
                <td>
                    <div class="meta-label">Trial</div>
                    <div class="summary-value">{{ data_get($invoice, 'trial.days') }} days</div>
                    <div class="muted">Ends {{ data_get($invoice, 'trial.ends_at_label') }}</div>
                </td>
                <td>
                    <div class="meta-label">{{ data_get($invoice, 'totals.recurring_period_label', 'Monthly') }} After Trial</div>
                    <div class="summary-value">{{ data_get($invoice, 'totals.recurring_monthly_label') }}</div>
                    <div class="muted">Starts {{ data_get($invoice, 'totals.recurring_starts_label') }}</div>
                </td>
            </tr>
        </table>

        <div class="panel">
            <h2>Payment Breakdown</h2>
            <table class="items-table">
                <thead>
                    <tr>
                        <th>Description</th>
                        <th class="center" style="width: 70px;">Qty</th>
                        <th class="right" style="width: 120px;">Unit</th>
                        <th class="right" style="width: 120px;">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(data_get($invoice, 'line_items', []) as $item)
                        <tr>
                            <td>
                                <div class="line-title">{{ data_get($item, 'description') }}</div>
                                <div class="muted">{{ data_get($item, 'details') }}</div>
                            </td>
                            <td class="center">{{ data_get($item, 'quantity') }}</td>
                            <td class="right">{{ data_get($item, 'unit_amount_label') }}</td>
                            <td class="right">{{ data_get($item, 'total_label') }}</td>
                        </tr>
                    @endforeach
                    <tr class="total-row">
                        <td colspan="3" class="right">Total paid</td>
                        <td class="right">{{ data_get($invoice, 'totals.paid_today_label') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        @if(!empty(data_get($invoice, 'recurring_items', [])))
            <div class="panel">
                <h2>Upcoming Recurring Breakdown</h2>
                <table class="items-table">
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th class="center" style="width: 70px;">Qty</th>
                            <th class="right" style="width: 140px;">Unit</th>
                            <th class="right" style="width: 140px;">{{ data_get($invoice, 'totals.recurring_period_label', 'Monthly') }} Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(data_get($invoice, 'recurring_items', []) as $item)
                            <tr>
                                <td>
                                    <div class="line-title">{{ data_get($item, 'description') }}</div>
                                    <div class="muted">{{ data_get($item, 'details') }}</div>
                                </td>
                                <td class="center">{{ data_get($item, 'quantity') }}</td>
                                <td class="right">{{ data_get($item, 'unit_amount_label') }}</td>
                                <td class="right">{{ data_get($item, 'monthly_total_label') }}</td>
                            </tr>
                        @endforeach
                        <tr class="total-row">
                            <td colspan="3" class="right">{{ data_get($invoice, 'totals.recurring_period_label', 'Monthly') }} after trial</td>
                            <td class="right">{{ data_get($invoice, 'totals.recurring_monthly_label') }}</td>
                        </tr>
                    </tbody>
                </table>
                <div class="muted" style="margin-top: 8px;">Recurring package and add-on billing starts {{ data_get($invoice, 'totals.recurring_starts_label') }} unless cancelled before the trial ends.</div>
            </div>
        @endif

        <div class="soft-panel">
            <h2>Package Selected</h2>
            <table class="meta-table">
                <tr>
                    <td class="meta-label">Plan</td>
                    <td class="meta-value" style="text-align: right;">{{ data_get($invoice, 'package.name') }}</td>
                </tr>
                <tr>
                    <td class="meta-label">Recurring plan price</td>
                    <td class="meta-value" style="text-align: right;">{{ data_get($invoice, 'package.monthly_amount_label') }} / {{ data_get($invoice, 'package.billing_period') }}</td>
                </tr>
                <tr>
                    <td class="meta-label">Trial period</td>
                    <td class="meta-value" style="text-align: right;">{{ data_get($invoice, 'trial.starts_at_label') }} to {{ data_get($invoice, 'trial.ends_at_label') }}</td>
                </tr>
            </table>
            @if(data_get($invoice, 'package.description'))
                <div class="muted" style="margin-top: 8px;">{{ data_get($invoice, 'package.description') }}</div>
            @endif
        </div>

        <table class="two-col" style="width: 100%; border-collapse: collapse;">
            <tr>
                <td>
                    <div class="panel">
                        <h3>Package Features</h3>
                        <table class="detail-table">
                            <tbody>
                                @foreach(array_slice(data_get($invoice, 'package.features', []), 0, 10) as $feature)
                                    <tr>
                                        <td>{{ data_get($feature, 'label') }}</td>
                                        <td class="right">
                                            @if(data_get($feature, 'enabled'))
                                                <span class="check">Included</span>
                                            @else
                                                <span class="dash">Not included</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </td>
                <td>
                    <div class="panel">
                        <h3>Package Limits</h3>
                        <table class="detail-table">
                            <tbody>
                                @foreach(array_slice(data_get($invoice, 'package.limits', []), 0, 9) as $limit)
                                    <tr>
                                        <td>{{ data_get($limit, 'label') }}</td>
                                        <td class="right">{{ data_get($limit, 'value') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <div class="panel">
            <h2>Selected Add-ons</h2>
            @if(empty(data_get($invoice, 'addons', [])))
                <div class="muted">No paid software add-ons were selected for this checkout.</div>
            @else
                <table class="items-table">
                    <thead>
                        <tr>
                            <th>Add-on</th>
                            <th class="center" style="width: 70px;">Qty</th>
                            <th class="right" style="width: 150px;">Unit Price</th>
                            <th class="right" style="width: 140px;">{{ data_get($invoice, 'totals.recurring_period_label', 'Monthly') }} Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(data_get($invoice, 'addons', []) as $addon)
                            <tr>
                                <td>
                                    <div class="line-title">{{ data_get($addon, 'title') }}</div>
                                    <div class="muted">{{ data_get($addon, 'description') }}</div>
                                    <div class="muted">Status: {{ data_get($addon, 'status') }}</div>
                                </td>
                                <td class="center">{{ data_get($addon, 'quantity') }}</td>
                                <td class="right">{{ data_get($addon, 'unit_amount_label') }}</td>
                                <td class="right">{{ data_get($addon, 'monthly_total_label') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <div class="footer">
            This invoice uses the standard gyms.software billing template. The first recurring package and add-on charge begins after the launch trial unless the subscription is cancelled before that date.
        </div>
    </div>
</body>
</html>
