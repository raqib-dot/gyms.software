@props([
    'website',
    'template',
    'currentPage' => 'home',
])

@php
    $isStrengthTemplate = ($template['key'] ?? null) === 'strength';
    $isBoutiqueTemplate = ($template['key'] ?? null) === 'boutique';
    $hasLanguageSwitcher = collect(config('localization.supported_locales', ['en']))
        ->filter(fn (mixed $locale): bool => is_string($locale) && trim($locale) !== '')
        ->count() > 1;
    $visiblePages = collect($website['pages'])
        ->filter(fn (array $page): bool => (bool) data_get($page, 'visible'))
        ->when($isStrengthTemplate, fn ($pages) => $pages->reject(fn (array $page): bool => ($page['key'] ?? null) === 'classes'))
        ->when($isBoutiqueTemplate, fn ($pages) => $pages
            ->reject(fn (array $page): bool => ($page['key'] ?? null) === 'classes')
            ->sortBy(fn (array $page): int => match ($page['key'] ?? '') {
                'home' => 0,
                'facilities' => 1,
                'memberships' => 2,
                'contact' => 3,
                default => 99,
            }))
        ->values();
    $brandNameParts = collect(preg_split('/\s+/', trim($website['gym']['name'])) ?: [])->filter()->values();
    $firstBrandWord = (string) ($brandNameParts->first() ?: '');
    $brandMark = $isStrengthTemplate && preg_match('/^[A-Z]\d/i', $firstBrandWord)
        ? strtoupper(substr($firstBrandWord, 0, 2))
        : $brandNameParts
            ->take(2)
            ->map(fn (string $part): string => strtoupper(substr($part, 0, 1)))
            ->implode('');
    // The Strength header is black, so it takes the gym's light logo.
    $strengthLogoUrl = trim((string) (data_get($website, 'gym.light_logo_url') ?: data_get($website, 'gym.logo_url', '')));
    // An uploaded logo gets the owner's width, and the height is only a
    // ceiling, so a wide logo keeps its own shorter height.
    $strengthLogoImageWidth = min(max((int) data_get($website, 'logo.strength.width', 44), 24), 180);
    $strengthLogoImageMaxHeight = min(max((int) data_get($website, 'logo.strength.height', 44), 24), 150);
    // A logo this wide leaves the name a few letters, and usually spells it out itself.
    $strengthLogoHidesName = $strengthLogoUrl !== '' && $strengthLogoImageWidth > 96;
    // The initials tile stays small whatever size the logo is set to.
    $strengthLogoWidth = min(max((int) data_get($website, 'logo.strength.width', 44), 32), 96);
    $strengthLogoHeight = min(max((int) data_get($website, 'logo.strength.height', 44), 32), 52);
    $fallbackJoinHref = data_get($website, 'pages.memberships.visible')
        ? data_get($website, 'pages.memberships.href', '/memberships')
        : (data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : data_get($website, 'pages.home.href', '/'));
    $boutiqueCheckoutPlan = $isBoutiqueTemplate
        ? collect($website['plans'] ?? [])->first(fn (array $plan): bool => filled(data_get($plan, 'checkout_path')))
        : null;
    $joinHref = data_get($boutiqueCheckoutPlan, 'checkout_path') ?: $fallbackJoinHref;
    $memberLoginHref = route('member.login', [], false);
    $tenantNavUser = auth()->user();
    $showOwnerDashboardButton = $tenantNavUser
        && method_exists($tenantNavUser, 'isGymOwner')
        && $tenantNavUser->isGymOwner();
    $ownerDashboardHref = route('dashboard', [], false);
@endphp

