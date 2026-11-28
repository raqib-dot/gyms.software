<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth lg:overflow-x-hidden">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @hasSection('seo')
        @yield('seo')
    @else
        <x-seo-meta
            :title="View::yieldContent('title') ?: config('app.name', 'Gyms.Software')"
            :description="__('marketing.public_layout.default_seo_description')"
        />
    @endif

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />

    @include('marketing.partials.page-styles')

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    @stack('head')
</head>
<body class="gs-page mk-shell antialiased font-sans{{ ($marketingDefaultTheme ?? '') === 'light' ? ' gs-light' : '' }}" data-marketing="true" @if($marketingFeaturePage ?? false) data-feature-page="true" @endif @if(isset($marketingDefaultTheme)) data-theme="{{ $marketingDefaultTheme }}" @endif>
    <a href="#main-content" class="sr-only focus:not-sr-only focus:absolute focus:top-4 focus:left-4 btn btn-primary z-50">
        {{ __('marketing.public_layout.skip_to_main') }}
    </a>

    @include('marketing.partials.navigation')

    <main id="main-content">
        {{-- The nav is fixed, so an unwrapped banner renders edge to edge with its
             first lines behind the header. Only reserve the space when one shows. --}}
        @if ($errors->any() || session()->hasAny(['status', 'message', 'success', 'error', 'warning', 'info']))
            <div class="mx-auto max-w-6xl px-6 pt-28 lg:px-8">
                @include('layouts.partials.flash-messages')
            </div>
        @endif

        @yield('content')
    </main>

    @include('marketing.partials.footer')

    @stack('scripts')
</body>
</html>
