@extends('emails.layouts.branded')

@section('title')
Confirm your email
@endsection

@section('preheader')
Once confirmed, we will send your private kiosk PIN by email.
@endsection

@section('eyebrow')
{{ $gym->name }} membership
@endsection

@section('heading')
Confirm your email address
@endsection

@section('intro')
Once confirmed, we will send your private kiosk PIN by email.
@endsection

@section('content')
<p style="margin:0 0 14px;font-size:15px;line-height:1.7;color:#526176;">
    Hi {{ $member->first_name ?: 'there' }},
</p>
<p style="margin:0 0 18px;font-size:15px;line-height:1.7;color:#526176;">
    Please confirm this email address to finish protecting your new membership access. Your kiosk PIN will not be shown on the shared registration screen.
</p>
<p style="margin:0 0 22px;">
    <a href="{{ $confirmationUrl }}" style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-size:15px;font-weight:800;padding:13px 18px;border-radius:12px;">
        Confirm email address
    </a>
</p>
<p style="margin:0;font-size:13px;line-height:1.7;color:#65748a;">
    This secure link expires in {{ $expiresInDays }} days. If you did not register at {{ $gym->name }}, you can ignore this email.
</p>
@endsection
