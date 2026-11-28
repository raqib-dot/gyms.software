@props([
    'showNav' => true,
    'title' => null,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth lg:overflow-x-hidden">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <x-seo-meta
        :title="$title ?? config('app.name', 'Gyms Software')"
        description="Manage your gym operations efficiently with our comprehensive platform."
        :noindex="true"
    />

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|plus-jakarta-sans:600,700,800" rel="stylesheet" />

    <!-- Assets (Vite) -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <!-- Alpine.js for interactive components -->
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <!-- Page-specific head content -->
    @stack('head')
</head>
<body
    class="bg-neutral-50 text-neutral-900 antialiased overflow-x-hidden"
    data-user-role="{{ auth()->user()?->role ?? 'guest' }}"
>
    @auth
        <div class="min-h-screen w-full">
            @if($showNav)
                <!-- Sidebar -->
                @include('layouts.partials.sidebar')

                <!-- Main Content Area -->
                <div id="app-shell" class="flex min-h-screen flex-col min-w-0 w-full relative z-10">
                    <!-- Top Navigation -->
                    @include('layouts.partials.header')

                    <!-- Main Content -->
                    <main id="main-content" class="flex-1 p-4 sm:p-6 lg:p-8 w-full overflow-x-hidden" style="max-width: 100%;">
                        <!-- Flash Messages -->
                        @include('layouts.partials.flash-messages')

                        <!-- Page Header (from x-slot name="header") -->
                        @isset($header)
                            <div class="mb-8">
                                {{ $header }}
                            </div>
                        @endisset

                        <!-- Page Content -->
                        {{ $slot }}
                    </main>

                    <!-- Footer -->
                    @include('layouts.partials.footer')
                </div>
            @else
                <!-- Authenticated layout without nav (rare) -->
                <main id="main-content" class="flex-1 p-4 sm:p-6 lg:p-8 w-full overflow-x-hidden" style="max-width: 100%;">
                    @include('layouts.partials.flash-messages')

                    @isset($header)
                        <div class="mb-8">
                            {{ $header }}
                        </div>
                    @endisset

                    {{ $slot }}
                </main>
            @endif
        </div>
    @else
        <!-- Guest fallback -->
        <main id="main-content" class="flex-1 w-full" style="max-width: 100vw;">
            @include('layouts.partials.flash-messages')
            {{ $slot }}
        </main>
    @endauth

    <!-- Modal Container -->
    <div id="modal-container"></div>

    <!-- Toast Container -->
    <div id="toast-container" class="fixed bottom-4 right-4 z-[var(--z-toast)] flex flex-col gap-3"></div>

    <!-- Page-specific scripts -->
    @stack('scripts')

</body>
</html>

