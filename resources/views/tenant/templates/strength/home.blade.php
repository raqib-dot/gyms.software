@extends('tenant.templates.layout')

@section('seo_description')
{{ $website['gym']['name'] }} is a serious strength and conditioning gym. Train with intent — expert coaching, progressive programming, and a community built around real results.
@endsection
@section('seo_keywords')
{{ $website['gym']['name'] }}, strength and conditioning gym, powerlifting, CrossFit, personal training, strength training, fitness classes, gym membership
@endsection

@section('head')
    @parent
    <style>
        @media (prefers-reduced-motion: no-preference) {
            [data-strength-reveal] {
                opacity: 0;
                transform: translateY(1.25rem);
                transition: opacity 700ms ease, transform 700ms ease;
            }

            [data-strength-reveal].is-visible {
                opacity: 1;
                transform: translateY(0);
            }
        }

        [data-strength-hero-grain] {
            background-image:
                radial-gradient(circle at 18% 20%, rgba(255, 255, 255, 0.16) 0 1px, transparent 1px),
                radial-gradient(circle at 72% 42%, rgba(255, 255, 255, 0.12) 0 1px, transparent 1px);
            background-size: 18px 18px, 26px 26px;
            opacity: 0.16;
            mix-blend-mode: screen;
        }

        [data-strength-mobile-join-bar] {
            padding-bottom: max(1rem, env(safe-area-inset-bottom));
        }

        @media (prefers-reduced-motion: no-preference) {
            [data-strength-hero-media] {
                transform: scale(1.06);
                transition: transform 900ms ease-out;
            }

            [data-strength-premium-hero]:hover [data-strength-hero-media] {
                transform: scale(1.095);
            }
        }
    </style>
@endsection

