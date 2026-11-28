<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth lg:overflow-x-hidden">
<head>
    <script @cspNonce>
        // Immediate theme application to prevent FOUC
        const __safeStorage = (() => {
            try {
                return window.localStorage;
            } catch (e) {
                return null;
            }
        })();

        const __storageGet = (key) => {
            if (!__safeStorage) {
                return null;
            }

            try {
                return __safeStorage.getItem(key);
            } catch (e) {
                return null;
            }
        };

        const __storageRemove = (key) => {
            if (!__safeStorage) {
                return;
            }

            try {
                __safeStorage.removeItem(key);
            } catch (e) {
                // Ignore storage failures.
            }
        };

        const __storedTheme = __storageGet('theme');
        const __prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

        if (__storedTheme === 'dark' || (__storedTheme === null && __prefersDark)) {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }

        // Keep desktop sidebar forced open as a hard-fallback for stale client state/CSS bundles.
        document.documentElement.classList.add('sidebar-force-open');
        document.documentElement.classList.remove('sidebar-collapsed');
        __storageRemove('dashboard.sidebar.collapsed');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @hasSection('seo')
        @yield('seo')
    @else
        @php
            // Signed-out pages on a gym's own host are titled with the gym's name, not the platform's.
            $guestHostContext = app()->bound(\App\Support\TenantHostContext::class)
                ? app(\App\Support\TenantHostContext::class)
                : null;
            $guestSiteName = (! auth()->check() || ($forceGuestLayout ?? false)) && $guestHostContext?->isTenantHost()
                ? $guestHostContext->gym->name
                : null;
        @endphp
        <x-seo-meta
            :title="View::yieldContent('title') ?: 'Gym Management'"
            :site-name="$guestSiteName"
            description="Manage your gym operations efficiently with our comprehensive platform. Track memberships, schedule classes, process payments, and analyze your business performance."
            :noindex="true"
        />
    @endif

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />

    <!-- Assets (Vite) -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <script @cspNonce>
        window.__appBundleReady = false;
        window.__startAlpine = null;
        window.__alpineStarted = false;
        window.__startDeferredAlpine = function () {
            if (window.__alpineStarted) {
                return;
            }

            if (!window.__appBundleReady || typeof window.__startAlpine !== 'function') {
                return;
            }

            window.__alpineStarted = true;
            const startAlpine = window.__startAlpine;
            window.__startAlpine = null;
            startAlpine();
        };
        window.deferLoadingAlpine = function (startAlpine) {
            window.__startAlpine = startAlpine;
            window.__startDeferredAlpine();
        };
    </script>

    <!-- Alpine.js for interactive components -->
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <!-- Page-specific head content -->
    @stack('head')

    <!--
        Sidebar/layout hard fallback.

        Production can occasionally serve a stale built CSS bundle or miss the generated utility
        that offsets the fixed sidebar. This keeps the authenticated shell from ever rendering
        underneath the sidebar, even if `public/build/assets/*.css` is out of date.

        NOTE: This is intentionally placed at the end of <head> so it wins the cascade.
    -->
    <style>
        :root {
            --layout-sidebar-width: 17.5rem;
            --sidebar-brand-header-height: 9.75rem;
        }

        html.sidebar-collapsed {
            --layout-sidebar-width: 0rem;
        }

        #app-shell { margin-left: 0 !important; width: 100% !important; padding-left: 0 !important; }
        @media (min-width: 1024px) {
            #app-shell {
                margin-left: var(--layout-sidebar-width) !important;
                width: calc(100% - var(--layout-sidebar-width)) !important;
                padding-left: 0 !important;
                transition: margin-left 220ms ease, width 220ms ease;
            }

            #sidebar-collapse-toggle {
                display: none !important;
            }

            html.sidebar-force-open {
                --layout-sidebar-width: 17.5rem !important;
            }

            html.sidebar-force-open #sidebar {
                translate: 0 0 !important;
                transform: translateX(0) !important;
            }

            html.sidebar-collapsed #sidebar {
                translate: -100% 0 !important;
                transform: translateX(-100%) !important;
            }

            html:not(.sidebar-collapsed) #sidebar {
                translate: 0 0 !important;
                transform: translateX(0) !important;
            }
        }

        /*
            Dark-mode visual fallback for environments serving stale utility CSS.
            Theme state can flip correctly while utility dark classes are missing
            from the active bundle. These styles keep dark mode polished and sleek.
        */
        html.dark {
            color-scheme: dark;
        }

        html.dark body {
            background: #0a0a0a !important;
            color: #e6eaf2 !important;
        }

        html.dark .bg-white,
        html.dark .card,
        html.dark .bg-gray-800,
        html.dark .bg-neutral-900 {
            background: linear-gradient(180deg, rgba(20, 27, 39, 0.92), rgba(13, 19, 30, 0.96)) !important;
            color: #e6eaf2 !important;
            border-color: #2b3648 !important;
            box-shadow:
                0 10px 30px -18px rgba(2, 6, 23, 0.75),
                inset 0 1px 0 rgba(148, 163, 184, 0.08) !important;
        }

        html.dark .bg-neutral-50,
        html.dark .bg-neutral-100,
        html.dark .bg-gray-50,
        html.dark .bg-gray-700,
        html.dark .bg-gray-700\/50 {
            background-color: rgba(22, 30, 44, 0.72) !important;
        }

        html.dark .bg-amber-50,
        html.dark .bg-amber-100,
        html.dark .bg-warning-50,
        html.dark .bg-warning-100 {
            background-color: rgba(120, 53, 15, 0.28) !important;
        }

        html.dark .border-neutral-200,
        html.dark .border-neutral-300,
        html.dark .border-gray-100,
        html.dark .border-gray-200,
        html.dark .border-gray-700 {
            border-color: #2b3648 !important;
        }

        html.dark .border-amber-100,
        html.dark .border-amber-200,
        html.dark .border-amber-300,
        html.dark .border-warning-100,
        html.dark .border-warning-200 {
            border-color: rgba(217, 119, 6, 0.46) !important;
        }

        html.dark .text-neutral-900,
        html.dark .text-neutral-800,
        html.dark .text-neutral-700,
        html.dark .text-gray-900,
        html.dark .text-gray-800 {
            color: #f8fafc !important;
        }

        html.dark .text-neutral-600,
        html.dark .text-neutral-500,
        html.dark .text-gray-600,
        html.dark .text-gray-500,
        html.dark .text-gray-400 {
            color: #aab4c5 !important;
        }

        html.dark .text-amber-900,
        html.dark .text-amber-800,
        html.dark .text-amber-700,
        html.dark .text-warning-900,
        html.dark .text-warning-800,
        html.dark .text-warning-700 {
            color: #fde68a !important;
        }

        html.dark .text-amber-600,
        html.dark .text-amber-500,
        html.dark .text-amber-400,
        html.dark .text-warning-600,
        html.dark .text-warning-500 {
            color: #fbbf24 !important;
        }

        html.dark input,
        html.dark select,
        html.dark textarea,
        html.dark .form-input,
        html.dark .input {
            background-color: rgba(15, 23, 35, 0.96) !important;
            color: #e6eaf2 !important;
            border-color: #344256 !important;
        }

        html.dark input::placeholder,
        html.dark textarea::placeholder {
            color: #7f8aa0 !important;
        }

        html.dark .hover\:bg-neutral-100:hover,
        html.dark .hover\:bg-gray-50:hover,
        html.dark .hover\:bg-gray-700:hover,
        html.dark .dark\:hover\:bg-gray-700:hover {
            background-color: rgba(34, 48, 69, 0.75) !important;
        }

        html.dark .hover\:text-neutral-900:hover,
        html.dark .hover\:text-gray-900:hover {
            color: #ffffff !important;
        }

        /*
            Header dark-mode fallback (authenticated backend only).
            Ensures dark glass styling remains readable even when utility dark variants are stale.
        */
        html.dark body[data-user-role="software_admin"] .app-topbar,
        html.dark body[data-user-role="gym_owner"] .app-topbar {
            border-bottom-color: rgba(148, 163, 184, 0.24) !important;
            background: linear-gradient(180deg, rgba(8, 13, 24, 0.9) 0%, rgba(10, 16, 29, 0.76) 100%) !important;
            box-shadow: 0 16px 36px -30px rgba(2, 6, 23, 0.95) !important;
            backdrop-filter: blur(18px) saturate(160%) !important;
        }

        html.dark body[data-user-role="software_admin"] :is(.app-topbar-control, .app-topbar-user, .app-topbar-search-input, .app-topbar-search-btn, .app-topbar-kbd),
        html.dark body[data-user-role="gym_owner"] :is(.app-topbar-control, .app-topbar-user, .app-topbar-search-input, .app-topbar-search-btn, .app-topbar-kbd) {
            border-color: rgba(148, 163, 184, 0.28) !important;
            background: rgba(15, 23, 42, 0.58) !important;
            color: #e8eef9 !important;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.08) !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-search-input::placeholder,
        html.dark body[data-user-role="gym_owner"] .app-topbar-search-input::placeholder {
            color: #9caac0 !important;
        }

        html.dark body[data-user-role="software_admin"] :is(.app-topbar-control, .app-topbar-user, .app-topbar-search-btn):hover,
        html.dark body[data-user-role="gym_owner"] :is(.app-topbar-control, .app-topbar-user, .app-topbar-search-btn):hover {
            border-color: rgba(191, 219, 254, 0.42) !important;
            background: rgba(30, 41, 59, 0.72) !important;
            color: #ffffff !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-search-input:focus,
        html.dark body[data-user-role="gym_owner"] .app-topbar-search-input:focus {
            border-color: rgba(96, 165, 250, 0.82) !important;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.22), inset 0 1px 0 rgba(255, 255, 255, 0.12) !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-menu,
        html.dark body[data-user-role="gym_owner"] .app-topbar-menu {
            border-color: rgba(148, 163, 184, 0.24) !important;
            background: linear-gradient(170deg, rgba(17, 25, 40, 0.95) 0%, rgba(9, 14, 24, 0.92) 100%) !important;
            box-shadow: 0 28px 58px -36px rgba(2, 6, 23, 0.98), inset 0 1px 0 rgba(255, 255, 255, 0.1) !important;
            backdrop-filter: blur(22px) saturate(155%) !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-menu a,
        html.dark body[data-user-role="gym_owner"] .app-topbar-menu a {
            color: #dbe7f7 !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-menu a:hover,
        html.dark body[data-user-role="gym_owner"] .app-topbar-menu a:hover {
            background: rgba(148, 163, 184, 0.16) !important;
            color: #ffffff !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-user p:first-child,
        html.dark body[data-user-role="gym_owner"] .app-topbar-user p:first-child {
            color: #f8fbff !important;
        }

        html.dark body[data-user-role="software_admin"] .app-topbar-user p:last-child,
        html.dark body[data-user-role="gym_owner"] .app-topbar-user p:last-child {
            color: #a9b7cf !important;
        }

        /*
            Sidebar visual hard-fallback.
            Keep navigation polished in both light and dark themes even when stale CSS is served.
        */
        #sidebar {
            position: fixed !important;
            top: 0 !important;
            bottom: 0 !important;
            left: 0 !important;
            width: var(--layout-sidebar-width) !important;
            z-index: 50 !important;
            display: block !important;
            visibility: visible !important;
            opacity: 1 !important;
            background: #fafafa !important;
            color: #334155 !important;
            border-right-color: rgba(148, 163, 184, 0.32) !important;
            box-shadow: 2px 0 18px rgba(15, 23, 42, 0.04) !important;
        }

        #sidebar .sidebar-brand-header {
            height: var(--sidebar-brand-header-height) !important;
            min-height: var(--sidebar-brand-header-height) !important;
            border-bottom-color: rgba(226, 232, 240, 0.95) !important;
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.75), rgba(248, 250, 252, 0.35)) !important;
        }

        #sidebar > nav {
            height: calc(100vh - var(--sidebar-brand-header-height)) !important;
        }

        #sidebar .sidebar-brand-link {
            display: flex !important;
            flex-direction: column !important;
            align-items: center !important;
            justify-content: center !important;
            text-align: center !important;
            gap: 0.875rem !important;
        }

        #sidebar .sidebar-brand-copy {
            text-align: center !important;
        }

        #sidebar .nav-link {
            color: #334155 !important;
        }

        #sidebar .nav-link svg {
            color: #64748b !important;
        }

        #sidebar .nav-link:hover {
            color: #0f172a !important;
            background: rgba(148, 163, 184, 0.12) !important;
        }

        #sidebar .nav-link:hover svg {
            color: #334155 !important;
        }

        #sidebar .nav-link-active {
            color: #111111 !important;
            background: #efefef !important;
            border-color: #dfdfdf !important;
            font-weight: 600 !important;
        }

        #sidebar .nav-link-active svg {
            color: #242424 !important;
        }

        #sidebar .text-neutral-400,
        #sidebar .text-neutral-500,
        #sidebar .text-gray-400,
        #sidebar .text-gray-500 {
            color: #64748b !important;
        }

        #sidebar .text-white {
            color: #0f172a !important;
        }

        #sidebar .sidebar-brand-badge {
            border-radius: 1rem !important;
            width: 10.5rem !important;
            height: 5rem !important;
            padding: 0.65rem !important;
        }

        #sidebar .sidebar-brand-badge-gym {
            border-color: rgba(34, 42, 53, 0.12) !important;
            background: #ffffff !important;
            box-shadow: rgba(19, 19, 22, 0.7) 0px 1px 5px -4px, rgba(34, 42, 53, 0.08) 0px 0px 0px 1px, rgba(34, 42, 53, 0.05) 0px 4px 8px 0px !important;
        }

        #sidebar .sidebar-brand-badge-platform {
            padding-inline: 0.75rem !important;
            background: #ffffff !important;
            border-color: rgba(203, 213, 225, 0.9) !important;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.12) !important;
        }

        #sidebar .sidebar-brand-logo {
            display: block !important;
            width: auto !important;
            height: auto !important;
            max-width: 100% !important;
            max-height: 100% !important;
            object-fit: contain !important;
        }

        #sidebar .sidebar-platform-logo {
            max-height: 3.85rem !important;
            max-width: 10.25rem !important;
            border-radius: 0 !important;
        }

        #sidebar .sidebar-gym-logo {
            max-height: 3.85rem !important;
            max-width: 10.25rem !important;
            border-radius: 0.75rem !important;
        }

        /*
            A gym's own logo fills 165px wide with an automatic height of up to 150px, so the
            badge wraps the logo and the brand header grows to fit it. The nav takes
            whatever height is left instead of a fixed calc().
        */
        #sidebar.sidebar-has-gym-logo {
            display: flex !important;
            flex-direction: column !important;
        }

        #sidebar.sidebar-has-gym-logo .sidebar-brand-header {
            flex: 0 0 auto !important;
            height: auto !important;
            min-height: var(--sidebar-brand-header-height) !important;
        }

        #sidebar.sidebar-has-gym-logo > nav {
            flex: 1 1 auto !important;
            min-height: 0 !important;
            height: auto !important;
        }

        #sidebar.sidebar-has-gym-logo .sidebar-brand-badge-gym {
            flex: 0 0 auto !important;
            width: auto !important;
            height: auto !important;
            padding: 0.5rem !important;
        }

        #sidebar.sidebar-has-gym-logo .sidebar-gym-logo {
            width: 165px !important;
            max-width: 165px !important;
            height: auto !important;
            max-height: 150px !important;
            object-fit: contain !important;
        }

        html.dark #sidebar {
            background: linear-gradient(180deg, #0b1220 0%, #0f1729 100%) !important;
            color: #d5deec !important;
            border-right-color: rgba(100, 116, 139, 0.52) !important;
            box-shadow: 8px 0 26px rgba(2, 6, 23, 0.48) !important;
        }

        html.dark #sidebar .sidebar-brand-header {
            border-bottom-color: rgba(71, 85, 105, 0.55) !important;
            background: linear-gradient(180deg, rgba(30, 41, 59, 0.72), rgba(15, 23, 42, 0.42)) !important;
        }

        html.dark #sidebar .sidebar-brand-badge {
            background: rgba(30, 41, 59, 0.78) !important;
            border-color: rgba(148, 163, 184, 0.28) !important;
            box-shadow: 0 12px 30px rgba(2, 6, 23, 0.4) !important;
        }

        html.dark #sidebar .sidebar-brand-badge-gym {
            background: rgba(20, 20, 20, 0.85) !important;
            border-color: rgba(255, 255, 255, 0.15) !important;
        }

        /*
            A gym with a light logo shows it on the dark badge, and its dark logo on the white one.
            These need !important to beat the display: block !important on .sidebar-brand-logo.
        */
        #sidebar .sidebar-gym-logo-for-dark {
            display: none !important;
        }

        html.dark #sidebar .sidebar-gym-logo-for-dark {
            display: block !important;
        }

        html.dark #sidebar .sidebar-gym-logo-for-light {
            display: none !important;
        }

        html.dark #sidebar .sidebar-brand-badge-platform {
            background: rgba(15, 23, 42, 0.86) !important;
            border-color: rgba(148, 163, 184, 0.36) !important;
        }

        html.dark #sidebar .sidebar-platform-logo {
            filter: brightness(1.08) contrast(1.08);
        }

        html.dark #sidebar .nav-link {
            color: #d5deec !important;
        }

        html.dark #sidebar .nav-link svg {
            color: #9cb0ce !important;
        }

        html.dark #sidebar .nav-link:hover {
            color: #f8fafc !important;
            background: rgba(148, 163, 184, 0.14) !important;
        }

        html.dark #sidebar .nav-link:hover svg {
            color: #dbe6f8 !important;
        }

        html.dark #sidebar .nav-link-active {
            color: #ffffff !important;
            background: rgba(255, 255, 255, 0.12) !important;
            border-color: rgba(255, 255, 255, 0.18) !important;
        }

        html.dark #sidebar .nav-link-active svg {
            color: #e0e0e0 !important;
        }

        html.dark #sidebar .text-neutral-400,
        html.dark #sidebar .text-neutral-500,
        html.dark #sidebar .text-gray-400,
        html.dark #sidebar .text-gray-500 {
            color: #8ea0bb !important;
        }

        html.dark #sidebar .text-white {
            color: #f8fafc !important;
        }
    </style>
