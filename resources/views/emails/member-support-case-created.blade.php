@extends('emails.layouts.branded')

@section('title')
New member support case
@endsection

@section('preheader')
Review the case, reply from the gym inbox, and keep the member updated.
@endsection

@section('eyebrow')
Member Support Inbox
@endsection

@section('heading')
A member opened a new support case
@endsection

@section('intro')
Review the case, reply from the gym inbox, and keep the member updated.
@endsection

@section('content')
<div style="border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#65748a;font-weight:700;">Case</div>
    <p style="margin:8px 0 0;font-size:16px;line-height:1.5;color:#172b4d;font-weight:700;">#{{ $ticket->id }} — {{ $ticket->subject }}</p>
    <p style="margin:6px 0 0;font-size:13px;line-height:1.5;color:#4b5563;">Category: {{ ucfirst((string) $ticket->category) }} • Status: {{ str_replace('_', ' ', ucfirst((string) $ticket->status)) }}</p>
</div>

<div style="margin-top:16px;border:1px solid #dbeafe;border-radius:12px;padding:14px 16px;background:#eff6ff;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#1664cb;font-weight:700;">Member message</div>
    <p style="margin:10px 0 0;font-size:14px;line-height:1.7;color:#1f2937;white-space:pre-line;">{{ $supportMessage->body }}</p>
</div>

<div style="margin-top:20px;">
    <a href="{{ $ticketUrl }}"
       style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-size:14px;font-weight:800;padding:12px 18px;border-radius:12px;">
        Open Member Support Inbox
    </a>
</div>
@endsection