@section('content')
    @php
        $copy = data_get($template, 'copy_defaults.home', []);

        /* ---------------------------------------------------------------
         | Destinations — every CTA resolves to a page the gym has enabled,
         | falling back down the chain rather than linking somewhere dead.
         --------------------------------------------------------------- */
        $membershipsHref = data_get($website, 'pages.memberships.visible')
            ? data_get($website, 'pages.memberships.href', '/memberships')
            : (data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : '#strength-memberships');
        $plansHref = data_get($website, 'pages.memberships.visible')
            ? rtrim($membershipsHref, '/') . '#plans'
            : $membershipsHref;
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : $membershipsHref;
        $dayPassHref = data_get($website, 'pages.memberships.visible')
            ? rtrim($membershipsHref, '/') . (data_get($website, 'availability.has_public_day_pass') ? '#day-pass' : '#plans')
            : $contactHref;
        /*
         | "Programs" is the facilities page on this template. The nav component
         | rejects the classes page for strength, so linking to /classes here
         | would be the only route to a page the template never exposes.
         */
        $programsHref = data_get($website, 'pages.facilities.visible')
            ? data_get($website, 'pages.facilities.href', '/facilities')
            : $membershipsHref;
        $address = (string) $website['gym']['full_address'];
        $directionsHref = $address !== ''
            ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address)
            : $contactHref;

        /* Hero heading — the last two words carry the accent colour. */
        $heroWords = preg_split('/\s+/', trim($website['hero']['heading'])) ?: [];
        $heroAccentWords = array_slice($heroWords, -2);
        $heroBaseWords = array_slice($heroWords, 0, max(count($heroWords) - count($heroAccentWords), 0));
        $heroBaseHeading = trim(implode(' ', $heroBaseWords));
        $heroAccentHeading = trim(implode(' ', $heroAccentWords));

        $heroCtaLabel = $website['hero']['cta_label'] !== __('website.defaults.cta_label')
            ? $website['hero']['cta_label']
            : (string) data_get($copy, 'hero.cta_label', 'Start Your Journey');
        $heroSecondaryCtaLabel = (string) data_get($copy, 'hero.secondary_cta_label', 'View Programs');
        /* The mockup's pill sits where the template's eyebrow already lives. */
        $heroBadge = trim((string) $website['hero']['eyebrow']) !== ''
            ? (string) $website['hero']['eyebrow']
            : (string) data_get($copy, 'hero.badge', '');
        $heroFeatures = data_get($copy, 'hero.features', []);
        $heroPillars = data_get($copy, 'hero.pillars', []);
        $values = data_get($copy, 'values', []);
        $ctaItems = data_get($copy, 'cta.items', []);

        $visitGymName = preg_replace('/\bGYM\b/', 'Gym', $website['gym']['name']);
        $visitGymName = is_string($visitGymName) && $visitGymName !== '' ? $visitGymName : $website['gym']['name'];
        $city = trim((string) $website['gym']['city']);
        $ctaCopy = $city !== ''
            ? 'Join ' . $city . '’s most committed training community.'
            : 'Join a training community that keeps showing up.';

        /* ---------------------------------------------------------------
         | Membership plans — the gym's real plans, in the order it set.
         --------------------------------------------------------------- */
        $membershipPlans = $website['plans'];
        $membershipPlanCount = count($membershipPlans);
        $featuredPlanIndex = null;

        foreach ($membershipPlans as $index => $plan) {
            if ((bool) data_get($plan, 'is_featured')) {
                $featuredPlanIndex = $index;
                break;
            }
        }

        if ($featuredPlanIndex === null && $membershipPlanCount > 0) {
            $featuredPlanIndex = 0;
        }

        $planBillingLabel = fn (array $plan): string => $plan['billing'] !== '' ? '/ ' . $plan['billing'] : '';
        $planCtaHref = fn (array $plan): string => $plan['checkout_path'] ?: $contactHref;

        /*
         | Prefer the plan's own feature highlights. Only when a plan has none
         | do we fall back to what can be inferred from its billing cycle, so
         | a card is never left with an empty list.
         */
        $planFeatures = function (array $plan): array {
            $features = array_values(array_filter(array_map(
                fn ($feature): string => trim((string) $feature),
                is_array($plan['features'] ?? null) ? $plan['features'] : [],
            )));

            if ($features !== []) {
                return array_slice($features, 0, 4);
            }

            $billing = strtolower((string) $plan['billing']);

            return array_values(array_filter([
                $plan['description'] !== '' ? $plan['description'] : null,
                match (true) {
                    str_contains($billing, 'one-off') => 'One-off access',
                    str_contains($billing, 'week') => 'Weekly access',
                    str_contains($billing, 'month') => 'Monthly access',
                    str_contains($billing, 'year'), str_contains($billing, 'annual') => 'Annual access',
                    default => null,
                },
                $plan['auto_renew'] ? 'Renews automatically' : null,
            ]));
        };

        $planBadge = function (array $plan, bool $isFeatured): string {
            $badge = trim((string) $plan['badge']);

            return $badge !== '' ? $badge : ($isFeatured ? 'Popular' : 'Membership');
        };
    @endphp

    <div data-page-identity="strength-home-mockup" data-strength-cinema="home">
        {{-- Hero --------------------------------------------------------- --}}
        <section data-strength-premium-hero class="relative isolate min-h-[40rem] overflow-hidden border-b border-white/10 bg-black lg:min-h-[clamp(50rem,88svh,62rem)]">
            <img data-strength-hero-media src="{{ $website['hero']['media_url'] }}" alt="{{ $website['gym']['name'] }} strength and conditioning floor" class="absolute inset-0 h-full w-full object-cover opacity-92 contrast-125 saturate-90">
            <div class="absolute inset-0 bg-[linear-gradient(180deg,rgba(0,0,0,0.55),rgba(0,0,0,0.9)),radial-gradient(circle_at_68%_24%,rgba(var(--strength-accent-rgb),0.18),transparent_26rem)] lg:bg-[linear-gradient(90deg,rgba(0,0,0,0.98),rgba(0,0,0,0.72)_38%,rgba(0,0,0,0.18)_68%,rgba(0,0,0,0.88)),radial-gradient(circle_at_70%_22%,rgba(var(--strength-accent-rgb),0.18),transparent_28rem)]"></div>
            <div data-strength-hero-grain aria-hidden="true" class="pointer-events-none absolute inset-0"></div>
            <div class="absolute inset-x-0 bottom-0 h-72 bg-gradient-to-t from-black via-black/72 to-transparent"></div>
            <div aria-hidden="true" class="pointer-events-none absolute left-0 top-24 h-[34rem] w-[34rem] rounded-full bg-[var(--strength-accent)]/10 blur-[150px]"></div>

            {{-- Pillar card: the four words the brand trains by. --}}
            @if (count($heroPillars) > 0)
                <div data-strength-hero-pillars class="absolute right-[6%] top-24 hidden w-[17rem] rounded-2xl border border-white/12 bg-black/62 p-5 shadow-[0_28px_90px_rgba(0,0,0,0.62),inset_0_1px_0_rgba(255,255,255,0.08)] backdrop-blur-xl lg:block">
                    <ul class="space-y-5">
                        @foreach ($heroPillars as $pillar)
                            <li class="flex items-center gap-4">
                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/40 bg-[var(--strength-accent)]/10 text-[var(--strength-accent)]">
                                    <x-tenant.website.strength-icon :name="$pillar['icon'] ?? 'target'" class="h-5 w-5" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block font-[var(--tenant-font-display)] text-sm font-black uppercase tracking-tight text-white">{{ $pillar['title'] }}</span>
                                    <span class="mt-0.5 block text-xs leading-5 text-white/60">{{ $pillar['copy'] }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div data-strength-hero-content class="relative mx-auto flex min-h-[40rem] max-w-[75rem] items-end px-5 pb-14 pt-24 sm:px-8 lg:min-h-[clamp(50rem,88svh,62rem)] lg:pb-20 lg:pt-40">
                <div data-strength-reveal class="max-w-3xl">
                    @if ($heroBadge !== '')
                        <p class="inline-flex rounded-full border border-[var(--strength-accent)]/40 bg-[var(--strength-accent)]/10 px-4 py-2 font-[var(--tenant-font-mono)] text-[0.64rem] font-bold uppercase tracking-[0.18em] text-[var(--strength-accent)] backdrop-blur">{{ $heroBadge }}</p>
                    @endif

                    <h1 class="mt-6 break-words font-[var(--tenant-font-display)] text-[clamp(2.7rem,8vw,7rem)] font-black uppercase leading-[1.02] text-white drop-shadow-[0_22px_80px_rgba(0,0,0,0.72)] lg:leading-[0.88]">
                        {{ $heroBaseHeading !== '' ? $heroBaseHeading : $website['hero']['heading'] }}
                        @if ($heroAccentHeading !== '')
                            <br><span class="text-[var(--strength-accent)]">{{ $heroAccentHeading }}</span>
                        @endif
                    </h1>

                    <p class="mt-6 max-w-xl text-base leading-7 text-white/78">{{ $website['hero']['subheading'] }}</p>

                    <div class="mt-9 flex flex-col gap-4 sm:flex-row sm:flex-wrap">
                        <a href="{{ $dayPassHref }}" class="inline-flex min-h-[3.25rem] w-full items-center justify-center rounded-full bg-[var(--strength-accent-fill)] px-9 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_18px_70px_rgba(var(--strength-accent-rgb),0.28)] transition duration-300 hover:-translate-y-1 hover:scale-[1.02] hover:bg-[var(--strength-accent-hover)] sm:w-auto">
                            {{ $heroCtaLabel }}
                        </a>
                        <a href="{{ $programsHref }}" class="inline-flex min-h-[3.25rem] w-full items-center justify-center rounded-full border border-white/45 px-9 font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.14em] text-white backdrop-blur transition duration-300 hover:-translate-y-1 hover:scale-[1.02] hover:border-white hover:bg-white hover:text-black sm:w-auto">
                            {{ $heroSecondaryCtaLabel }}
                        </a>
                    </div>

                    @if (count($heroFeatures) > 0)
                        <div data-strength-hero-proof class="mt-12 grid gap-5 sm:grid-cols-3">
                            @foreach ($heroFeatures as $feature)
                                <div class="flex items-center gap-3.5">
                                    <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/60 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.14)]">
                                        <x-tenant.website.strength-icon :name="$feature['icon'] ?? 'target'" class="h-5 w-5" />
                                    </span>
                                    <div class="min-w-0">
                                        <p class="font-[var(--tenant-font-display)] text-[0.82rem] font-black uppercase tracking-tight text-white">{{ $feature['title'] }}</p>
                                        <p class="mt-0.5 text-xs leading-5 text-white/62">{{ $feature['copy'] }}</p>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </section>

        {{-- Values bar --------------------------------------------------- --}}
        @if (count($values) > 0)
            <section data-strength-values class="bg-black px-5 py-10 sm:px-8 lg:py-14">
                <div data-strength-reveal class="mx-auto grid max-w-[75rem] overflow-hidden rounded-2xl border border-[var(--strength-accent)]/45 bg-[#050505] shadow-[0_0_0_1px_rgba(var(--strength-accent-rgb),0.10),0_34px_110px_rgba(0,0,0,0.72)] sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($values as $value)
                        <article data-strength-value-cell class="flex flex-col items-center gap-4 border-b border-white/10 px-6 py-9 text-center transition duration-300 last:border-b-0 hover:bg-white/[0.035] sm:[&:nth-child(odd)]:border-r sm:[&:nth-last-child(2)]:border-b-0 lg:border-b-0 lg:border-r lg:last:border-r-0">
                            <span class="text-[var(--strength-accent)]">
                                <x-tenant.website.strength-icon :name="$value['icon'] ?? 'trophy'" class="h-9 w-9" />
                            </span>
                            <h2 class="font-[var(--tenant-font-display)] text-sm font-black uppercase tracking-tight text-white">{{ $value['title'] }}</h2>
                            <p class="max-w-[14rem] text-xs leading-5 text-white/58">{{ $value['copy'] }}</p>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Programs ------------------------------------------------------ --}}
        <section data-strength-programs class="bg-black px-5 pb-10 sm:px-8 lg:pb-14">
            <div data-strength-reveal class="mx-auto grid max-w-[75rem] overflow-hidden rounded-2xl border border-white/12 bg-[#080808] shadow-[0_34px_110px_rgba(0,0,0,0.62),inset_0_1px_0_rgba(255,255,255,0.08)] lg:grid-cols-[0.85fr_1fr]">
                <div class="relative min-h-[18rem] border-b border-white/10 lg:min-h-[26rem] lg:border-b-0 lg:border-r lg:border-white/10">
                    <img src="{{ $website['content']['home']['story']['media_url'] }}" alt="{{ $website['gym']['name'] }} coached training area" class="h-full w-full object-cover contrast-110 saturate-90">
                    <div aria-hidden="true" class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.10),rgba(0,0,0,0.42))]"></div>
                </div>
                <div class="flex flex-col justify-center px-6 py-12 sm:px-10 lg:px-12 lg:py-16">
                    <p class="font-[var(--tenant-font-mono)] text-[0.68rem] font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">{{ data_get($copy, 'programs.eyebrow') }}</p>
                    <h2 class="mt-5 font-[var(--tenant-font-display)] text-[1.75rem] font-black uppercase leading-[1.06] text-white sm:text-4xl lg:text-[3.1rem]">
                        {{ data_get($copy, 'programs.heading') }}
                        <span class="text-[var(--strength-accent)]">{{ data_get($copy, 'programs.heading_accent') }}</span>
                    </h2>
                    <p class="mt-6 max-w-lg text-sm leading-7 text-white/64">{{ data_get($copy, 'programs.copy') }}</p>
                    <a href="{{ $programsHref }}" class="mt-9 inline-flex min-h-12 w-full items-center justify-center gap-3 rounded-full border border-[var(--strength-accent)] px-8 font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.14em] text-[var(--strength-accent)] transition duration-300 hover:-translate-y-1 hover:scale-[1.02] hover:bg-[var(--strength-accent-fill)] hover:text-[var(--strength-accent-ink)] sm:w-auto">
                        {{ data_get($copy, 'programs.cta_label') }}
                        <x-tenant.website.strength-icon name="arrow-right" class="h-4 w-4" />
                    </a>
                </div>
            </div>
        </section>

        {{-- Memberships --------------------------------------------------- --}}
        <section id="strength-memberships" class="bg-[radial-gradient(circle_at_50%_0%,rgba(255,255,255,0.05),transparent_30rem),linear-gradient(180deg,#000_0%,#070707_100%)] px-5 py-14 sm:px-8 lg:py-20">
            <div class="mx-auto max-w-[75rem]">
                <div data-strength-reveal class="mx-auto max-w-3xl text-center">
                    <p class="font-[var(--tenant-font-mono)] text-[0.68rem] font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">{{ data_get($copy, 'memberships.eyebrow') }}</p>
                    <h2 class="mt-4 font-[var(--tenant-font-display)] text-[1.75rem] font-black uppercase leading-tight text-white sm:text-5xl">{{ data_get($copy, 'memberships.heading') }}</h2>
                </div>

                @if ($membershipPlanCount > 0)
                    <div data-strength-plan-grid class="mt-11 grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                        @foreach ($membershipPlans as $index => $plan)
                            @php $isFeatured = $index === $featuredPlanIndex; @endphp
                            <article data-strength-membership-card data-featured="{{ $isFeatured ? 'true' : 'false' }}" @class([
                                'flex flex-col rounded-2xl border p-6 transition duration-300 hover:-translate-y-1 sm:p-7',
                                'border-white bg-white text-black shadow-[0_34px_110px_rgba(255,255,255,0.16),0_0_42px_rgba(255,255,255,0.08)]' => $isFeatured,
                                'border-white/10 bg-[linear-gradient(145deg,rgba(255,255,255,0.065),rgba(255,255,255,0.02))] text-white shadow-[inset_0_1px_0_rgba(255,255,255,0.07)] hover:border-white/24 hover:bg-white/[0.06]' => ! $isFeatured,
                            ])>
                                <span @class([
                                    'inline-flex self-start rounded-full px-3.5 py-1.5 font-[var(--tenant-font-mono)] text-[0.62rem] font-bold uppercase tracking-[0.16em]',
                                    'bg-black text-white' => $isFeatured,
                                    'border border-[var(--strength-accent)]/45 bg-[var(--strength-accent)]/10 text-[var(--strength-accent)]' => ! $isFeatured,
                                ])>{{ $planBadge($plan, $isFeatured) }}</span>

                                <h3 @class([
                                    'mt-6 font-[var(--tenant-font-display)] text-lg font-black uppercase tracking-tight',
                                    'text-black' => $isFeatured,
                                    'text-white' => ! $isFeatured,
                                ])>{{ $plan['name'] }}</h3>

                                @php($planAudience = (string) data_get($plan, 'audience', 'anyone'))
                                @if ($planAudience !== 'anyone')
                                    <span data-strength-plan-audience @class([
                                        'mt-3 inline-flex self-start rounded-full px-3 py-1 font-[var(--tenant-font-mono)] text-[0.6rem] font-bold uppercase tracking-[0.14em]',
                                        'border border-black/16 bg-black/5 text-black/62' => $isFeatured,
                                        'border border-white/12 bg-white/[0.05] text-white/62' => ! $isFeatured,
                                    ])>{{ __('website.ui.plan_audience_'.$planAudience) }}</span>
                                @endif

                                <div class="mt-2 flex flex-wrap items-end gap-x-2">
                                    <p @class([
                                        'font-[var(--tenant-font-display)] text-[2.6rem] font-black leading-none',
                                        'text-black' => $isFeatured,
                                        'text-white' => ! $isFeatured,
                                    ])>{{ $plan['price'] }}</p>
                                    @if ($planBillingLabel($plan) !== '')
                                        <p @class([
                                            'pb-1 font-[var(--tenant-font-mono)] text-[0.62rem] uppercase tracking-[0.14em]',
                                            'text-black/55' => $isFeatured,
                                            'text-white/55' => ! $isFeatured,
                                        ])>{{ $planBillingLabel($plan) }}</p>
                                    @endif
                                </div>

                                @if ($plan['description'] !== '')
                                    <p @class([
                                        'mt-4 text-sm leading-6',
                                        'text-black/62' => $isFeatured,
                                        'text-white/62' => ! $isFeatured,
                                    ])>{{ $plan['description'] }}</p>
                                @endif

                                @if (count($planFeatures($plan)) > 0)
                                    <ul @class([
                                        'mt-6 space-y-3 text-sm leading-6',
                                        'text-black/72' => $isFeatured,
                                        'text-white/70' => ! $isFeatured,
                                    ])>
                                        @foreach ($planFeatures($plan) as $feature)
                                            <li class="flex items-start gap-3">
                                                <span @class([
                                                    'mt-0.5 shrink-0',
                                                    'text-black/70' => $isFeatured,
                                                    'text-[var(--strength-accent)]' => ! $isFeatured,
                                                ])>
                                                    <x-tenant.website.strength-icon name="check" class="h-4 w-4" />
                                                </span>
                                                <span>{{ $feature }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif

                                {{-- Fixed gap above the button, then mt-auto drops it to the
                                     card floor so buttons line up across uneven cards. --}}
                                <div aria-hidden="true" class="h-8"></div>
                                <a href="{{ $planCtaHref($plan) }}" @class([
                                    'mt-auto inline-flex min-h-12 w-full items-center justify-center rounded-lg px-5 font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.14em] transition duration-300 hover:scale-[1.02]',
                                    'bg-black text-white hover:bg-[#1a1a1a]' => $isFeatured,
                                    'bg-[var(--strength-accent-fill)] text-[var(--strength-accent-ink)] hover:bg-[var(--strength-accent-hover)]' => ! $isFeatured,
                                ])>
                                    Choose Plan
                                </a>
                            </article>
                        @endforeach
                    </div>
                @else
                    <p class="mx-auto mt-10 max-w-2xl rounded-2xl border border-white/10 bg-white/[0.03] p-6 text-center text-sm leading-6 text-white/62">{{ data_get($copy, 'memberships.empty_state') }}</p>
                @endif
            </div>
        </section>

        {{-- Location ------------------------------------------------------ --}}
        <section class="bg-[#070707] px-5 pb-14 sm:px-8 lg:pb-16">
            <div data-strength-reveal class="mx-auto flex max-w-[75rem] flex-col gap-6 rounded-2xl border border-white/12 bg-[linear-gradient(135deg,rgba(255,255,255,0.10),rgba(255,255,255,0.03))] p-6 shadow-[0_32px_100px_rgba(0,0,0,0.62),inset_0_1px_0_rgba(255,255,255,0.10)] sm:p-8 lg:flex-row lg:items-center lg:justify-between">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-center">
                    <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/45 bg-[var(--strength-accent)]/10 text-[var(--strength-accent)]">
                        <x-tenant.website.strength-icon name="pin" class="h-7 w-7" />
                    </span>
                    <div>
                        <h2 class="font-[var(--tenant-font-display)] text-xl font-black uppercase leading-tight text-white sm:text-2xl">Visit {{ $visitGymName }}</h2>
                        <p class="mt-2 max-w-2xl text-sm leading-6 text-white/64">
                            {{ $address !== '' ? $address : ($website['gym']['email'] !== '' ? $website['gym']['email'] : 'Contact the team for directions, opening hours, and the best way to start.') }}
                        </p>
                    </div>
                </div>
                <a href="{{ $directionsHref }}" @if ($address !== '') target="_blank" rel="noopener" @endif class="inline-flex min-h-12 w-full shrink-0 items-center justify-center rounded-full bg-[var(--strength-accent-fill)] px-8 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] transition duration-300 hover:-translate-y-1 hover:scale-[1.02] hover:bg-[var(--strength-accent-hover)] lg:w-auto">
                    {{ data_get($copy, 'callout.cta_label', 'Get Directions') }}
                </a>
            </div>
        </section>

        {{-- Closing CTA --------------------------------------------------- --}}
        <section data-strength-final-day-pass class="bg-black px-5 pb-16 sm:px-8 lg:pb-20">
            <div data-strength-reveal class="relative isolate mx-auto overflow-hidden rounded-2xl border border-white/12 bg-black">
                <img src="{{ $website['content']['home']['story']['media_url'] }}" alt="{{ $website['gym']['name'] }} training floor" class="absolute inset-0 h-full w-full object-cover opacity-45">
                <div aria-hidden="true" class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.97),rgba(0,0,0,0.80)_46%,rgba(0,0,0,0.30))]"></div>
                <div class="relative mx-auto grid max-w-[75rem] gap-10 px-6 py-12 sm:px-10 lg:grid-cols-[1fr_auto] lg:items-center lg:py-16">
                    <div>
                        <h2 class="font-[var(--tenant-font-display)] text-[1.75rem] font-black uppercase leading-[1.06] text-white sm:text-4xl lg:text-[3rem]">
                            {{ data_get($copy, 'cta.heading') }}<br>
                            <span class="text-[var(--strength-accent)]">{{ data_get($copy, 'cta.heading_accent') }}</span>
                        </h2>
                        <p class="mt-5 max-w-md text-sm leading-7 text-white/72">{{ $ctaCopy }}</p>

                        @if (count($ctaItems) > 0)
                            <div class="mt-9 flex flex-wrap gap-8">
                                @foreach ($ctaItems as $item)
                                    <div class="flex items-center gap-3">
                                        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/60 text-[var(--strength-accent)]">
                                            <x-tenant.website.strength-icon :name="$item['icon'] ?? 'bolt'" class="h-5 w-5" />
                                        </span>
                                        <div class="min-w-0">
                                            <p class="font-[var(--tenant-font-display)] text-[0.8rem] font-black uppercase tracking-tight text-white">{{ $item['title'] }}</p>
                                            <p class="mt-0.5 text-xs leading-5 text-white/60">{{ $item['copy'] }}</p>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <a href="{{ $dayPassHref }}" class="inline-flex min-h-14 w-full items-center justify-center gap-3 rounded-full bg-[var(--strength-accent-fill)] px-9 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_18px_60px_rgba(var(--strength-accent-rgb),0.28)] transition duration-300 hover:-translate-y-1 hover:scale-[1.02] hover:bg-[var(--strength-accent-hover)] lg:w-auto">
                        {{ data_get($copy, 'cta.cta_label') }}
                        <x-tenant.website.strength-icon name="arrow-right" class="h-4 w-4" />
                    </a>
                </div>
            </div>
        </section>

        <div data-strength-mobile-join-bar class="fixed inset-x-0 bottom-0 z-40 border-t border-white/12 bg-black/82 px-4 py-3 shadow-[0_-18px_50px_rgba(0,0,0,0.62)] backdrop-blur-xl lg:hidden">
            <a href="{{ $dayPassHref }}" class="flex min-h-14 w-full items-center justify-center rounded-full bg-[var(--strength-accent-fill)] px-6 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_0_30px_rgba(var(--strength-accent-rgb),0.28)]">
                {{ $heroCtaLabel }}
            </a>
        </div>
    </div>
@endsection

@section('scripts')
    @parent
    @include('tenant.templates.partials.strength-reveal-script')
@endsection