@if ($isStrengthTemplate)
<header data-public-nav="tenant-website" data-strength-premium-nav class="sticky top-0 z-50 border-b border-white/[0.08] bg-black/[0.88] backdrop-blur-xl">
    {{-- Main bar --}}
    <div class="mx-auto grid min-h-[72px] max-w-[84rem] grid-cols-[minmax(0,1fr)_auto] items-center gap-4 px-4 md:px-5 min-[1180px]:min-h-[88px] min-[1180px]:grid-cols-[minmax(0,260px)_minmax(0,1fr)_auto] min-[1180px]:px-8">
        {{-- Logo --}}
        <a href="{{ data_get($website, 'pages.home.href', '/') }}" class="group flex max-w-[260px] min-w-0 items-center gap-3 py-2 text-white">
            @if ($strengthLogoUrl !== '')
                <span data-strength-brand-logo="image" class="inline-flex shrink-0 items-center justify-center overflow-hidden rounded-xl bg-white/[0.035] transition" style="width: {{ $strengthLogoImageWidth }}px;">
                    <img src="{{ $strengthLogoUrl }}" alt="{{ $website['gym']['name'] }} logo" class="block h-auto w-full object-contain" style="max-height: {{ $strengthLogoImageMaxHeight }}px;">
                </span>
            @else
                <span data-strength-brand-logo="initials" class="inline-flex shrink-0 items-center justify-center rounded-xl bg-white/[0.035] font-[var(--tenant-font-display)] text-base font-black uppercase text-white transition" style="width: {{ $strengthLogoWidth }}px; height: {{ $strengthLogoHeight }}px;">
                    {{ $brandMark !== '' ? $brandMark : 'GS' }}
                </span>
            @endif
            @unless ($strengthLogoHidesName)
                <span data-strength-brand-name class="min-w-0 leading-tight">
                    <span class="block truncate font-[var(--tenant-font-display)] text-base font-extrabold uppercase text-white sm:text-[1.05rem]">{{ $website['gym']['name'] }}</span>
                    <span data-strength-brand-subtitle class="hidden truncate font-[var(--tenant-font-mono)] text-[0.64rem] uppercase tracking-[0.18em] text-white/48 sm:block">{{ $template['name'] }}</span>
                </span>
            @endunless
        </a>

        {{-- Desktop nav --}}
        <nav aria-label="{{ __('website.ui.public_website') }}" data-public-nav-menu="strength-simple-nav" data-strength-desktop-nav class="hidden items-center justify-center gap-x-7 min-[1180px]:flex">
            @foreach ($visiblePages as $page)
                <a href="{{ $page['href'] }}" data-strength-nav-link="desktop-{{ $page['key'] }}" @class([
                    'inline-flex min-h-[44px] items-center border-b-2 font-[var(--tenant-font-mono)] text-[0.72rem] font-bold uppercase tracking-[0.12em] transition duration-300',
                    'border-transparent text-white/60 hover:border-white/34 hover:text-white' => $currentPage !== $page['key'],
                    'border-white text-white' => $currentPage === $page['key'],
                ])>{{ $page['label'] }}</a>
            @endforeach
        </nav>

        {{-- CTA group --}}
        <div data-strength-cta-group class="flex items-center justify-end gap-2 sm:gap-3">
            <a href="{{ $joinHref }}" data-strength-header-join class="hidden min-h-[44px] items-center justify-center rounded-xl border border-white bg-white px-4 font-[var(--tenant-font-mono)] text-[0.68rem] font-black uppercase tracking-[0.12em] text-black shadow-[0_14px_38px_rgba(255,255,255,0.12)] transition duration-300 hover:bg-black hover:text-white sm:inline-flex min-[1180px]:px-5">Join Now</a>
            @if ($showOwnerDashboardButton)
                <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="desktop" class="hidden min-h-[44px] items-center justify-center rounded-xl border border-blue-500 bg-blue-600 px-4 font-[var(--tenant-font-mono)] text-[0.68rem] font-black uppercase tracking-[0.12em] text-white shadow-[0_14px_38px_rgba(37,99,235,0.24)] transition duration-300 hover:bg-blue-500 min-[1180px]:inline-flex">Dashboard</a>
            @else
                <a href="{{ $memberLoginHref }}" data-strength-member-login="header" class="hidden min-h-[44px] items-center justify-center rounded-xl border border-white/16 bg-white/[0.035] px-4 font-[var(--tenant-font-mono)] text-[0.68rem] font-bold uppercase tracking-[0.12em] text-white/72 shadow-[inset_0_1px_0_rgba(255,255,255,0.08)] transition duration-300 hover:border-white/34 hover:text-white min-[1180px]:inline-flex">Login</a>
            @endif
            <div data-strength-desktop-language class="hidden min-[1180px]:block">
                <x-language-switcher
                    id="tenant-language-switcher-desktop"
                    container-class=""
                    select-class="min-h-[44px] rounded-xl border border-white/14 bg-white/[0.035] px-3 font-[var(--tenant-font-mono)] text-[0.66rem] uppercase tracking-[0.1em] text-white/68 outline-none shadow-[inset_0_1px_0_rgba(255,255,255,0.08)] backdrop-blur transition duration-300 focus:border-white/34"
                />
            </div>
            <button type="button" data-strength-menu-toggle aria-expanded="false" aria-controls="strength-mobile-menu" aria-label="Open navigation menu" class="inline-flex h-11 w-11 items-center justify-center rounded-xl border border-white/16 bg-white/[0.045] text-white transition duration-200 active:scale-95 focus:outline-none focus:ring-2 focus:ring-white/40 min-[1180px]:hidden">
                <svg data-strength-hamburger-icon aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 7h16M4 12h16M4 17h16"></path>
                </svg>
                <svg data-strength-close-icon aria-hidden="true" class="hidden h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M6 6l12 12M6 18L18 6"></path>
                </svg>
            </button>
        </div>
    </div>

