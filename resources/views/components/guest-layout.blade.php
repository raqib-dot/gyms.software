@props([
    'title' => null,
    'description' => null,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth lg:overflow-x-hidden">
<head>
    <script @cspNonce>
        // Immediate theme application to prevent FOUC on guest-auth flows
        if (localStorage.theme === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <x-seo-meta
        :title="$title ?? config('app.name', 'Gyms Software')"
        :description="$description ?? 'Sign in to your gym management dashboard to manage memberships, track attendance, schedule classes and more.'"
        :noindex="true"
    />

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|plus-jakarta-sans:600,700,800" rel="stylesheet" />

    <!-- Assets (Vite) -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <!-- Alpine.js for interactive components (auth screens sometimes use it) -->
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <!-- Page-specific head content -->
    @stack('head')
</head>
<body class="bg-neutral-50 text-neutral-900 antialiased overflow-x-hidden dark:bg-neutral-950 dark:text-neutral-100">
    <main id="main-content" class="min-h-screen flex flex-col items-center justify-center p-4 sm:p-6 bg-neutral-50 dark:bg-neutral-900">
        <div class="w-full max-w-md">
            <div class="flex justify-center mb-8">
                <a href="/" class="block transform hover:scale-105 transition-transform duration-200">
                    @php
                        $defaultLogoRelativePath = 'images/logo-black.png';
                        $defaultLogoAbsolutePath = public_path($defaultLogoRelativePath);

                        $defaultLogoVersion = is_file($defaultLogoAbsolutePath) ? filemtime($defaultLogoAbsolutePath) : null;
                        $defaultLogoSrc = asset($defaultLogoRelativePath) . ($defaultLogoVersion ? ('?v=' . $defaultLogoVersion) : '');
                    @endphp

                    <img
                        src="{{ $defaultLogoSrc }}"
                        alt="{{ config('app.name', 'Gyms Software') }}"
                        class="h-12 w-auto dark:hidden"
                    />
                    <img
                        src="{{ asset('images/logo-white.png') }}?v={{ filemtime(public_path('images/logo-white.png')) }}"
                        alt=""
                        aria-hidden="true"
                        class="hidden h-12 w-auto dark:block"
                    />
                </a>
            </div>

            <div class="card shadow-xl border-neutral-200/60 dark:border-neutral-800 bg-white/80 backdrop-blur-xl dark:bg-neutral-800/80">
                <div class="card-body p-8">
                    @include('layouts.partials.flash-messages')
                    {{ $slot }}
                </div>
            </div>

            <div class="mt-8 text-center text-xs text-neutral-500 dark:text-neutral-400">
                &copy; {{ date('Y') }} {{ config('app.name', 'Gyms Software') }}. All rights reserved.
            </div>
        </div>
    </main>

    @stack('scripts')
</body>
</html>
