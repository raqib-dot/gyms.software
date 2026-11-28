<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Terminal locked</title>

    <x-seo-meta
        :title="($gym->name ?? config('app.name')) . ' - Terminal locked'"
        :description="'This kiosk terminal is locked.'"
        :noindex="true"
    />

    {{-- The lock gate is plain server-rendered HTML: it never mounts the React
         kiosk, so it only needs the kiosk stylesheet. --}}
    @vite(['resources/css/kiosk.css'])
</head>
<body class="kiosk-bg min-h-screen text-white antialiased">
    <main class="grid min-h-screen place-items-center px-6 py-10">
        <div class="w-full max-w-md text-center">
            <h1 class="text-4xl font-bold mb-4">Terminal locked</h1>

            <p class="text-lg text-white/80 mb-6">
                Enter the kiosk secret to unlock this terminal.
            </p>

            @if(!empty($invalidSecret))
                <div class="mb-5 rounded-xl border border-red-400/40 bg-red-500/15 px-4 py-3 text-sm text-red-100">
                    Invalid secret. Please try again.
                </div>
            @endif

            <form method="GET" action="{{ request()->url() }}" class="space-y-4">
                @foreach(request()->except('secret') as $key => $value)
                    @if(is_scalar($value))
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endif
                @endforeach

                <input
                    type="password"
                    name="secret"
                    required
                    autofocus
                    placeholder="Kiosk secret"
                    class="block w-full rounded-xl border border-white/20 bg-white/10 px-4 py-3 text-white placeholder-white/50 focus:border-white/40 focus:ring-0"
                />

                <button type="submit" class="btn-primary w-full kiosk-btn">
                    Unlock
                </button>

                <div class="text-sm text-white/60">
                    Ask a staff member for the kiosk secret. QR codes intentionally do not include it.
                </div>
            </form>

            <div class="kiosk-powered-by mt-10" aria-label="Powered by {{ config('app.name', 'Gyms Software') }}">
                <span class="kiosk-powered-by__label">Powered by</span>
                <img src="{{ asset('images/logo-black.png') }}?v={{ filemtime(public_path('images/logo-black.png')) }}"
                     alt="{{ config('app.name', 'Gyms Software') }}"
                     class="kiosk-powered-by__logo">
            </div>
        </div>
    </main>

    {{-- The pill's styles live in kiosk-surface.css, shared with the React
         kiosk's <KioskPoweredBy /> so every kiosk page carries one brand mark. --}}
</body>
</html>
