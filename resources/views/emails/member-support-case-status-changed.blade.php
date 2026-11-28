@extends('emails.layouts.branded')

@section('title')
{{ $title }}
@endsection

@section('preheader')
{{ $statusMessage }}
@endsection

@section('eyebrow')
Member Support
@endsection

@section('heading')
{{ $title }}
@endsection

@section('intro')
{{ $statusMessage }}
@endsection

@section('content')
<div style="border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#65748a;font-weight:700;">Case</div>
    <p style="margin:8px 0 0;font-size:16px;line-height:1.5;color:#172b4d;font-weight:700;">#{{ $ticket->id }} — {{ $ticket->subject }}</p>
    <p style="margin:6px 0 0;font-size:13px;line-height:1.5;color:#4b5563;">Current status: {{ str_replace('_', ' ', ucfirst((string) $ticket->status)) }}</p>
</div>

<div style="margin-top:20px;">
    <a href="{{ $ticketUrl }}"
       style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-size:14px;font-weight:800;padding:12px 18px;border-radius:12px;">
        Open Support Case
    </a>
</div>
@endsection
