@extends('emails.layouts.branded')

@section('title')
Staff Invitation
@endsection

@section('preheader')
You're invited to join {{ $gym->name }}
@endsection

@section('eyebrow')
Staff Invitation
@endsection

@section('heading')
You're invited to join {{ $gym->name }}
@endsection

@section('intro')
Hi {{ $invitation->first_name ?? 'there' }},
@endsection

@section('content')
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.5;color:#526176;">
    You’ve been invited to join <strong>{{ $gym->name }}</strong> staff.
    Accept the invite using the secure link below before it expires.
</p>

<div style="border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;">
    <div style="font-size:13px;color:#65748a;font-weight:700;letter-spacing:.08em;text-transform:uppercase;">Invite details</div>
    <div style="margin-top:10px;font-size:14px;color:#172b4d;">
        <div><strong>Email:</strong> {{ $invitation->email }}</div>
        <div style="margin-top:6px;"><strong>Role:</strong> {{ $invitation->role_display ?? ucfirst(str_replace('_', ' ', (string) $invitation->role)) }}</div>
        <div style="margin-top:6px;"><strong>Expires:</strong> {{ $expiresAt->format('M j, Y g:i A') }}</div>
    </div>
</div>

<div style="margin-top:18px;">
    <a href="{{ $acceptUrl }}"
       style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-weight:800;font-size:14px;padding:12px 16px;border-radius:12px;">
        Accept invitation
    </a>
</div>

<p style="margin:18px 0 0 0;font-size:13px;line-height:1.5;color:#65748a;">
    If you weren’t expecting this invitation, you can ignore this email. After accepting, sign in at {{ $loginUrl }}.
</p>
@endsection
