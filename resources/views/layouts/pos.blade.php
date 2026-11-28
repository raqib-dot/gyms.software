<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@php
    /**
     * The till has its own layout for one reason: layouts/app.blade.php wraps
     * the page in <main class="app-page … p-4 … overflow-x-hidden">, and a till
     * is full-bleed. Inherited padding leaves a gutter round the register and
     * the overflow clip cuts its modals off. Same call the kiosk made.
     *
     * The body attributes come from the controller, not from this file: the
     * register reads several of them (the offline endpoints, the token, the
     * screensaver) and their names are the client's contract.
     */
    $posBodyAttributes = is_array($posBodyAttributes ?? null) ? $posBodyAttributes : [];
@endphp
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <x-seo-meta
        :title="trim(($register->name ?? 'Till') . ' · ' . ($gym->name ?? config('app.name')))"
        description="Point of sale register."
        :noindex="true"
    />

    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="theme-color" content="#020617">

    @vite([
        'resources/css/pos-register.css',
        'resources/css/pos-register-react.css',
        'resources/js/pos-register/index.jsx',
    ])

    <script @cspNonce>
        // Paint the cashier's last theme straight away. The register writes
        // body[data-theme] itself once it boots; without this the till flashes
        // the other theme for the length of the bundle download.
        (function () {
            try {
                var stored = window.localStorage.getItem('pos.register.theme');
                document.documentElement.dataset.posInitialTheme = (stored === 'light' || stored === 'dark') ? stored : 'dark';
            } catch (e) {
                document.documentElement.dataset.posInitialTheme = 'dark';
            }
        })();
    </script>

    <style>
        /* A till fills the screen and never scrolls the page itself; the
           panels inside it do their own scrolling. */
        html, body {
            height: 100%;
            margin: 0;
            overflow: hidden;
            touch-action: manipulation;
        }

        #pos-register-root {
            height: 100%;
        }
    </style>

    @stack('head')
</head>
<body
    data-theme="dark"
    @foreach ($posBodyAttributes as $attribute => $value)
        {{ $attribute }}="{{ $value }}"
    @endforeach
>
    @yield('content')

    <script @cspNonce>
        // Apply the theme the head script worked out, now that <body> exists.
        (function () {
            try {
                var theme = document.documentElement.dataset.posInitialTheme;
                if (theme === 'light' || theme === 'dark') {
                    document.body.setAttribute('data-theme', theme);
                }
            } catch (e) { /* the register sets it again on boot */ }
        })();
    </script>

    @stack('scripts')
</body>
</html>