</header>
    {{-- Keep the fixed panel outside the blurred header, which creates a containing block. --}}
    <div id="strength-mobile-menu" role="dialog" aria-modal="true" aria-label="Navigation menu" tabindex="-1" data-strength-mobile-menu data-strength-mobile-panel class="hidden fixed inset-0 z-[60] overflow-y-auto bg-black/[0.96] px-4 py-5 text-white backdrop-blur-2xl min-[1180px]:hidden">
        <div class="mx-auto flex min-h-full max-w-lg flex-col">
            <div class="flex min-h-[72px] items-center justify-between border-b border-white/[0.08] pb-4">
                <a href="{{ data_get($website, 'pages.home.href', '/') }}" class="flex min-w-0 items-center gap-3">
                    @if ($strengthLogoUrl !== '')
                        <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-white/[0.035]">
                            <img src="{{ $strengthLogoUrl }}" alt="{{ $website['gym']['name'] }} logo" class="block h-full w-full object-contain">
                        </span>
                    @else
                        <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white/[0.035] font-[var(--tenant-font-display)] text-base font-black uppercase text-white">{{ $brandMark !== '' ? $brandMark : 'GS' }}</span>
                    @endif
                    <span class="truncate font-[var(--tenant-font-display)] text-lg font-black uppercase">{{ $website['gym']['name'] }}</span>
                </a>
                <button type="button" data-strength-menu-close aria-label="Close navigation menu" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-white/16 bg-white/[0.045] text-white transition active:scale-95 focus:outline-none focus:ring-2 focus:ring-white/40">
                    <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M6 6l12 12M6 18L18 6"></path>
                    </svg>
                </button>
            </div>

            <nav aria-label="{{ __('website.ui.public_website') }}" class="grid gap-2 py-7">
                @foreach ($visiblePages as $page)
                    <a href="{{ $page['href'] }}" data-strength-nav-link="mobile-{{ $page['key'] }}" @class([
                        'flex min-h-16 items-center rounded-xl border px-5 font-[var(--tenant-font-display)] text-2xl font-black uppercase tracking-normal transition duration-200',
                        'border-white/10 bg-white/[0.035] text-white/68 hover:border-white/24 hover:text-white' => $currentPage !== $page['key'],
                        'border-white/24 bg-white/[0.075] text-white' => $currentPage === $page['key'],
                    ])>{{ $page['label'] }}</a>
                @endforeach
            </nav>

            <div class="mt-auto grid gap-3 border-t border-white/[0.08] pt-5">
                <a href="{{ $joinHref }}" data-strength-mobile-join class="flex min-h-14 w-full items-center justify-center rounded-xl border border-white bg-white font-[var(--tenant-font-mono)] text-[0.72rem] font-black uppercase tracking-[0.14em] text-black transition duration-200 active:scale-95">Join Now</a>
                @if ($showOwnerDashboardButton)
                    <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="mobile-menu" class="flex min-h-14 w-full items-center justify-center rounded-xl border border-blue-500 bg-blue-600 font-[var(--tenant-font-mono)] text-[0.72rem] font-black uppercase tracking-[0.14em] text-white transition duration-200 active:scale-95">Dashboard</a>
                @else
                    <a href="{{ $memberLoginHref }}" data-strength-member-login="mobile" class="flex min-h-14 w-full items-center justify-center rounded-xl border border-white/18 bg-white/[0.045] font-[var(--tenant-font-mono)] text-[0.72rem] font-bold uppercase tracking-[0.14em] text-white/78 transition duration-200 active:scale-95">Login</a>
                @endif
            </div>

            @if ($hasLanguageSwitcher)
                <div data-strength-mobile-language class="border-t border-white/[0.08] pb-1 pt-5">
                <x-language-switcher
                    id="tenant-language-switcher-mobile"
                    container-class="w-full"
                    select-class="min-h-14 w-full rounded-xl border border-white/18 bg-white/[0.045] px-4 font-[var(--tenant-font-mono)] text-base uppercase tracking-[0.08em] text-white/78 outline-none backdrop-blur transition focus:border-white/34"
                />
                </div>
            @endif
        </div>
    </div>
