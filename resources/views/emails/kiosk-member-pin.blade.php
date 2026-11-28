@extends('emails.layouts.branded')

@section('title')
Your kiosk PIN
@endsection

@section('preheader')
Use this private PIN or the attached QR code when signing in at the gym kiosk.
@endsection

@section('eyebrow')
{{ $gym->name }} secure access
@endsection

@section('heading')
Your kiosk PIN is ready
@endsection

@section('intro')
Use this private PIN or the attached QR code when signing in at the gym kiosk.
@endsection

@section('content')
<p style="margin:0 0 14px;font-size:15px;line-height:1.7;color:#526176;">
    Hi {{ $member->first_name ?: 'there' }},
</p>
<div style="margin:0 0 18px;border:1px solid #dbeafe;border-radius:14px;background:#eff6ff;padding:18px;text-align:center;">
    <div style="font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#1664cb;font-weight:800;">Your private PIN</div>
    <div style="margin-top:8px;font-size:42px;letter-spacing:.18em;color:#10233f;font-weight:900;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,'Liberation Mono','Courier New',monospace;">{{ $pinCode }}</div>
</div>
<p style="margin:0;font-size:13px;line-height:1.7;color:#65748a;">
    Keep this PIN private. Staff will never ask you to say it out loud at the kiosk.
</p>

@if(is_string($signInQrSvg) && trim($signInQrSvg) !== '')
    <div style="margin:18px 0 0;border:1px solid #dbeafe;border-radius:14px;background:#eff6ff;padding:18px;text-align:center;">
        <div style="font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#1664cb;font-weight:800;">Sign-in QR code</div>
        <div style="margin-top:12px;padding:10px;display:inline-block;background:#ffffff;border:1px solid #bfdbfe;border-radius:12px;">
            {!! $signInQrSvg !!}
        </div>
        <p style="margin:12px 0 0;font-size:13px;line-height:1.7;color:#526176;">
            The same QR code is attached to this email so it can be saved or printed.
        </p>
    </div>
@endif
@endsection
