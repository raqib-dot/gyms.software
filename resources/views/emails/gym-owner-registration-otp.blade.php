@extends('emails.layouts.platform')

@section('title')
Verify your email
@endsection

@section('preheader')
Your setup is almost ready. Enter this one-time code in the registration wizard.
@endsection

@section('eyebrow')
Secure Verification
@endsection

@section('heading')
Confirm your email to continue
@endsection

@section('intro')
Your setup is almost ready. Enter this one-time code in the registration wizard.
@endsection

@section('content')
<div style="margin-bottom:18px;font-size:15px;line-height:1.6;color:#334155;">
    Verification code:
</div>

<div style="display:inline-block;padding:16px 22px;border-radius:14px;background:#f8fbff;border:1px solid #c9dcff;color:#10233f;font-size:36px;font-weight:900;letter-spacing:0.22em;">
    {{ $otpCode }}
</div>

<p style="margin:18px 0 0;font-size:13px;line-height:1.7;color:#64748b;">
    This code expires in {{ $expiresInMinutes }} minutes. For your security, never share this code.
</p>
@endsection