@include('tenant.templates.partials.strength-navigation-script')
@elseif ($isBoutiqueTemplate)
@php
    $homeHref = data_get($website, 'pages.home.href', '/');
    $contactHref = data_get($website, 'pages.contact.href', '/contact');
    $boutiqueBrandWords = collect(preg_split('/\s+/', trim($website['gym']['name'])) ?: [])->filter()->values();
    $boutiqueBrandMain = $boutiqueBrandWords->count() > 1
        ? $boutiqueBrandWords->slice(0, -1)->implode(' ')
        : (string) ($boutiqueBrandWords->first() ?: $website['gym']['name']);
    $boutiqueBrandSub = $boutiqueBrandWords->count() > 1
        ? (string) $boutiqueBrandWords->last()
        : 'Fitness';
    $boutiqueNavItems = [
        ['key' => 'home', 'label' => 'Home', 'href' => $homeHref],
        ['key' => 'facilities', 'label' => 'Facilities', 'href' => data_get($website, 'pages.facilities.href', '/facilities')],
        ['key' => 'memberships', 'label' => 'Memberships', 'href' => data_get($website, 'pages.memberships.href', '/memberships')],
        ['key' => 'classes', 'label' => 'Classes', 'href' => data_get($website, 'pages.classes.href', '/classes')],
        ['key' => 'contact', 'label' => 'Contact', 'href' => $contactHref],
    ];
    $boutiqueNavItems = array_values(array_filter($boutiqueNavItems, fn(array $item): bool => (bool) ($item['always_visible'] ?? false) || data_get($website, "pages.{$item['key']}.visible", true)));
@endphp
<header
    data-public-nav="tenant-website"
    data-boutique-nav="storefront"
    data-boutique-nav-surface="flex-fitness-white"
    class="sticky top-0 z-40 px-4 py-4 text-[#071228] sm:px-6 lg:px-8"
