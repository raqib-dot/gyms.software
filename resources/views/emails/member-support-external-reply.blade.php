@extends('emails.layouts.branded')

@section('title')
Reply from {{ $gymName }}
@endsection

@section('preheader')
A gym team member has responded to your enquiry.
@endsection

@section('eyebrow')
Gym Enquiry
@endsection

@section('heading')
You have a reply from {{ $gymName }}
@endsection

@section('intro')
A gym team member has responded to your enquiry.
@endsection

@section('content')
<div style="border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#65748a;font-weight:700;">Enquiry</div>
    <p style="margin:8px 0 0;font-size:16px;line-height:1.5;color:#172b4d;font-weight:700;">#{{ $ticket->id }} — {{ $ticket->subject }}</p>
</div>

<div style="margin-top:16px;border:1px solid #dbeafe;border-radius:12px;padding:14px 16px;background:#eff6ff;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#1664cb;font-weight:700;">Gym reply</div>
    <p style="margin:10px 0 0;font-size:14px;line-height:1.7;color:#1f2937;white-space:pre-line;">{{ $supportMessage->body }}</p>
</div>

@if(!empty($linkedFiles))
<div style="margin-top:16px;border:1px solid #e3e9f1;border-radius:12px;padding:14px 16px;background:#f8fafc;">
    <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#65748a;font-weight:700;">Files to download</div>
    <p style="margin:8px 0 0;font-size:14px;line-height:1.7;color:#1f2937;">{{ count($linkedFiles) === 1 ? 'This file was too big to attach to this email. Use the link to download it.' : 'These files were too big to attach to this email. Use the links to download them.' }}</p>
    @foreach($linkedFiles as $linkedFile)
    <p style="margin:6px 0 0;font-size:14px;line-height:1.7;"><a href="{{ $linkedFile['url'] }}" style="color:#1664cb;font-weight:700;">{{ $linkedFile['name'] }}</a></p>
    @endforeach
</div>
@endif

<p style="margin:18px 0 0;font-size:13px;line-height:1.6;color:#65748a;">
    If you need anything else, reply to this email and the gym will follow up with you.
</p>
@endsection
