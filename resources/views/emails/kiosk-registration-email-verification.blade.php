@extends('emails.layouts.branded')

@section('title')
Verify your email
@endsection

@section('preheader')
Tap the button and the screen at the gym will carry on by itself.
@endsection

@section('eyebrow')
{{ $gym->name }}
@endsection

@section('heading')
Verify your email address
@endsection

@section('intro')
Tap the button and the screen at the gym will carry on by itself.
@endsection

@section('content')
<p style="margin:0 0 18px;font-size:15px;line-height:1.7;color:#526176;">
    You are signing up at {{ $gym->name }}. Tap the button below to confirm this is your email address, then go back to the screen.
</p>
<p style="margin:0 0 22px;">
    <a href="{{ $verificationUrl }}" style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-size:15px;font-weight:800;padding:13px 18px;border-radius:12px;">
        Verify my email
    </a>
</p>
<p style="margin:0;font-size:13px;line-height:1.7;color:#65748a;">
    This link works for {{ $expiresInMinutes }} minutes. If you are not signing up at {{ $gym->name }}, you can ignore this email — nothing has been created.
</p>
@endsection
