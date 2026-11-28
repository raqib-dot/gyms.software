@extends('emails.layouts.branded')

@section('title')
Verification code
@endsection

@section('preheader')
Use this code to continue your kiosk registration at {{ $gym->name }}.
@endsection

@section('eyebrow')
{{ $gym->name }} Verification
@endsection

@section('heading')
Confirm your email address
@endsection

@section('intro')
Use this code to continue your kiosk registration at {{ $gym->name }}.
@endsection

@section('content')
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#526176;">
    Enter the verification code below on the kiosk:
</p>

<div style="display:inline-block;padding:14px 18px;border:1px solid #d1d5db;border-radius:12px;background:#f8fafc;font-size:34px;letter-spacing:0.2em;font-weight:800;color:#172b4d;">
    {{ $otpCode }}
</div>

<p style="margin:16px 0 0 0;font-size:13px;line-height:1.6;color:#65748a;">
    This code expires in {{ $expiresInMinutes }} minutes. If you did not request this, you can ignore this message.
</p>
@endsection
