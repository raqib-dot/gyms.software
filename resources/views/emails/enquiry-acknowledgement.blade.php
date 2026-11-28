@extends('emails.layouts.platform')

{{-- Anyone can put any address in the contact form, so nothing the visitor
     typed (name or message) is shown here. Only our own wording and the
     reference go out. --}}
@php
    $isRegistrationWaitlist = $isRegistrationWaitlist ?? false;
@endphp

@section('title', $isRegistrationWaitlist ? 'We will email you when registration opens' : 'We have your enquiry')
@section('preheader', $isRegistrationWaitlist ? 'You are on the list. We will email you when registration opens.' : 'Your message has reached our team. We usually reply within one business day.')
@section('eyebrow', $isRegistrationWaitlist ? 'Registration waitlist' : 'Enquiry received')

@section('heading')
    @if($isRegistrationWaitlist)
        Thanks, you&rsquo;re on the list
    @else
        Thanks, we have your message
    @endif
@endsection

@section('intro')
    @if($isRegistrationWaitlist)
        We&rsquo;ll email this address when registration opens. Thank you for your interest in {{ config('app.name', 'Gyms Software') }}.
    @else
        Someone from our team will reply to this email address, usually within one business day.
    @endif
@endsection

@section('content')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;border-spacing:0;">
        <tr>
            <td bgcolor="#f5f8fc" style="padding:20px 22px;background-color:#f5f8fc;border:1px solid #e3eaf3;border-left:3px solid #1672ec;border-radius:8px;">
                <p style="margin:0;color:#65748a;font-size:11px;line-height:1.5;letter-spacing:1.2px;text-transform:uppercase;font-weight:700;">Your reference</p>
                <p style="margin:8px 0 0;color:#172b4d;font-size:20px;line-height:1.4;letter-spacing:0.5px;font-weight:700;">{{ $enquiry->reference() }}</p>
                <p style="margin:8px 0 0;color:#65748a;font-size:12px;line-height:1.75;">
                    {{ $topicLabel }}<br>
                    {{ optional($enquiry->created_at)->format('j M Y, H:i') }}
                </p>
            </td>
        </tr>
    </table>

    <p style="margin:24px 0 0;color:#526176;font-size:13px;line-height:1.75;">
        @if(trim((string) ($replyTo ?? '')) !== '')
            Need to add something? Reply to this email and our team will be happy to help.
        @else
            Need to get in touch? Visit our <a href="{{ rtrim((string) config('app.url'), '/') }}/contact" style="color:#285d9b;text-decoration:underline;">contact page</a> and quote {{ $enquiry->reference() }}.
        @endif
    </p>
@endsection

@section('reason')
    @if($isRegistrationWaitlist)
        You received this email because you asked to be notified when registration opens on {{ config('app.name', 'Gyms Software') }}.
    @else
        You received this email because you contacted {{ config('app.name', 'Gyms Software') }} through our website.
    @endif
@endsection