>
    <div class="relative z-10 mx-auto grid min-h-[4.875rem] max-w-[92rem] grid-cols-[auto_1fr_auto] items-center gap-3 rounded-[0.5rem] border border-[#EEF1F5] bg-white px-5 shadow-[0_18px_45px_rgba(10,20,32,0.12)] sm:px-7 lg:min-h-[6.625rem] lg:grid-cols-[auto_1fr_auto] lg:gap-8 lg:px-9">
        <a
            href="{{ $homeHref }}"
            aria-label="Go to homepage"
            class="group z-20 flex min-w-0 items-center gap-3 justify-self-start text-[#071228] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4"
        >
            <span class="relative block h-12 w-12 shrink-0 sm:h-14 sm:w-14" aria-hidden="true">
                <svg class="h-full w-full" viewBox="0 0 56 56" fill="none">
                    <path d="M9 8h38L37.3 20.2H9V8Z" fill="#0057FF"/>
                    <path d="M9 23.4h27.2L26.8 35.6H9V23.4Z" fill="#1D7CFF"/>
                    <path d="M9 38.8h15.4L9 55V38.8Z" fill="#0057FF"/>
                    <path d="M37.3 20.2H9L19.4 8H47L37.3 20.2Z" fill="#2F8DFF" opacity=".55"/>
                </svg>
            </span>
            <span class="min-w-0 leading-none">
                <span class="block truncate text-[1.35rem] font-black uppercase tracking-[0.24em] text-[#071228] sm:text-[1.55rem]">{{ $boutiqueBrandMain }}</span>
                <span class="mt-1 block truncate text-[0.62rem] font-semibold uppercase tracking-[0.55em] text-[#071228]/70 sm:text-[0.68rem]">{{ $boutiqueBrandSub }}</span>
            </span>
        </a>

        <nav
            aria-label="{{ __('website.ui.public_website') }}"
            class="hidden min-w-0 items-center justify-center gap-7 xl:flex xl:gap-10"
        >
            @foreach ($boutiqueNavItems as $page)
                <a
                    href="{{ $page['href'] }}"
                    data-boutique-nav-link="{{ $page['key'] }}"
                    @class([
                        'relative inline-flex min-h-12 items-center justify-center text-[0.98rem] font-medium text-[#071228] transition duration-200 after:absolute after:bottom-0 after:left-0 after:h-0.5 after:bg-[#0057FF] after:transition-all after:duration-200 after:content-[""] hover:text-[#0057FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4',
                        'after:w-0 hover:after:w-full' => $currentPage !== $page['key'],
                        'text-[#0057FF] after:w-full' => $currentPage === $page['key'],
                    ])
                    aria-current="{{ $currentPage === $page['key'] ? 'page' : 'false' }}"
                >
                    {{ $page['label'] }}
                </a>
            @endforeach
        </nav>

        <div class="hidden items-center justify-end gap-5 xl:flex">
            <span aria-hidden="true" class="h-8 w-px bg-[#DFE5EE]"></span>
            @if ($showOwnerDashboardButton)
                <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="desktop" class="inline-flex min-h-12 items-center justify-center rounded-[0.5rem] bg-blue-600 px-6 text-[0.98rem] font-semibold text-white shadow-[0_12px_24px_rgba(37,99,235,0.26)] transition duration-200 hover:-translate-y-0.5 hover:bg-blue-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-4">Dashboard</a>
            @else
                <a
                    href="{{ $memberLoginHref }}"
                    data-boutique-login-link
                    class="inline-flex min-h-12 items-center justify-center gap-2 text-[0.94rem] font-medium text-[#5D6C7B] transition duration-200 hover:text-[#0057FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4"
                >
                    <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle>
                    </svg>
                    Login
                </a>
            @endif
            <a
                href="{{ $joinHref }}"
                data-boutique-pill-cta
                class="inline-flex min-h-12 items-center justify-center gap-5 rounded-[0.5rem] bg-[#0057FF] px-6 text-[0.98rem] font-semibold text-white shadow-[0_12px_24px_rgba(0,87,255,0.26)] transition duration-200 hover:-translate-y-0.5 hover:bg-[#014DE0] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4 xl:px-8"
            >
                Join
                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M5 12h14"></path><path d="m13 5 7 7-7 7"></path>
                </svg>
            </a>
            @if ($hasLanguageSwitcher)
                <x-language-switcher
                    id="tenant-language-switcher-boutique"
                    container-class=""
                    select-class="min-h-12 rounded-[0.5rem] border border-[#DFE5EE] bg-white px-4 py-1 text-xs font-medium uppercase tracking-[0.08em] text-[#071228] outline-none transition duration-200 focus-visible:border-[#0057FF] focus-visible:ring-2 focus-visible:ring-[#0057FF]/35"
                />
            @endif
        </div>

        @if ($showOwnerDashboardButton)
            <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="mobile" class="ml-auto inline-flex min-h-11 items-center justify-center rounded-[0.5rem] bg-blue-600 px-3 text-sm font-semibold text-white shadow-[0_10px_20px_rgba(37,99,235,0.22)] transition duration-200 hover:bg-blue-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-4 sm:px-4 sm:text-[0.98rem] xl:hidden">Dashboard</a>
        @else
            <a
                href="{{ $memberLoginHref }}"
                data-boutique-mobile-login-shortcut
                class="ml-auto inline-flex min-h-11 items-center justify-center gap-1.5 px-1 text-sm font-semibold text-[#0057FF] transition duration-200 hover:text-[#0143B5] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4 sm:gap-2 sm:px-2 sm:text-[0.98rem] xl:hidden"
            >
                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle>
                </svg>
                Login
            </a>
        @endif

        <button
            type="button"
            data-boutique-menu-toggle
            aria-expanded="false"
            aria-controls="boutique-mobile-menu"
            aria-label="Open navigation menu"
            class="z-20 inline-flex h-11 w-11 items-center justify-center justify-self-end text-[#071228] transition duration-200 hover:text-[#0057FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4 xl:hidden"
        >
            <svg data-boutique-hamburger-icon aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 7h16M4 12h16M4 17h16"></path>
            </svg>
        </button>
    </div>

    <div
        id="boutique-mobile-menu"
        data-boutique-mobile-menu
        class="fixed inset-0 z-[60] hidden overflow-y-auto bg-white px-6 py-7 text-[#071228] xl:hidden"
        aria-label="{{ __('website.ui.public_website') }}"
    >
        <div class="mx-auto flex min-h-full max-w-[42rem] flex-col">
            <div class="flex items-start justify-between gap-6">
                <a href="{{ $homeHref }}" aria-label="Go to homepage" class="flex min-w-0 items-center gap-3 text-[#071228] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4">
                    <span class="relative block h-11 w-11 shrink-0" aria-hidden="true">
                        <svg class="h-full w-full" viewBox="0 0 56 56" fill="none">
                            <path d="M9 8h38L37.3 20.2H9V8Z" fill="#0057FF"/>
                            <path d="M9 23.4h27.2L26.8 35.6H9V23.4Z" fill="#1D7CFF"/>
                            <path d="M9 38.8h15.4L9 55V38.8Z" fill="#0057FF"/>
                            <path d="M37.3 20.2H9L19.4 8H47L37.3 20.2Z" fill="#2F8DFF" opacity=".55"/>
                        </svg>
                    </span>
                    <span class="min-w-0 leading-none">
                        <span class="block truncate text-[1.25rem] font-black uppercase tracking-[0.24em]">{{ $boutiqueBrandMain }}</span>
                        <span class="mt-1 block truncate text-[0.58rem] font-semibold uppercase tracking-[0.55em] text-[#071228]/70">{{ $boutiqueBrandSub }}</span>
                    </span>
                </a>
                <button type="button" data-boutique-menu-close aria-label="Close navigation menu" class="inline-flex h-11 w-11 shrink-0 items-center justify-center text-[#071228] transition duration-200 hover:text-[#0057FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4">
                    <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M6 6l12 12M6 18L18 6"></path>
                    </svg>
                </button>
            </div>

            <nav class="mt-11 grid">
                @foreach ($boutiqueNavItems as $page)
                    <a
                        href="{{ $page['href'] }}"
                        data-boutique-nav-link="mobile-{{ $page['key'] }}"
                        @class([
                            'group inline-flex min-h-[4.25rem] items-center justify-between border-b border-[#E5E9EF] text-[1.55rem] font-medium transition duration-200 hover:text-[#0057FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4',
                            'text-[#071228]' => $currentPage !== $page['key'],
                            'text-[#0057FF]' => $currentPage === $page['key'],
                        ])
                        aria-current="{{ $currentPage === $page['key'] ? 'page' : 'false' }}"
                    >
                        <span>{{ $page['label'] }}</span>
                        <svg aria-hidden="true" class="h-6 w-6 transition duration-200 group-hover:translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m9 18 6-6-6-6"></path>
                        </svg>
                    </a>
                @endforeach
            </nav>

            <div class="mt-auto grid gap-5 pt-10">
                <a
                    href="{{ $joinHref }}"
                    data-boutique-mobile-cta
                    class="inline-flex min-h-[3.75rem] w-full items-center justify-center gap-4 rounded-[0.5rem] bg-[#0057FF] px-6 text-lg font-semibold text-white shadow-[0_14px_28px_rgba(0,87,255,0.24)] transition duration-200 hover:bg-[#014DE0] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4"
                >
                    Join
                    <svg aria-hidden="true" class="ml-auto h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M5 12h14"></path><path d="m13 5 7 7-7 7"></path>
                    </svg>
                </a>
                @if ($showOwnerDashboardButton)
                    <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="mobile-menu" class="inline-flex min-h-[3.75rem] w-full items-center justify-center rounded-[0.5rem] bg-blue-600 px-6 text-lg font-semibold text-white shadow-[0_14px_28px_rgba(37,99,235,0.24)] transition duration-200 hover:bg-blue-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-4">Dashboard</a>
                @else
                    <a
                        href="{{ $memberLoginHref }}"
                        data-boutique-mobile-login-link
                        class="inline-flex min-h-[3.75rem] w-full items-center justify-center gap-3 rounded-[0.5rem] border border-[#0057FF] px-6 text-lg font-semibold text-[#0057FF] transition duration-200 hover:bg-[#EAF2FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4"
                    >
                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle>
                        </svg>
                        Login
                    </a>
                @endif
                @if ($hasLanguageSwitcher)
                    <div class="border-t border-[#E5E9EF] pt-5">
                        <x-language-switcher
                            id="tenant-language-switcher-boutique-mobile"
                            container-class="w-full"
                            select-class="min-h-12 w-full rounded-[0.5rem] border border-[#DFE5EE] bg-white px-4 text-xs font-medium uppercase tracking-[0.08em] text-[#071228] outline-none"
                        />
                    </div>
                @endif
            </div>
        </div>
    </div>
