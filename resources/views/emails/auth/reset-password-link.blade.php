@extends('emails.layouts.branded')

@php
    $accountBrand = $emailBrand ?? app(\App\Services\EmailBranding::class)->forView(get_defined_vars());
@endphp

@section('title')
Password reset
@endsection

@section('preheader')
A password reset request was received for your {{ $accountBrand['name'] }} account.
@endsection

@section('eyebrow')
Account Security
@endsection

@section('heading')
Reset your password
@endsection

@section('intro')
A password reset request was received for your {{ $accountBrand['name'] }} account.
@endsection

@section('content')
<p style="margin:0 0 14px;font-size:15px;line-height:1.7;color:#334155;">
    Click the secure button below to choose a new password.
</p>

<p style="margin:0 0 20px;">
    <a href="{{ $resetUrl }}" style="display:inline-block;padding:12px 18px;border-radius:10px;background:#1672ec;color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;">
        Reset Password
    </a>
</p>

<p style="margin:0 0 12px;font-size:13px;line-height:1.7;color:#475569;">
    This link expires in <strong>{{ $expiryMinutes }} minutes</strong> ({{ $expiresAt->format('H:i T') }}).
</p>

<p style="margin:0;font-size:12px;line-height:1.7;color:#64748b;">
    If you did not request a reset, you can ignore this email.
</p>
@endsection
