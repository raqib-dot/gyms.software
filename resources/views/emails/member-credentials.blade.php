@extends('emails.layouts.branded')

@section('title')
Member credentials
@endsection

@section('preheader')
Use these details to sign in online and check in at {{ $gym->name }}.
@endsection

@section('eyebrow')
{{ $gym->name }} Member Access
@endsection

@section('heading')
Your sign-in details are ready
@endsection

@section('intro')
Use these details to sign in online and check in at {{ $gym->name }}.
@endsection

@section('content')
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#526176;">
    Hi {{ $member->first_name ?: 'there' }},
</p>

<div style="border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#65748a;font-weight:700;">Credentials</div>
    <div style="margin-top:10px;font-size:14px;color:#172b4d;line-height:1.7;">
        <div><strong>Email:</strong> {{ $member->email }}</div>
        <div><strong>Temporary password:</strong> {{ $tempPassword }}</div>
        @if(is_string($pinCode) && trim($pinCode) !== '')
            <div><strong>Member PIN:</strong> {{ $pinCode }}</div>
        @endif
        <div><strong>Member number:</strong> {{ $member->member_number ?: 'N/A' }}</div>
    </div>
</div>

<div style="margin-top:16px;border:1px solid #dbeafe;border-radius:12px;padding:14px 16px;background:#eff6ff;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#1664cb;font-weight:700;">Sign-in QR code</div>
    @if(isset($message) && is_string($signInQrPng ?? null) && $signInQrPng !== '')
        <div style="margin-top:10px;padding:8px;display:inline-block;background:#ffffff;border:1px solid #bfdbfe;border-radius:12px;">
            <img src="{{ $message->embedData($signInQrPng, 'sign-in-qr.png', 'image/png') }}" alt="Sign-in QR code" width="160" height="160" style="display:block;width:160px;height:160px;">
        </div>
    @elseif(is_string($signInQrSvg) && trim($signInQrSvg) !== '')
        <div style="margin-top:10px;padding:8px;display:inline-block;background:#ffffff;border:1px solid #bfdbfe;border-radius:12px;">
            {!! $signInQrSvg !!}
        </div>
    @endif
    @if(is_string($pinCode) && trim($pinCode) !== '')
        <p style="margin:10px 0 0 0;font-size:13px;line-height:1.6;color:#1f2937;">
            You can also use your PIN at the kiosk if QR scanning is unavailable.
        </p>
    @endif
</div>

<div style="margin-top:20px;">
    <a href="{{ $loginUrl }}"
       style="display:inline-block;background:#1672ec;color:#ffffff;text-decoration:none;font-size:14px;font-weight:800;padding:12px 18px;border-radius:12px;">
        Sign in to your account
    </a>
</div>

<p style="margin:18px 0 0 0;font-size:13px;line-height:1.6;color:#65748a;">
    For security, you will be asked to change your password after your first login.
</p>
@endsection
