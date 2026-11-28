@extends('emails.layouts.platform')

@section('title', 'Reply to your enquiry')
@section('preheader', 'Our team has replied to your enquiry ' . $enquiry->reference() . '.')
@section('eyebrow', 'A message from our team')
@section('heading', 'You have a reply')

@section('intro')
    About <strong style="color:#172b4d;">{{ $enquiry->reference() }}</strong> &mdash; {{ $enquiry->subject }}
@endsection

@section('content')
    <p style="margin:0 0 18px;color:#334155;font-size:15px;line-height:1.75;">
        Hi {{ \Illuminate\Support\Str::before(trim($enquiry->full_name), ' ') ?: $enquiry->full_name }},
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;border-spacing:0;">
        <tr>
            <td bgcolor="#f5f8fc" style="padding:20px 22px;background-color:#f5f8fc;border:1px solid #e3eaf3;border-left:3px solid #1672ec;border-radius:8px;">
                <p style="margin:0;color:#334155;font-size:15px;line-height:1.8;overflow-wrap:anywhere;word-break:break-word;">{!! nl2br(e($enquiryMessage->body)) !!}</p>
            </td>
        </tr>
    </table>
    <p style="margin:24px 0 0;color:#526176;font-size:13px;line-height:1.75;">
        @if(trim((string) ($replyTo ?? '')) !== '')
            Reply to this email to carry on the conversation. Quote {{ $enquiry->reference() }} if you get in touch another way.
        @else
            To continue the conversation, visit our <a href="{{ rtrim((string) config('app.url'), '/') }}/contact" style="color:#285d9b;text-decoration:underline;">contact page</a> and quote {{ $enquiry->reference() }}.
        @endif
    </p>
@endsection

@section('reason')
    You received this email in response to your enquiry with {{ config('app.name', 'Gyms Software') }}.
@endsection
