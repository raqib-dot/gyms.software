<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $gym->name }} | The New Home</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=manrope:400,500,600,700,800|plus-jakarta-sans:500,700,800&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @php
        $platformLogoRelativePath = 'images/logo-black.png';
        $platformLogoAbsolutePath = public_path($platformLogoRelativePath);
        $platformLogoUrl = is_file($platformLogoAbsolutePath)
            ? asset($platformLogoRelativePath) . '?v=' . filemtime($platformLogoAbsolutePath)
            : null;
    @endphp
</head>
<body data-holding-page="quiet-luxury" class="min-h-screen bg-slate-50 font-['Manrope'] text-slate-950 antialiased">
    <div class="relative isolate min-h-screen overflow-hidden bg-[radial-gradient(circle_at_top,rgba(15,23,42,0.06),transparent_38%),linear-gradient(180deg,#f8fafc_0%,#f1f5f9_100%)]">
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-72 bg-[radial-gradient(circle_at_top,rgba(148,163,184,0.24),transparent_58%)]"></div>
        <div aria-hidden="true" class="pointer-events-none absolute -left-24 top-12 h-72 w-72 rounded-full bg-slate-200/70 blur-3xl"></div>
        <div aria-hidden="true" class="pointer-events-none absolute -right-24 bottom-10 h-72 w-72 rounded-full bg-stone-300/60 blur-3xl"></div>
        <div class="absolute right-4 top-4 z-20 sm:right-6 sm:top-6 lg:right-8 lg:top-8">
            <x-language-switcher
                id="tenant-holding-language-switcher"
                container-class="inline-flex"
                select-class="min-h-10 rounded-full border border-slate-300 bg-white/95 px-3 pr-8 text-xs font-semibold text-slate-800 shadow-sm focus:border-neutral-500 focus:outline-none focus:ring-2 focus:ring-neutral-200 sm:text-sm"
            />
        </div>

        <main class="grid min-h-screen grid-rows-[auto_1fr_auto] px-4 py-6 sm:px-6 lg:px-8">
            <div class="flex items-start justify-center">
                <div class="inline-flex min-h-10 items-center rounded-full border border-slate-200 bg-white/80 px-4 text-[0.68rem] font-extrabold uppercase tracking-[0.32em] text-slate-500 shadow-sm backdrop-blur-xl">
                    Coming Soon
                </div>
            </div>

            <section class="flex items-center justify-center py-8">
                <div class="w-full max-w-3xl rounded-[2.5rem] border border-white/80 bg-white/75 p-6 shadow-[0_30px_90px_rgba(15,23,42,0.12)] backdrop-blur-xl sm:p-8 lg:p-12">
                    <div class="mx-auto flex max-w-xl flex-col items-center text-center">
                        <div class="mb-8 flex h-24 w-24 items-center justify-center rounded-[1.75rem] border border-slate-200 bg-white shadow-sm sm:h-28 sm:w-28">
                            @if ($gym->public_logo_url)
                                <img
                                    src="{{ $gym->public_logo_url }}"
                                    alt="{{ $gym->name }} logo"
                                    class="h-20 w-20 object-contain sm:h-24 sm:w-24"
                                    data-fallback-next
                                >
                                <span class="hidden h-20 w-20 items-center justify-center font-['Plus_Jakarta_Sans'] text-3xl font-black uppercase tracking-[0.24em] text-slate-900 sm:h-24 sm:w-24">
                                    {{ $brandingInitials }}
                                </span>
                            @else
                                <span class="flex h-20 w-20 items-center justify-center font-['Plus_Jakarta_Sans'] text-3xl font-black uppercase tracking-[0.24em] text-slate-900 sm:h-24 sm:w-24">
                                    {{ $brandingInitials }}
                                </span>
                            @endif
                        </div>

                        <p class="text-xs font-extrabold uppercase tracking-[0.34em] text-slate-500">Quiet Luxury Launch</p>
                        <h1 class="mt-5 font-['Plus_Jakarta_Sans'] text-4xl font-black tracking-tight text-slate-950 sm:text-5xl lg:text-6xl">
                            The new home of {{ $gym->name }}
                        </h1>
                        <p class="mt-5 max-w-xl text-base leading-relaxed text-slate-600 sm:text-lg">
                            Something powerful is moving. We'll be ready for you soon.
                        </p>
                    </div>
                </div>
            </section>

            <footer class="flex items-end justify-center">
                <div class="inline-flex min-h-12 items-center gap-3 rounded-full border border-slate-200 bg-white/80 px-4 py-2 text-sm text-slate-600 shadow-sm backdrop-blur-xl" aria-label="Powered by gyms.software">
                    <span class="text-[0.68rem] font-extrabold uppercase tracking-[0.3em] text-slate-400">Powered by</span>
                    @if ($platformLogoUrl)
                        <img src="{{ $platformLogoUrl }}" alt="gyms.software logo" class="max-h-4 w-auto">
                    @else
                        <span class="font-semibold text-slate-700">gyms.software</span>
                    @endif
                </div>
            </footer>
        </main>
    </div>
</body>
</html>
