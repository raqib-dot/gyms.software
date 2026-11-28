@props([
    'website',
])

@php
    $platformLogoUrlFor = static function (string $relativePath): ?string {
        $absolutePath = public_path($relativePath);

        return is_file($absolutePath)
            ? asset($relativePath) . '?v=' . filemtime($absolutePath)
            : null;
    };
    $platformLogoWhiteUrl = $platformLogoUrlFor('images/logo-white.png');
    $platformLogoBlackUrl = $platformLogoUrlFor('images/logo-black.png');
    $isStrengthTemplate = (string) data_get($website, 'template.key', '') === 'strength';
    $isBoutiqueTemplate = (string) data_get($website, 'template.key', '') === 'boutique';
    $visibleFooterPages = collect($website['pages'])
        ->filter(fn (array $page): bool => (bool) data_get($page, 'visible'))
        ->when($isStrengthTemplate, fn ($pages) => $pages->reject(fn (array $page): bool => ($page['key'] ?? null) === 'classes'))
        ->when($isBoutiqueTemplate, fn ($pages) => $pages
            ->sortBy(fn (array $page): int => match ($page['key'] ?? '') {
                'home' => 0,
                'facilities' => 1,
                'memberships' => 2,
                'classes' => 3,
                'contact' => 4,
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
    $contactHref = data_get($website, 'pages.contact.visible')
        ? data_get($website, 'pages.contact.href', '/contact')
        : data_get($website, 'pages.home.href', '/');
    $memberLoginHref = route('gym.login', [], false);
    $tenantFooterUser = auth()->user();
    $showOwnerDashboardButton = $tenantFooterUser
        && method_exists($tenantFooterUser, 'isGymOwner')
        && $tenantFooterUser->isGymOwner();
    $ownerDashboardHref = route('dashboard', [], false);
    $footerAddress = $website['gym']['full_address'] !== ''
        ? $website['gym']['full_address']
        : ($website['gym']['email'] !== '' ? $website['gym']['email'] : __('website.ui.contact_details_soon'));
    /*
     | Membership shortcuts reuse the anchors the strength pages already link
     | to, so the footer introduces no destination that does not exist.
     */
    $strengthMembershipsHref = data_get($website, 'pages.memberships.visible')
        ? data_get($website, 'pages.memberships.href', '/memberships')
        : null;
    $strengthMembershipLinks = $strengthMembershipsHref === null ? [] : array_values(array_filter([
        ['label' => __('website.ui.all_plans'), 'href' => rtrim($strengthMembershipsHref, '/') . '#plans'],
        data_get($website, 'availability.has_public_day_pass')
            ? ['label' => __('website.ui.day_pass'), 'href' => rtrim($strengthMembershipsHref, '/') . '#day-pass']
            : null,
    ]));
    $strengthPhoneHref = $website['gym']['phone'] !== ''
        ? 'tel:' . preg_replace('/[^\d+]/', '', $website['gym']['phone'])
        : null;
    $strengthDirectionsHref = $website['gym']['full_address'] !== ''
        ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($website['gym']['full_address'])
        : null;
    $boutiqueFooterHours = array_values((array) data_get($website, 'gym.opening_hours', []));
@endphp

@if ($isStrengthTemplate)
<footer data-public-footer="tenant-website" data-strength-premium-footer class="border-t border-white/10 bg-[radial-gradient(circle_at_75%_0%,rgba(var(--strength-accent-rgb),0.10),transparent_26rem),linear-gradient(180deg,#000_0%,#050505_62%,#000_100%)]">
    <div class="mx-auto max-w-[75rem] px-5 py-16 text-sm text-white/62 sm:px-8 lg:py-20">
        <div class="grid gap-12 border-b border-white/10 pb-12 lg:grid-cols-[1fr_2fr]">
            {{-- Mission: a short line and the social row, per the mockup. --}}
            <div data-strength-footer-mission>
                <p class="max-w-xs text-sm leading-6 text-white/58">We are here to help you become the strongest version of yourself, inside and out.</p>
                <div class="mt-7 flex gap-3">
                    <a href="{{ $contactHref }}" data-strength-footer-social="instagram" class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-white/16 text-white/70 transition duration-300 hover:-translate-y-1 hover:scale-105 hover:border-[var(--strength-accent)] hover:bg-[var(--strength-accent-fill)] hover:text-[var(--strength-accent-ink)]" aria-label="Instagram">
                        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="5"></rect><circle cx="12" cy="12" r="4"></circle><path d="M17.5 6.5h.01"></path></svg>
                    </a>
                    <a href="{{ $contactHref }}" data-strength-footer-social="facebook" class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-white/16 text-white/70 transition duration-300 hover:-translate-y-1 hover:scale-105 hover:border-[var(--strength-accent)] hover:bg-[var(--strength-accent-fill)] hover:text-[var(--strength-accent-ink)]" aria-label="Facebook">
                        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor"><path d="M13.5 21v-8h2.7l.4-3.1h-3.1v-2c0-.9.3-1.5 1.6-1.5h1.7V3.6c-.8-.1-1.6-.2-2.4-.2-2.5 0-4.2 1.5-4.2 4.3v2.2H7.4V13h2.8v8h3.3Z"></path></svg>
                    </a>
                </div>
            </div>

            {{-- Link columns. Every entry is a page or anchor the site already
                 exposes, so no column invents a destination. --}}
            <div class="grid gap-10 sm:grid-cols-2 lg:grid-cols-3">
                <div data-strength-footer-column="explore">
                    <h2 class="font-[var(--tenant-font-display)] text-sm font-black uppercase tracking-[0.12em] text-white">{{ __('website.ui.explore') }}</h2>
                    <nav class="mt-5 grid gap-3" aria-label="{{ __('website.ui.public_website') }}">
                        @forelse ($visibleFooterPages as $page)
                            <a href="{{ $page['href'] }}" class="text-sm text-white/58 transition duration-200 hover:text-[var(--strength-accent)]">{{ $page['label'] }}</a>
                        @empty
                            <a href="{{ data_get($website, 'pages.home.href', '/') }}" class="text-sm text-white/58 transition duration-200 hover:text-[var(--strength-accent)]">{{ __('website.pages.home') }}</a>
                        @endforelse
                    </nav>
                </div>

                <div data-strength-footer-column="membership">
                    <h2 class="font-[var(--tenant-font-display)] text-sm font-black uppercase tracking-[0.12em] text-white">{{ __('website.pages.memberships') }}</h2>
                    <nav class="mt-5 grid gap-3" aria-label="{{ __('website.pages.memberships') }}">
                        @foreach ($strengthMembershipLinks as $link)
                            <a href="{{ $link['href'] }}" class="text-sm text-white/58 transition duration-200 hover:text-[var(--strength-accent)]">{{ $link['label'] }}</a>
                        @endforeach
                        @if ($showOwnerDashboardButton)
                            <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="footer" class="text-sm font-semibold text-white/72 transition duration-200 hover:text-[var(--strength-accent)]">{{ __('website.ui.dashboard') }}</a>
                        @else
                            <a href="{{ $memberLoginHref }}" data-strength-member-login="footer" class="text-sm font-semibold text-white/72 transition duration-200 hover:text-[var(--strength-accent)]">{{ __('website.ui.login') }}</a>
                        @endif
                    </nav>
                </div>

                <div data-strength-footer-column="contact">
                    <h2 class="font-[var(--tenant-font-display)] text-sm font-black uppercase tracking-[0.12em] text-white">{{ __('website.pages.contact') }}</h2>
                    <div class="mt-5 grid gap-3 text-sm leading-6 text-white/58">
                        @if ($website['gym']['phone'] !== '')
                            <a href="{{ $strengthPhoneHref }}" class="flex items-start gap-3 transition duration-200 hover:text-[var(--strength-accent)]">
                                <span class="mt-0.5 shrink-0 text-[var(--strength-accent)]"><x-tenant.website.strength-icon name="phone" class="h-4 w-4" /></span>
                                <span>{{ $website['gym']['phone'] }}</span>
                            </a>
                        @endif
                        @if ($website['gym']['email'] !== '')
                            <a href="mailto:{{ $website['gym']['email'] }}" class="flex items-start gap-3 break-all transition duration-200 hover:text-[var(--strength-accent)]">
                                <span class="mt-0.5 shrink-0 text-[var(--strength-accent)]"><x-tenant.website.strength-icon name="mail" class="h-4 w-4" /></span>
                                <span>{{ $website['gym']['email'] }}</span>
                            </a>
                        @endif
                        @if ($strengthDirectionsHref !== null)
                            <a href="{{ $strengthDirectionsHref }}" target="_blank" rel="noopener" class="flex items-start gap-3 transition duration-200 hover:text-[var(--strength-accent)]">
                                <span class="mt-0.5 shrink-0 text-[var(--strength-accent)]"><x-tenant.website.strength-icon name="pin" class="h-4 w-4" /></span>
                                <span>{{ $footerAddress }}</span>
                            </a>
                        @else
                            <p class="flex items-start gap-3">
                                <span class="mt-0.5 shrink-0 text-[var(--strength-accent)]"><x-tenant.website.strength-icon name="pin" class="h-4 w-4" /></span>
                                <span>{{ $footerAddress }}</span>
                            </p>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <div class="flex flex-col gap-4 pt-7 text-xs text-white/40 sm:flex-row sm:items-center sm:justify-between">
            <p>&copy; {{ now()->year }} {{ $website['gym']['name'] }}. All rights reserved.</p>
            <div class="inline-flex w-fit items-center gap-2 opacity-35 transition duration-200 hover:opacity-60 sm:ml-auto" aria-label="Powered by gyms.software">
                <span>{{ __('website.ui.powered_by') }} Gym</span>
                @if ($platformLogoWhiteUrl)
                    <img src="{{ $platformLogoWhiteUrl }}" alt="Gyms Software" class="max-h-3.5 w-auto opacity-55">
                @else
                    <span class="font-semibold text-white/60">gyms.software</span>
                @endif
            </div>
        </div>
    </div>
</footer>
@elseif ($isBoutiqueTemplate)
<footer data-public-footer="tenant-website" class="border-t border-[#DEE3E9] bg-white">
    <div class="mx-auto max-w-[78rem] px-5 py-12 text-sm text-[#5D6C7B] sm:px-8 lg:py-14">
        <div class="grid gap-10 md:grid-cols-2 {{ $boutiqueFooterHours !== [] ? 'lg:grid-cols-[1.25fr_0.8fr_0.85fr_1fr_0.9fr]' : 'lg:grid-cols-[1.25fr_0.8fr_0.85fr_1fr]' }}">
            <div>
                <a href="{{ data_get($website, 'pages.home.href', '/') }}" class="inline-flex items-center gap-3 text-[#1C2B33]">
                    <span class="inline-flex h-12 w-12 items-center justify-center rounded-2xl border border-[#DEE3E9] bg-white font-bold uppercase text-[#0064E0] shadow-[0_10px_26px_rgba(28,43,51,0.08)]">{{ $brandMark !== '' ? $brandMark : 'GS' }}</span>
                    <span>
                        <span class="block font-[var(--tenant-font-display)] text-base font-semibold tracking-[-0.02em]">{{ $website['gym']['name'] }}</span>
                        <span class="block text-xs text-[#5D6C7B]">{{ $website['template']['name'] }} website</span>
                    </span>
                </a>
                <p class="mt-5 max-w-xs leading-6">A boutique strength and conditioning club for people who want expert coaching and real results.</p>
                <div class="mt-5 flex gap-3">
                    <a href="{{ $contactHref }}" class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-[#DEE3E9] text-[#465A69] transition hover:-translate-y-0.5 hover:border-[#0064E0] hover:text-[#0064E0]" aria-label="Instagram">
                        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="5"></rect><circle cx="12" cy="12" r="4"></circle><path d="M17.5 6.5h.01"></path></svg>
                    </a>
                    <a href="{{ $contactHref }}" class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-[#DEE3E9] text-[#465A69] transition hover:-translate-y-0.5 hover:border-[#0064E0] hover:text-[#0064E0]" aria-label="Facebook">
                        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor"><path d="M13.5 21v-8h2.7l.4-3.1h-3.1v-2c0-.9.3-1.5 1.6-1.5h1.7V3.6c-.8-.1-1.6-.2-2.4-.2-2.5 0-4.2 1.5-4.2 4.3v2.2H7.4V13h2.8v8h3.3Z"></path></svg>
                    </a>
                </div>
            </div>

            <nav aria-label="{{ __('website.ui.public_website') }}" class="space-y-2">
                <h2 class="text-sm font-semibold text-[#1C2B33]">Quick Links</h2>
                @forelse ($visibleFooterPages as $page)
                    <a href="{{ $page['href'] }}" class="block transition hover:text-[#0064E0]">{{ $page['label'] }}</a>
                @empty
                    <a href="{{ data_get($website, 'pages.home.href', '/') }}" class="block transition hover:text-[#0064E0]">Home</a>
                @endforelse
            </nav>

            <div class="space-y-2">
                <h2 class="text-sm font-semibold text-[#1C2B33]">Information</h2>
                <a href="{{ data_get($website, 'pages.memberships.href', $contactHref) }}" class="block transition hover:text-[#0064E0]">Apply Now</a>
                <a href="{{ $contactHref }}" class="block transition hover:text-[#0064E0]">Book a Tour</a>
                @if ($showOwnerDashboardButton)
                    <a href="{{ $ownerDashboardHref }}" data-tenant-owner-dashboard-link="footer" class="inline-flex min-h-9 items-center justify-center rounded-full bg-blue-600 px-4 text-sm font-semibold text-white transition hover:bg-blue-500">Dashboard</a>
                @else
                    <a href="{{ $memberLoginHref }}" class="block transition hover:text-[#0064E0]">Login</a>
                @endif
                <a href="{{ $contactHref }}" class="block transition hover:text-[#0064E0]">Terms and Conditions</a>
                <a href="{{ $contactHref }}" class="block transition hover:text-[#0064E0]">Privacy Policy</a>
            </div>

            <div>
                <h2 class="text-sm font-semibold text-[#1C2B33]">Contact</h2>
                <div class="mt-2 space-y-2 leading-6">
                    <p>{{ $footerAddress }}</p>
                    @if ($website['gym']['phone'] !== '')
                        <p>{{ $website['gym']['phone'] }}</p>
                    @endif
                    @if ($website['gym']['email'] !== '')
                        <p>{{ $website['gym']['email'] }}</p>
                    @endif
                </div>
            </div>

            {{-- Every day the gym has set. With no hours saved the column is
                 left out, so the site never shows hours the gym did not choose. --}}
            @if ($boutiqueFooterHours !== [])
                <div>
                    <h2 class="text-sm font-semibold text-[#1C2B33]">Opening Hours</h2>
                    <div class="mt-2 space-y-2 leading-6">
                        @foreach ($boutiqueFooterHours as $hours)
                            <p data-boutique-footer-hours-row class="flex justify-between gap-4"><span>{{ $hours['day'] }}</span><span class="text-[#1C2B33]">{{ $hours['hours'] }}</span></p>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <div class="mt-10 flex flex-col gap-4 border-t border-[#DEE3E9] pt-6 text-xs text-[#5D6C7B] sm:flex-row sm:items-center sm:justify-between">
            <p>&copy; {{ now()->year }} {{ $website['gym']['name'] }}. All rights reserved.</p>
            <div class="inline-flex w-fit items-center gap-2 opacity-50" aria-label="Powered by gyms.software">
                <span>{{ __('website.ui.powered_by') }}</span>
                @if ($platformLogoBlackUrl)
                    <img src="{{ $platformLogoBlackUrl }}" alt="Gyms Software" class="max-h-3.5 w-auto opacity-70">
                @else
                    <span class="font-semibold">gyms.software</span>
                @endif
            </div>
        </div>
    </div>
</footer>
@else
<footer data-public-footer="tenant-website" class="pt-6">
    <div class="flex flex-col gap-4 rounded-[2rem] border border-white/10 bg-white/5 px-5 py-5 text-sm text-white/65 shadow-2xl shadow-black/20 backdrop-blur-xl lg:flex-row lg:items-center lg:justify-between lg:px-7">
        <div class="space-y-1">
            <p class="font-[var(--tenant-font-display)] text-base font-bold tracking-tight text-white">{{ __('website.ui.train_with_intent') }}</p>
            @if ($website['gym']['full_address'] !== '')
                <p>{{ $website['gym']['full_address'] }}</p>
            @elseif ($website['gym']['email'] !== '')
                <p>{{ $website['gym']['email'] }}</p>
            @endif
        </div>

        <div class="inline-flex min-h-12 items-center gap-3 rounded-full border border-white/12 bg-black/15 px-4 py-2" aria-label="Powered by gyms.software">
            <span class="text-[0.68rem] font-extrabold uppercase tracking-[0.3em] text-white/55">{{ __('website.ui.powered_by') }}</span>
            @if ($platformLogoWhiteUrl)
                <img src="{{ $platformLogoWhiteUrl }}" alt="Gyms Software" class="max-h-4 w-auto">
            @else
                <span class="font-semibold text-white/80">gyms.software</span>
            @endif
        </div>
    </div>
</footer>
@endif
