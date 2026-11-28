@extends('emails.layouts.platform')

@php
    $formatDate = fn (string $date) => \Illuminate\Support\Carbon::parse($date)->format('j M Y');
@endphp

@section('title')
{{ $scheduleName }}
@endsection

@section('preheader')
{{ $formatDate($periodFrom) }} – {{ $formatDate($periodTo) }} · {{ $cadence }}
@endsection

@section('eyebrow')
Scheduled report
@endsection

@section('heading')
{{ $scheduleName }}
@endsection

@section('intro')
{{ $formatDate($periodFrom) }} – {{ $formatDate($periodTo) }} · {{ $cadence }}
@endsection

@section('content')
<table cellpadding="0" cellspacing="0" style="width:100%;max-width:520px;border-collapse:collapse;font-size:14px;">
    @foreach($kpis as $kpi)
        <tr>
            <td style="padding:9px 0;border-bottom:1px solid #e3e8f1;color:#60708a;">
                {{ $kpi['label'] }}
            </td>
            <td style="padding:9px 0;border-bottom:1px solid #e3e8f1;text-align:right;font-weight:700;">
                {{ number_format((float) $kpi['value']) }}
            </td>
            <td style="padding:9px 0 9px 14px;border-bottom:1px solid #e3e8f1;text-align:right;color:#8190a7;font-size:12px;white-space:nowrap;">
                @if($kpi['trendPct'] === null)
                    &mdash;
                @else
                    {{ $kpi['direction'] === 'down' ? '−' : ($kpi['direction'] === 'up' ? '+' : '') }}{{ abs((float) $kpi['trendPct']) }}%
                @endif
            </td>
        </tr>
    @endforeach
</table>

<p style="margin:18px 0 0;font-size:14px;">
    {{ trans_choice('emails.scheduled_report.csv_note', $rowCount, ['count' => number_format($rowCount)]) }}
</p>

@if($filterSummary !== '')
    <p style="margin:6px 0 0;color:#60708a;font-size:13px;">
        {{ __('emails.scheduled_report.filters', ['summary' => $filterSummary]) }}
    </p>
@endif

<p style="margin:20px 0 0;font-size:14px;">
    <a href="{{ $reportUrl }}" style="color:#1672ec;">
        {{ __('emails.scheduled_report.open_report') }}
    </a>
</p>
@endsection

@section('reason')
{{ __('emails.scheduled_report.footer', ['name' => $scheduleName]) }}
@endsection
