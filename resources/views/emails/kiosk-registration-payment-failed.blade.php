@extends('emails.layouts.branded')

@section('title')
Registration payment update
@endsection

@section('preheader')
Your registration at {{ $gym->name }} is not complete yet.
@endsection

@section('eyebrow')
Registration Payment
@endsection

@section('heading')
Your payment did not complete
@endsection

@section('intro')
Your registration at {{ $gym->name }} is not complete yet.
@endsection

@section('content')
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#526176;">
    We were unable to complete your GoCardless payment setup.
</p>

<div style="border:1px solid #dbeafe;border-radius:12px;padding:14px 16px;background:#eff6ff;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#1672ec;font-weight:700;">What happened</div>
    <p style="margin:10px 0 0 0;font-size:14px;line-height:1.6;color:#172b4d;">{{ $reason }}</p>
</div>

@if(is_string($retryUrl) && trim($retryUrl) !== '')
    <div style="margin-top:20px;">
        <a href="{{ $retryUrl }}"
           style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-size:14px;font-weight:800;padding:12px 18px;border-radius:12px;">
            Continue registration
        </a>
    </div>
@endif

<p style="margin:18px 0 0 0;font-size:13px;line-height:1.6;color:#65748a;">
    If you need help, contact {{ $gym->name }} and mention your email address: {{ $recipientEmail }}.
</p>
@endsection