</head>
@php
    $renderGuestShell = (bool) ($forceGuestLayout ?? false);
@endphp
<body
    class="bg-neutral-50 text-neutral-900 antialiased overflow-x-hidden dark:bg-neutral-950 dark:text-neutral-100"
    data-user-role="{{ $renderGuestShell ? 'guest' : (auth()->user()?->role ?? 'guest') }}"
>
    <!-- Skip to main content (accessibility) -->
    <a href="#main-content" class="sr-only focus:not-sr-only focus:absolute focus:top-4 focus:left-4 btn btn-primary z-50">
        Skip to main content
    </a>

    @if(auth()->check() && !$renderGuestShell)
        <!-- Authenticated Layout -->
        @php
            $hideTopNavigation = request()->routeIs('register.packages.*');
        @endphp
        <div class="app-shell-frame min-h-screen w-full" style="position: relative;">
            <!-- Sidebar -->
            @include('layouts.partials.sidebar')

            <!-- Main Content Area -->
            <div id="app-shell" class="app-main flex min-h-screen flex-col relative z-10">
                <!-- Top Navigation -->
                @unless($hideTopNavigation)
                    @include('layouts.partials.header')
                @endunless

                <!-- Main Content -->
                <main id="main-content" class="app-page app-page-content flex-1 p-4 pb-12 sm:p-6 sm:pb-14 lg:p-8 lg:pb-14 w-full overflow-x-hidden">
                    <!-- Breadcrumbs -->
                    @hasSection('breadcrumbs')
                        <nav class="mb-6" aria-label="Breadcrumb">
                            @yield('breadcrumbs')
                        </nav>
                    @endif

                    <!-- Page Header -->
                    @hasSection('page-header')
                        <div class="mb-8">
                            @yield('page-header')
                        </div>
                    @endif

                    <!-- Flash Messages -->
                    @include('layouts.partials.flash-messages')

                    <!-- Page Content -->
                    @yield('content')
                </main>

                <!-- Footer -->
                @include('layouts.partials.footer')
            </div>
        </div>
    @else
        <!-- Guest Layout -->
        <div class="min-h-screen flex flex-col relative">
            <button
                type="button"
                class="fixed top-4 right-4 z-40 inline-flex items-center justify-center rounded-lg border border-neutral-200 bg-white/90 p-2 text-neutral-600 shadow-sm backdrop-blur hover:bg-neutral-100 hover:text-neutral-900 dark:border-neutral-700 dark:bg-neutral-900/90 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                aria-label="Toggle theme"
                data-theme-toggle
            >
                <svg class="h-5 w-5 hidden dark:block" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0" />
                </svg>
                <svg class="h-5 w-5 block dark:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
                </svg>
            </button>
            <main id="main-content" class="flex-1 w-full">
                <!-- Flash Messages (guest/auth pages) -->
                @include('layouts.partials.flash-messages')
                @yield('content')
            </main>

            <!-- Footer -->
            @include('layouts.partials.footer')
        </div>
    @endif

    <!-- Modal Container -->
    <div id="modal-container"></div>

    <!-- Toast Container -->
    <div id="toast-container" class="fixed bottom-4 right-4 z-[var(--z-toast)] flex flex-col gap-3"></div>

    <!-- Page-specific scripts -->
    @stack('scripts')
    
</body>
</html>
