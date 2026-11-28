<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php($page = $page ?? app(\App\Services\MaintenanceModeService::class)->pagePayload())
    <title>Maintenance — {{ config('app.name', 'gyms.software') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @vite(['resources/css/app.css'])
</head>
<body class="antialiased font-sans bg-white dark:bg-neutral-950" style="margin:0;padding:0;">
    <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:2rem;">
        <div style="width:100%;max-width:480px;text-align:center;">
            @if($page['show_branding'] ?? true)
            <img src="{{ asset('images/logo-black.png') }}" alt="Gyms Software" style="display:block;margin:0 auto 1.5rem;height:48px;width:auto;">
            @endif

            <h1 style="margin:0 0 .5rem;font-size:1.75rem;font-weight:800;letter-spacing:-.02em;color:#0f172a;">{{ $page['title'] ?? "We'll be back shortly" }}</h1>
            @if(!empty($page['headline']))
            <p style="margin:0 0 .75rem;font-size:.9375rem;font-weight:700;color:#006bff;">{{ $page['headline'] }}</p>
            @endif
            <p style="margin:0 0 2rem;font-size:1rem;line-height:1.6;color:#64748b;">{{ $page['message'] ?? 'The site is temporarily offline for scheduled maintenance. Check back later.' }}</p>

            @if(!empty($page['estimated_return']))
            <p style="font-size:.8125rem;color:#94a3b8;">
                Estimated return: {{ $page['estimated_return'] }}
            </p>
            @endif

            @if(!empty($page['support_email']) || !empty($page['status_url']))
            <p style="margin:1.25rem 0 0;font-size:.8125rem;color:#94a3b8;">
                @if(!empty($page['support_email']))
                    Need help? <a href="mailto:{{ $page['support_email'] }}" style="color:#006bff;text-decoration:none;">{{ $page['support_email'] }}</a>
                @endif
                @if(!empty($page['support_email']) && !empty($page['status_url']))
                    &middot;
                @endif
                @if(!empty($page['status_url']))
                    <a href="{{ $page['status_url'] }}" style="color:#006bff;text-decoration:none;">Status page</a>
                @endif
            </p>
            @endif
        </div>
    </div>
</body>
</html>
