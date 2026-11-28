@extends('emails.layouts.branded')

@section('title', $subject ?: $greeting)
@section('preheader', strip_tags((string) ($introLines[0] ?? $subject)))
@section('heading', $subject ?: ($greeting ?: __('Hello!')))

@section('content')
    @if($greeting)
        <p style="margin:22px 0 16px;color:#172b4d;font-size:16px;line-height:1.7;font-weight:600;">{{ $greeting }}</p>
    @endif
    @foreach($introLines as $line)
        @include('emails.partials.notification-line', ['line' => $line])
    @endforeach
    @isset($actionText)
        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0;border-spacing:0;">
            <tr><td bgcolor="#1672ec" style="border-radius:8px;background-color:#1672ec;">
                <a href="{{ $actionUrl }}" style="display:inline-block;padding:14px 22px;border:1px solid #1672ec;border-radius:8px;color:#ffffff;font-size:14px;line-height:1.5;font-weight:700;text-decoration:none;">{{ $actionText }}</a>
            </td></tr>
        </table>
    @endisset
    @foreach($outroLines as $line)
        @include('emails.partials.notification-line', ['line' => $line])
    @endforeach
@endsection

@if($salutation)
    @section('salutation')
        @include('emails.partials.notification-line', ['line' => $salutation])
    @endsection
@endif

{{-- Under the sign-off, as in Laravel's own layout. --}}
@isset($actionText)
    @section('subcopy')
        <p style="margin:26px 0 0;padding-top:20px;border-top:1px solid #e3e9f1;color:#65748a;font-size:12px;line-height:1.75;">
            {{ __("If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:", ['actionText' => $actionText]) }}<br>
            <a href="{{ $actionUrl }}" style="color:#285d9b;text-decoration:underline;word-break:break-all;overflow-wrap:anywhere;">{{ $displayableActionUrl }}</a>
        </p>
    @endsection
@endisset
