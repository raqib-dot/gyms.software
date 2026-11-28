@extends('emails.layouts.branded')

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
<p style="margin:0 0 6px;font-size:14px;">
    The attached CSV holds the {{ $reportTitle }} for {{ $gymName }} covering the period above.
</p>

<p style="margin:20px 0 0;font-size:14px;">
    <a href="{{ $reportUrl }}" style="color:#1672ec;">
        Open the reports page
    </a>
</p>
@endsection

@section('reason')
You are receiving this because "{{ $scheduleName }}" is set to email this report on a schedule. Manage or delete it from the reports page.
@endsection