</header>
@include('tenant.templates.partials.boutique-navigation-script')
@else
<header data-public-nav="tenant-website" class="sticky top-4 z-40">
    <div class="rounded-[2rem] border border-white/10 bg-white/6 shadow-2xl shadow-black/25 backdrop-blur-xl">
        <div class="flex flex-col gap-5 px-5 py-5 lg:flex-row lg:items-center lg:justify-between lg:px-7">
            <a href="{{ data_get($website, 'pages.home.href', '/') }}" class="flex items-center gap-4 text-white">
                <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-[1.5rem] border border-white/15 bg-[linear-gradient(135deg,color-mix(in_srgb,var(--brand-primary)_85%,white_8%),color-mix(in_srgb,var(--brand-secondary)_80%,white_6%))] text-sm font-black uppercase tracking-[0.35em] text-slate-950 shadow-[0_0_40px_color-mix(in_srgb,var(--brand-primary)_34%,transparent)]">
                    {{ $brandMark !== '' ? $brandMark : 'GS' }}
                </span>
                <span class="min-w-0">
                    <span class="block truncate font-[var(--tenant-font-display)] text-lg font-black tracking-tight">{{ $website['gym']['name'] }}</span>
                    <span class="block truncate text-xs font-semibold uppercase tracking-[0.32em] text-white/55">{{ __('website.ui.template_website', ['template' => $template['name']]) }}</span>
                </span>
            </a>

            <nav aria-label="{{ __('website.ui.public_website') }}" class="flex flex-wrap gap-2 lg:justify-end">
                @foreach ($visiblePages as $page)
                    <a
                        href="{{ $page['href'] }}"
                        @class([
                            'inline-flex min-h-11 items-center justify-center rounded-full border px-4 py-2 text-sm font-semibold tracking-tight transition duration-200',
                            'border-white/12 bg-white/8 text-white hover:-translate-y-0.5 hover:border-white/30 hover:bg-white/12' => $currentPage !== $page['key'],
                            'border-transparent bg-[linear-gradient(135deg,var(--brand-primary),var(--brand-secondary))] text-slate-950 shadow-[0_0_36px_color-mix(in_srgb,var(--brand-primary)_36%,transparent)]' => $currentPage === $page['key'],
                        ])
                    >
                        {{ $page['label'] }}
                    </a>
                @endforeach
            </nav>
        </div>
    </div>
</header>
@endif
