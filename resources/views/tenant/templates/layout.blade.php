@php
    $isStrengthTemplate = (string) data_get($template, 'key') === 'strength';
    $isBoutiqueTemplate = (string) data_get($template, 'key') === 'boutique';

    // Strength accent — the gym's brand primary, lifted if it is too dark to
    // read on the template's black canvas, plus the ink colour to use on top
    // of anything filled with it.
    $strengthAccentPalette = \App\Support\Website\StrengthAccentPalette::from($website['brand']['primary'] ?? null);
    $strengthAccent     = $strengthAccentPalette['hex'];
    $strengthAccentR    = $strengthAccentPalette['r'];
    $strengthAccentG    = $strengthAccentPalette['g'];
    $strengthAccentB    = $strengthAccentPalette['b'];
    $strengthAccentFill = $strengthAccentPalette['fill'];
    $strengthAccentInk  = $strengthAccentPalette['ink'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php
        $gymName      = (string) ($website['gym']['name'] ?? '');
        $gymAddress   = (string) ($website['gym']['full_address'] ?? '');
        $gymPhone     = (string) ($website['gym']['phone'] ?? '');
        $gymEmail     = (string) ($website['gym']['email'] ?? '');
        $templateName = (string) ($template['name'] ?? 'Gym');
        $currentPageKey = (string) ($currentPage ?? 'home');

        // Per-page title — child template can override with @section('seo_title')
        $seoTitle = trim($__env->yieldContent('seo_title')) ?: match ($currentPageKey) {
            'memberships' => 'Memberships — ' . $gymName,
            'classes'     => 'Classes — ' . $gymName,
            'facilities'  => 'Facilities — ' . $gymName,
            'contact'     => 'Contact — ' . $gymName,
            default       => $gymName,
        };

        // Per-page description — child template can override with @section('seo_description')
        $seoDescription = trim($__env->yieldContent('seo_description')) ?: match ($currentPageKey) {
            'memberships' => 'Explore membership plans at ' . $gymName . '. Choose the right option for your training goals and join our community today.',
            'classes'     => 'Book strength and conditioning classes at ' . $gymName . '. Expert-led sessions designed to build real strength and fitness.',
            'facilities'  => 'Discover world-class training facilities at ' . $gymName . '. Everything you need to train hard, recover well, and reach your goals.',
            'contact'     => 'Get in touch with ' . $gymName . '. Find our location, opening hours, phone number and email.',
            default       => $gymName . ' — serious strength and conditioning gym. Expert coaching, progressive programming, and a community built around results.',
        };

        // Per-page keywords — child template can override with @section('seo_keywords')
        $seoKeywords = trim($__env->yieldContent('seo_keywords')) ?: implode(', ', array_filter([
            $gymName,
            'gym',
            'strength and conditioning',
            'fitness',
            'personal training',
            $gymAddress !== '' ? trim(explode(',', $gymAddress)[0]) : null,
        ]));

        // Tenant settings take precedence over template copy only for this page.
        $websiteSeo = (array) data_get($gym->settings ?? [], 'website.seo', []);
        $pageSeo = (array) data_get($websiteSeo, 'pages.' . $currentPageKey, []);
        $seoTitle = trim((string) ($pageSeo['title'] ?? '')) ?: $seoTitle;
        $seoDescription = trim((string) ($pageSeo['description'] ?? '')) ?: $seoDescription;
        $seoKeywords = trim((string) ($pageSeo['keywords'] ?? '')) ?: $seoKeywords;
        $seoImage = trim((string) ($websiteSeo['image'] ?? '')) ?: null;
        $seoImageAlt = trim((string) ($websiteSeo['image_alt'] ?? '')) ?: null;

        // Theme colour per template
        $seoThemeColor = match (true) {
            $isStrengthTemplate  => '#000000',
            $isBoutiqueTemplate  => '#0064E0',
            default              => '#4f46e5',
        };

        // LocalBusiness JSON-LD
        $jsonLdSchema = ['@context' => 'https://schema.org', '@type' => 'HealthClub', 'name' => $gymName, 'url' => url('/')];
        if ($seoDescription !== '') { $jsonLdSchema['description'] = $seoDescription; }
        if ($gymAddress !== '')     { $jsonLdSchema['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $gymAddress]; }
        if ($gymPhone !== '')       { $jsonLdSchema['telephone'] = $gymPhone; }
        if ($gymEmail !== '')       { $jsonLdSchema['email'] = $gymEmail; }
    @endphp
    <x-seo-meta
        :title="$seoTitle"
        :description="$seoDescription"
        :keywords="$seoKeywords"
        :image="$seoImage"
        :image-alt="$seoImageAlt"
        :favicon-path="$websiteSeo['favicon_path'] ?? null"
        :logo="$website['gym']['logo_url'] ?? null"
        :site-name="$gymName"
        :og-site-name="$gymName"
        :theme-color="$seoThemeColor"
        :json-ld="$jsonLdSchema"
    />
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800,900|manrope:400,500,600,700,800|plus-jakarta-sans:500,700,800|space-mono:400,700&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root {
            color-scheme: dark;
            --brand-primary: {{ $website['brand']['primary'] }};
            --brand-secondary: {{ $website['brand']['secondary'] }};
            --brand-accent: {{ $website['gym']['accent_color'] ?? $website['brand']['accent'] }};
            --template-surface: {{ $template['palette']['surface'] }};
            --template-ink: {{ $template['palette']['ink'] }};
            --tenant-font-display: "Plus Jakarta Sans", sans-serif;
            --tenant-font-body: "Manrope", sans-serif;
            --tenant-font-mono: "Space Mono", ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
            --tenant-surface-1: color-mix(in srgb, var(--template-surface) 88%, #020617);
            --tenant-surface-2: color-mix(in srgb, var(--template-surface) 74%, #0f172a);
            --tenant-surface-3: color-mix(in srgb, var(--template-surface) 58%, #111827);
            --tenant-line: rgba(255, 255, 255, 0.12);
            --tenant-line-strong: rgba(255, 255, 255, 0.18);
            --tenant-muted: color-mix(in srgb, var(--template-ink) 72%, transparent);
            --tenant-muted-strong: color-mix(in srgb, var(--template-ink) 84%, transparent);
            --tenant-website-outer-width: 1440px;
            --tenant-website-content-width: 1400px;
        }
        @if ($isStrengthTemplate)
            :root {
                --tenant-surface-1: #000000;
                --tenant-surface-2: #000000;
                --tenant-surface-3: #0a0a0a;
                --tenant-line: rgba(255, 255, 255, 0.22);
                --tenant-line-strong: rgba(255, 255, 255, 0.42);
                --tenant-muted: rgba(255, 255, 255, 0.64);
                --tenant-muted-strong: rgba(255, 255, 255, 0.82);
                --tenant-font-display: "Inter", "Helvetica Neue", Arial, sans-serif;
                --tenant-font-body: "Inter", "Helvetica Neue", Arial, sans-serif;
                --strength-accent: {{ $strengthAccent }};
                --strength-accent-rgb: {{ $strengthAccentR }}, {{ $strengthAccentG }}, {{ $strengthAccentB }};
                /* Solid accent surfaces — a mid-tone accent is deepened here so its label reads. */
                --strength-accent-fill: {{ $strengthAccentFill }};
                --strength-accent-ink: {{ $strengthAccentInk }};
                /* Hover fill shifts away from the ink, so the label on top of it stays readable. */
                --strength-accent-hover: color-mix(in oklab, var(--strength-accent-fill) 82%, {{ $strengthAccentInk === '#000000' ? 'white' : 'black' }});
                /* Lifted accent for text sitting on the black canvas. */
                --strength-accent-bright: color-mix(in oklab, var(--strength-accent) 82%, white);
            }
        @endif
        @if ($isBoutiqueTemplate)
            :root {
                color-scheme: light;
                --tenant-surface-1: #ffffff;
                --tenant-surface-2: #f1f4f7;
                --tenant-surface-3: #1c1e21;
                --tenant-line: #dee3e9;
                --tenant-line-strong: #cbd2d9;
                --tenant-muted: #5d6c7b;
                --tenant-muted-strong: #465a69;
                --tenant-font-display: "Inter", "Helvetica Neue", Arial, sans-serif;
                --tenant-font-body: "Inter", "Helvetica Neue", Arial, sans-serif;
            }
        @endif
        @media (min-width: 1024px) {
            [data-public-shell="tenant-website"] [data-tenant-website-outer] {
                max-width: var(--tenant-website-outer-width);
            }

            [data-public-shell="tenant-website"] :is(
                .max-w-\[72rem\],
                .max-w-\[75rem\],
                .max-w-\[78rem\],
                .max-w-\[82rem\],
                .max-w-\[90rem\],
                .max-w-\[92rem\],
                .max-w-6xl
            ):not([data-tenant-website-outer]) {
                max-width: var(--tenant-website-content-width);
            }
        }
    </style>
    @if ($isStrengthTemplate)
        @include('tenant.templates.strength.mobile-styles')
    @endif
    @yield('head')
</head>
<body
    data-marketing="true"
    data-public-shell="tenant-website"
    data-template-key="{{ $template['key'] }}"
    data-template-identity="{{ $template['identity'] }}"
    data-page-key="{{ $currentPage ?? 'home' }}"
    class="{{ $isStrengthTemplate ? 'min-h-screen bg-black font-[var(--tenant-font-body)] text-white antialiased' : ($isBoutiqueTemplate ? 'min-h-screen bg-white font-[var(--tenant-font-body)] text-[#1C2B33] antialiased' : 'min-h-screen bg-[var(--tenant-surface-1)] font-[var(--tenant-font-body)] text-[var(--template-ink)] antialiased') }}"
>
    <div class="{{ $isStrengthTemplate ? 'relative isolate min-h-screen overflow-x-clip bg-black' : ($isBoutiqueTemplate ? 'relative isolate min-h-screen overflow-hidden bg-white' : 'relative isolate min-h-screen overflow-hidden [background:radial-gradient(circle_at_12%_14%,color-mix(in_srgb,var(--brand-primary)_28%,transparent),transparent_26rem),radial-gradient(circle_at_88%_18%,color-mix(in_srgb,var(--brand-secondary)_24%,transparent),transparent_26rem),linear-gradient(145deg,var(--tenant-surface-1)_0%,var(--tenant-surface-2)_48%,var(--tenant-surface-3)_100%)]') }}">
        @unless ($isStrengthTemplate || $isBoutiqueTemplate)
            <x-language-switcher
                id="tenant-language-switcher"
                container-class="fixed right-4 top-4 z-50"
                select-class="min-h-11 rounded-full border border-white/18 bg-black/45 px-4 text-sm font-semibold text-white shadow-lg outline-none backdrop-blur transition focus:border-white/40"
            />
        @endunless

        @unless ($isStrengthTemplate || $isBoutiqueTemplate)
            <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-72 bg-[radial-gradient(circle_at_top,rgba(255,255,255,0.12),transparent_62%)] opacity-60"></div>
            <div aria-hidden="true" class="pointer-events-none absolute -left-20 top-10 h-64 w-64 rounded-full bg-[var(--brand-primary)]/20 blur-3xl"></div>
            <div aria-hidden="true" class="pointer-events-none absolute -right-20 top-32 h-72 w-72 rounded-full bg-[var(--brand-secondary)]/20 blur-3xl"></div>
        @endunless

        <div data-tenant-website-outer @if ($isStrengthTemplate && ($currentPage ?? 'home') === 'home') data-strength-has-join-bar @endif class="{{ $isStrengthTemplate ? 'relative mx-auto flex min-h-screen w-full max-w-[1440px] flex-col px-0 pb-0 pt-0' : ($isBoutiqueTemplate ? 'relative mx-auto flex min-h-screen w-full max-w-[1440px] flex-col bg-white' : 'relative mx-auto flex min-h-screen w-full max-w-[1440px] flex-col px-4 pb-6 pt-4 sm:px-6 lg:px-8') }}">
            <x-tenant.website.nav
                :website="$website"
                :template="$template"
                :current-page="$currentPage ?? 'home'"
            />

            <main class="{{ $isStrengthTemplate || $isBoutiqueTemplate ? 'flex-1' : 'flex-1 py-6' }}">
                <div class="{{ $isStrengthTemplate || $isBoutiqueTemplate ? 'space-y-0' : 'space-y-8' }}">
                    @yield('content')
                    <x-tenant.website.custom-sections
                        :website="$website"
                        :page="$currentPage ?? 'home'"
                    />
                </div>
            </main>

            <x-tenant.website.footer :website="$website" />
        </div>
    </div>
    @yield('scripts')
</body>
</html>
