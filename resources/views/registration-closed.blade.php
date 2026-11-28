<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    @php($message = $message ?? app(\App\Services\SignupAvailabilityService::class)->closedMessage())
    <title>Signups closed — {{ config('app.name', 'gyms.software') }}</title>
    <x-google-analytics />
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="antialiased font-sans bg-white dark:bg-neutral-950" style="margin:0;padding:0;">
    <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:2rem;">
        <div style="width:100%;max-width:480px;text-align:center;">
            <a href="{{ route('home') }}">
                <img src="{{ asset('images/logo-black.png') }}" alt="Gyms Software" style="display:block;margin:0 auto 1.5rem;height:48px;width:auto;">
            </a>

            <h1 style="margin:0 0 .75rem;font-size:1.75rem;font-weight:800;letter-spacing:-.02em;color:#0f172a;">{{ $heading ?? 'We are not taking new signups right now' }}</h1>
            @if(strcasecmp(trim($message), 'Notify me when registration is open') !== 0)
                <p style="margin:0 0 1.5rem;color:#64748b;">{{ $message }}</p>
            @endif
            <div style="margin:0 0 2rem;">
                <x-registration-waitlist-button />
            </div>

            <p style="margin:0;font-size:.875rem;color:#64748b;">
                Already have a gym with us?
                <a href="{{ route('gym.login') }}" style="color:#006bff;text-decoration:none;font-weight:600;">Sign in</a>
            </p>
            <p style="margin:.5rem 0 0;font-size:.875rem;color:#64748b;">
                Want to talk to us in the meantime?
                <a href="{{ route('contact') }}" style="color:#006bff;text-decoration:none;font-weight:600;">Get in touch</a>
            </p>
        </div>
    </div>
    @include('marketing.partials.registration-waitlist')
</body>
</html>
