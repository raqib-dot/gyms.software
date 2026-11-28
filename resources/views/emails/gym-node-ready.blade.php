@extends('emails.layouts.platform')

@php
    $ownerName = trim((string) ($owner->first_name ?: $owner->name ?: 'there'));
    $gymName = trim((string) ($gym->name ?? 'your gym'));
    $supportEmail = (string) config('mail.from.address', 'support@gyms.software');
    $host = (string) (parse_url($loginUrl, PHP_URL_HOST) ?: $loginUrl);
    $origin = (string) (parse_url($loginUrl, PHP_URL_SCHEME) ?: 'https').'://'.$host;
    $resetUrl = $origin.'/forgot-password?surface=gym';
    $memberLoginUrl = $origin.'/member/login';
@endphp

@section('title')
{{ $gymName }} is live
@endsection

@section('preheader')
Hi {{ $ownerName }}. Your gym now runs on its own server{{ $nodeCity !== '' ? ' in '.$nodeCity : '' }}, and your address is working.
@endsection

@section('eyebrow')
Your server is ready
@endsection

@section('heading')
{{ $gymName }} is live
@endsection

@section('intro')
Hi {{ $ownerName }}. Your gym now runs on its own server{{ $nodeCity !== '' ? ' in '.$nodeCity : '' }}, and your address is working.
@endsection

@section('content')
<p style="margin:0 0 14px;font-size:15px;line-height:1.7;color:#1e293b;">
    Sign in here from now on:
</p>
<p style="margin:0 0 18px;">
    <a href="{{ $loginUrl }}" style="display:inline-block;padding:12px 20px;border-radius:10px;background:#1672ec;color:#ffffff;font-weight:700;font-size:14px;text-decoration:none;">Sign in to {{ $gymName }}</a>
</p>
<div style="margin:0 0 18px;padding:14px 16px;border-radius:12px;background:#eff6ff;border:1px solid #bfdbfe;font-size:14px;line-height:1.8;color:#1e293b;">
    Login link: <a href="{{ $loginUrl }}" style="color:#1664cb;text-decoration:none;">{{ $loginUrl }}</a><br>
    Username: <strong>{{ $owner->email }}</strong><br>
    @if(!empty($password))
        Password: <strong style="font-family:Menlo,Consolas,monospace;">{{ $password }}</strong>
    @else
        Password: the one you chose at signup
    @endif
</div>
@if(!empty($password))
    <p style="margin:0 0 12px;font-size:13px;line-height:1.7;color:#475569;">
        This is the password you chose when you signed up. Keep this email somewhere safe, or change the password after you sign in.
    </p>
@else
    <p style="margin:0 0 12px;font-size:13px;line-height:1.7;color:#475569;">
        Forgotten it? Use <a href="{{ $resetUrl }}" style="color:#1664cb;text-decoration:none;">{{ $resetUrl }}</a> to set a new one.
    </p>
@endif
<p style="margin:0;font-size:13px;line-height:1.7;color:#475569;">
    Your members sign in at <a href="{{ $memberLoginUrl }}" style="color:#1664cb;text-decoration:none;">{{ $memberLoginUrl }}</a>.
</p>
@endsection

@section('reason')
Need help? <a href="mailto:{{ $supportEmail }}" style="color:#285d9b;text-decoration:underline;">{{ $supportEmail }}</a>
@endsection
