@extends('tenant.templates.layout')

@section('seo_title')
Memberships & Pricing — {{ $website['gym']['name'] }}
@endsection
@section('seo_description')
Join {{ $website['gym']['name'] }}. Browse our membership plans and find the option that fits your training goals. No fluff — just serious programming and expert coaching.
@endsection
@section('seo_keywords')
{{ $website['gym']['name'] }} membership, gym membership, strength training membership, fitness plans, monthly gym membership
@endsection

@section('content')
    @php
        $plans = array_values($website['plans']);
        $pricingPlans = $plans;
        $planCount = count($pricingPlans);
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : '/';
        $planCtaHref = fn (array $plan): string => $plan['checkout_path'] ?: $contactHref;
        $compactPrice = function (array $plan): string {
            $price = trim((string) $plan['price']);

            return preg_replace('/(?<=\d)\.00(?!\d)/', '', $price) ?: $price;
        };
        $billingSlug = fn (array $plan): string => strtolower(str_replace('_', ' ', trim((string) $plan['billing'])));
        // How often a plan bills, as a count of days, weeks, months or years.
        // The billing text is the plan's description ("monthly", "quarterly",
        // "bi annual", "12 monthly"), so "bi annual" is six months, not a year,
        // and twelve months reads as a year. Null for one-off or unknown.
        $billingCycle = function (array $plan) use ($billingSlug): ?array {
            $billing = $billingSlug($plan);

            if ($billing === '' || str_contains($billing, 'one-off')) {
                return null;
            }

            $count = preg_match('/^(\d+)\s+/', $billing, $matches) === 1 ? max(1, (int) $matches[1]) : 1;
            [$multiplier, $unit] = match (true) {
                str_contains($billing, 'bi annual'), str_contains($billing, 'semi annual') => [6, 'month'],
                str_contains($billing, 'quarter') => [3, 'month'],
                str_contains($billing, 'year'), str_contains($billing, 'annual') => [1, 'year'],
                str_contains($billing, 'month') => [1, 'month'],
                str_contains($billing, 'week') => [1, 'week'],
                str_contains($billing, 'day'), str_contains($billing, 'daily') => [1, 'day'],
                default => [0, ''],
            };

            if ($unit === '') {
                return null;
            }

            $count *= $multiplier;

            if ($unit === 'month' && $count % 12 === 0) {
                $count = intdiv($count, 12);
                $unit = 'year';
            }

            return ['count' => $count, 'unit' => $unit];
        };
        $isDayPass = fn (array $plan): bool => (bool) ($plan['is_day_pass'] ?? false);
        $billingPeriodLabel = function (array $plan) use ($billingSlug, $billingCycle): string {
            $billing = $billingSlug($plan);
            $cycle = $billingCycle($plan);

            return match (true) {
                $billing === '' => '',
                str_contains($billing, 'one-off') => 'per visit',
                $cycle === null => 'per '.$billing,
                $cycle['count'] === 1 => 'per '.$cycle['unit'],
                default => 'per '.$cycle['count'].' '.$cycle['unit'].'s',
            };
        };
        $billingSummary = function (array $plan) use ($billingSlug, $billingCycle): string {
            $billing = $billingSlug($plan);
            $cycle = $billingCycle($plan);

            return match (true) {
                $billing === '' => 'Simple membership',
                str_contains($billing, 'one-off') => '',
                $cycle === null => 'Billed '.$billing,
                $cycle['count'] > 1 => 'Billed every '.$cycle['count'].' '.$cycle['unit'].'s',
                default => match ($cycle['unit']) {
                    'year' => 'Billed annually',
                    'month' => 'Billed monthly',
                    'week' => 'Billed weekly',
                    default => 'Billed daily',
                },
            };
        };
        $planPersona = function (array $plan, bool $isHighlighted = false) use ($billingCycle, $isDayPass): string {
            $cycle = $billingCycle($plan);

            return match (true) {
                ($cycle['unit'] ?? '') === 'year' => 'Best Value',
                ($cycle['unit'] ?? '') === 'month' && $cycle['count'] > 1 => 'Transformation Plan',
                ($cycle['unit'] ?? '') === 'month' => 'Built For Consistency',
                $isDayPass($plan) => 'Start Smart',
                $isHighlighted => 'Best Value',
                default => 'Performance Membership',
            };
        };
        $featuredPlan = collect($pricingPlans)->first(fn (array $plan): bool => (bool) data_get($plan, 'is_featured'));

        if (! is_array($featuredPlan)) {
            // Nothing featured by the gym, so lead with its first ongoing
            // monthly plan. Who a plan is sold to never decides this.
            $featuredPlan = collect($pricingPlans)->first(function (array $plan) use ($billingCycle): bool {
                $name = strtolower((string) $plan['name']);

                return $billingCycle($plan) === ['count' => 1, 'unit' => 'month']
                    && ! str_contains($name, 'day')
                    && ! str_contains($name, 'session')
                    && ! str_contains($name, 'pass');
            });
        }

        if (! is_array($featuredPlan)) {
            $featuredPlan = collect($pricingPlans)->first(fn (array $plan): bool => ! str_contains(strtolower((string) $plan['name']), 'day'));
        }

        $featuredPlanId = is_array($featuredPlan) ? (string) data_get($featuredPlan, 'id', '') : '';
        $isFeaturedPlan = fn (array $plan): bool => $featuredPlanId !== '' && (string) data_get($plan, 'id', '') === $featuredPlanId;
        $dayPassPlan = collect($pricingPlans)->first($isDayPass);
        $hasDayPass = is_array($dayPassPlan);
        $membershipCtaHref = $hasDayPass ? $planCtaHref($dayPassPlan) : '#plans';
        $membershipCtaLabel = $hasDayPass ? 'Start With Day Pass' : 'Choose Your Membership';
        $planIcon = function (array $plan) use ($isDayPass): string {
            $name = strtolower((string) $plan['name']);
            $audience = (string) data_get($plan, 'audience', 'anyone');

            return match (true) {
                $audience === 'women' => 'women',
                $audience === 'men' => 'men',
                str_contains($name, 'annual') => 'annual',
                str_contains($name, 'weekly') => 'weekly',
                $isDayPass($plan) => 'pass',
                default => 'strength',
            };
        };
        $planBenefits = function (array $plan) use ($billingCycle, $isDayPass): array {
            $name = strtolower((string) $plan['name']);
            $cycle = $billingCycle($plan);
            $cycleUnit = $cycle['unit'] ?? '';
            $audience = (string) data_get($plan, 'audience', 'anyone');
            // A plan sold to one gender says so in its first benefit line, so a
            // visitor can tell the two prices apart without reading the names.
            $accessLine = match ($audience) {
                'women' => 'Women-only gym access',
                'men' => 'Men-only gym access',
                default => 'Gym access',
            };

            // Only a plan whose members really can train at any hour says 24/7.
            if ((bool) data_get($plan, 'has_24_7_access', false)) {
                $accessLine = '24/7 '.lcfirst($accessLine);
            }

            // A contract plan states its minimum term where a rolling plan
            // says the member can leave.
            $minimumContractMonths = (int) data_get($plan, 'minimum_contract_months', 0);
            $contractLine = $minimumContractMonths > 0 ? 'Minimum '.$minimumContractMonths.'-month contract' : null;

            $defaults = match (true) {
                $cycleUnit === 'week' || str_contains($name, 'weekly') => [
                    $contractLine === null ? 'Flexible week-by-week access' : $accessLine,
                    'Premium strength equipment',
                    $contractLine ?? 'No contract',
                ],
                $isDayPass($plan) => [
                    'One-day access',
                    'All equipment',
                    'No contract',
                ],
                $cycleUnit === 'year' => [
                    $accessLine,
                    'Save versus monthly',
                    'Premium strength equipment',
                ],
                $cycleUnit === 'month' && $cycle['count'] > 1 => [
                    $accessLine,
                    $cycle['count'].' months of training',
                    'Premium strength equipment',
                ],
                $cycleUnit === 'month' && (str_contains($name, 'monthly') || $audience !== 'anyone') => [
                    $accessLine,
                    'Premium strength equipment',
                    $contractLine ?? 'Cancel anytime',
                ],
                default => null,
            };

            if ($defaults === null) {
                $customItems = collect((array) data_get($plan, 'features', []))
                    ->map(fn (string $item): string => trim($item))
                    ->filter()
                    ->unique()
                    ->take(4)
                    ->values()
                    ->all();

                $defaults = array_values(array_filter([
                    $plan['description'] !== '' ? $plan['description'] : null,
                    ...$customItems,
                    'Premium strength equipment',
                    'Clear membership terms',
                ]));
            }

            return collect($defaults)
                ->map(fn (string $item): string => trim($item))
                ->filter()
                ->unique()
                ->take(3)
                ->values()
                ->all();
        };
        $benefits = [
            ['title' => 'Expert Coached Support', 'copy' => 'Train with purpose, not guesswork.', 'icon' => 'coach'],
            ['title' => 'Flexible Access', 'copy' => 'Choose the level that fits your schedule.', 'icon' => 'access'],
            ['title' => 'Clear & Simple Billing', 'copy' => 'Straightforward prices. No hidden fees.', 'icon' => 'billing'],
            ['title' => 'Focused on Progress', 'copy' => 'Build strength with structure.', 'icon' => 'progress'],
        ];
        $testimonials = data_get($template, 'copy_defaults.home.testimonials', []);
    @endphp

    <div data-page-identity="strength-memberships-platform" data-strength-cinema="memberships" class="bg-[radial-gradient(circle_at_50%_0%,rgba(var(--strength-accent-rgb),0.08),transparent_30rem),linear-gradient(180deg,#020202_0%,#090909_42%,#000_100%)]">

        {{-- HERO --}}
        <section data-strength-memberships-hero class="relative isolate min-h-[42rem] overflow-hidden border-b border-white/10 bg-black lg:min-h-[88vh]">
            <img src="{{ $website['content']['memberships']['hero']['media_url'] }}" alt="{{ $website['gym']['name'] }} memberships" class="absolute inset-0 h-full w-full object-cover opacity-82">
            <div class="absolute inset-0 bg-[linear-gradient(104deg,rgba(0,0,0,0.98)_0%,rgba(0,0,0,0.91)_33%,rgba(0,0,0,0.42)_62%,rgba(0,0,0,0.96)_100%)]"></div>
            <div class="absolute inset-x-0 bottom-0 h-80 bg-gradient-to-t from-black via-black/75 to-transparent"></div>
            <div class="absolute -left-32 top-1/4 h-[38rem] w-[38rem] rounded-full bg-[var(--strength-accent)]/8 blur-[170px]"></div>

            <div data-strength-hero-content class="relative mx-auto flex min-h-[42rem] max-w-[72rem] items-end px-5 pb-12 pt-28 sm:px-8 lg:min-h-[88vh] lg:pb-24">
                <div class="max-w-4xl">
                    <p class="font-[var(--tenant-font-mono)] text-[0.68rem] uppercase tracking-[0.28em] text-[var(--strength-accent)]">Memberships</p>
                    <h1 class="mt-5 font-[var(--tenant-font-display)] text-[clamp(2rem,8.5vw,8.4rem)] font-black uppercase leading-[1.2] tracking-tight text-white lg:leading-[0.84]">
                        Flexible<br>
                        Memberships<br>
                        <span class="text-[var(--strength-accent)]">Built Around You</span>
                    </h1>
                    <p class="mt-5 max-w-lg text-base leading-7 text-white/68">Choose a plan, start with confidence, and train with clear next steps from day one.</p>

                    <div class="mt-8 flex flex-col gap-3.5 sm:flex-row sm:flex-wrap">
                        <a href="{{ $hasDayPass ? '#day-pass' : '#plans' }}" class="group inline-flex min-h-[3.25rem] w-full items-center justify-center gap-2.5 rounded-full border border-[var(--strength-accent)] bg-[var(--strength-accent-fill)] px-8 font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_8px_40px_rgba(var(--strength-accent-rgb),0.28)] transition-all duration-300 hover:-translate-y-0.5 hover:scale-[1.02] hover:shadow-[0_14px_60px_rgba(var(--strength-accent-rgb),0.5)] sm:min-h-[3.5rem] sm:w-auto">
                            {{ $membershipCtaLabel }}
                            <span aria-hidden="true" class="text-sm font-bold leading-none transition-transform duration-200 group-hover:translate-x-0.5">›</span>
                        </a>
                        <a href="#plans" class="inline-flex min-h-[3.25rem] w-full items-center justify-center rounded-full border border-white/28 px-8 font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-white transition-all duration-300 hover:-translate-y-0.5 hover:border-[var(--strength-accent)] hover:text-[var(--strength-accent)] sm:min-h-[3.5rem] sm:w-auto">
                            View Plans
                        </a>
                    </div>

                    <div data-strength-hero-stats-strip class="mt-10 grid max-w-[38rem] overflow-hidden rounded-2xl border border-white/10 bg-white/[0.045] shadow-[0_20px_70px_rgba(0,0,0,0.55),inset_0_1px_0_rgba(255,255,255,0.08)] backdrop-blur-md sm:grid-cols-3">
                        <div class="flex items-center gap-3.5 border-b border-white/10 px-5 py-4 sm:border-b-0 sm:border-r">
                            <span data-strength-membership-stat-icon class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--strength-accent)]/24 bg-[var(--strength-accent)]/9 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.08)]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 6h13"></path><path d="M8 12h13"></path><path d="M8 18h13"></path><path d="M3 6h.01"></path><path d="M3 12h.01"></path><path d="M3 18h.01"></path></svg>
                            </span>
                            <div>
                                <p class="font-[var(--tenant-font-display)] text-sm font-black uppercase text-white">{{ $planCount }} Plan{{ $planCount === 1 ? '' : 's' }}</p>
                                <p class="text-[0.65rem] text-white/50">For every goal</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-3.5 border-b border-white/10 px-5 py-4 sm:border-b-0 sm:border-r">
                            <span data-strength-membership-stat-icon class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--strength-accent)]/24 bg-[var(--strength-accent)]/9 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.08)]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4"></path><path d="M16 2v4"></path><path d="M3 10h18"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect></svg>
                            </span>
                            <div>
                                <p class="font-[var(--tenant-font-display)] text-sm font-black uppercase text-white">{{ $hasDayPass ? 'Day Pass' : 'Memberships' }}</p>
                                <p class="text-[0.65rem] text-white/50">Train on your terms</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-3.5 px-5 py-4">
                            <span data-strength-membership-stat-icon class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--strength-accent)]/24 bg-[var(--strength-accent)]/9 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.08)]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-8 0v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                            </span>
                            <div>
                                <p class="font-[var(--tenant-font-display)] text-sm font-black uppercase text-white">Support</p>
                                <p class="text-[0.65rem] text-white/50">We've got your back</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- PLANS --}}
        <section id="plans" data-strength-pricing-section class="bg-[radial-gradient(ellipse_70%_35%_at_50%_0%,rgba(var(--strength-accent-rgb),0.1),transparent_42rem),linear-gradient(180deg,#000_0%,#080808_50%,#000_100%)] px-5 py-16 sm:px-8 lg:py-32">
            <div class="mx-auto max-w-[72rem]">
                <div class="mx-auto max-w-xl text-center">
                    <p class="font-[var(--tenant-font-mono)] text-[0.68rem] uppercase tracking-[0.24em] text-[var(--strength-accent)]">Compare plans</p>
                    <h2 class="mt-4 font-[var(--tenant-font-display)] text-[1.75rem] font-black uppercase leading-tight text-white sm:text-4xl lg:text-6xl">Memberships Made Simple.</h2>
                    <p class="mt-5 text-base leading-7 text-white/58">No contracts buried in small print. Clear plans, premium access, real results.</p>
                </div>

                <div data-strength-pricing-grid class="mt-10 grid items-stretch gap-x-6 gap-y-10 sm:grid-cols-2 lg:mt-16 lg:grid-cols-3 lg:gap-x-8 lg:gap-y-14">
                    @forelse ($pricingPlans as $plan)
                        @php($isHighlighted = $isFeaturedPlan($plan))
                        <article
                            data-strength-pricing-card
                            @if ($isHighlighted) data-featured-plan="most-popular" @endif
                            @class([
                                'group relative isolate flex min-h-0 flex-col rounded-2xl border p-5 transition-all duration-300 ease-out lg:min-h-[32rem] lg:p-9',
                                'z-20 border-[var(--strength-accent)] bg-[linear-gradient(180deg,rgba(var(--strength-accent-rgb),0.18)_0%,#111806_38%,#050505_100%)] pt-12 shadow-[0_0_0_2px_rgba(var(--strength-accent-rgb),0.68),0_0_70px_rgba(var(--strength-accent-rgb),0.38),0_35px_120px_rgba(0,0,0,0.72)] hover:-translate-y-[8px] hover:shadow-[0_0_0_2px_rgba(var(--strength-accent-rgb),0.88),0_0_95px_rgba(var(--strength-accent-rgb),0.52),0_45px_150px_rgba(0,0,0,0.84)] lg:scale-[1.08] lg:[transform-origin:center_top]' => $isHighlighted,
                                'border-white/[0.06] bg-[linear-gradient(180deg,#111_0%,#0a0a0a_100%)] shadow-[0_18px_55px_rgba(0,0,0,0.55)] hover:-translate-y-[6px] hover:border-white/15 hover:shadow-[0_28px_75px_rgba(0,0,0,0.72),0_0_28px_rgba(var(--strength-accent-rgb),0.08)]' => ! $isHighlighted,
                            ])
                        >
                            @if ($isHighlighted)
                                <span data-strength-featured-halo aria-hidden="true" class="pointer-events-none absolute -inset-5 -z-10 rounded-[2rem] bg-[var(--strength-accent)]/20 opacity-85 blur-2xl transition-opacity duration-300 group-hover:opacity-100"></span>
                                <span data-strength-featured-badge class="absolute -top-5 left-1/2 z-10 -translate-x-1/2 whitespace-nowrap rounded-full bg-[var(--strength-accent-fill)] px-6 py-2 font-[var(--tenant-font-mono)] text-[0.66rem] font-bold uppercase tracking-[0.18em] text-[var(--strength-accent-ink)] shadow-[0_10px_42px_rgba(var(--strength-accent-rgb),0.38)]">Most Popular</span>
                            @endif

                            {{-- Icon + badge row --}}
                            <div class="flex items-start justify-between gap-3">
                                <span data-strength-plan-icon @class([
                                    'inline-flex h-12 w-12 items-center justify-center rounded-xl border',
                                    'border-[var(--strength-accent)]/38 bg-[var(--strength-accent)]/10 text-[var(--strength-accent)]',
                                ])>
                                    <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        @switch($planIcon($plan))
                                            @case('women')
                                                <path d="M12 14a5 5 0 1 0 0-10 5 5 0 0 0 0 10Z"></path><path d="M12 14v7"></path><path d="M9 18h6"></path>
                                                @break
                                            @case('men')
                                                <circle cx="10" cy="14" r="6"></circle><path d="M16 3h5v5"></path><path d="m21 3-6.75 6.75"></path>
                                                @break
                                            @case('annual')
                                                <path d="M8 2v4"></path><path d="M16 2v4"></path><path d="M3 10h18"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect>
                                                @break
                                            @case('weekly')
                                                <path d="M3 8h18"></path><path d="M7 4v16"></path><path d="M17 4v16"></path>
                                                @break
                                            @case('pass')
                                                <path d="M4 6h16v12H4z"></path><path d="M8 10h.01"></path><path d="M8 14h8"></path>
                                                @break
                                            @default
                                                <path d="M6 7v10"></path><path d="M18 7v10"></path><path d="M3 12h18"></path><path d="M9 9v6"></path><path d="M15 9v6"></path>
                                        @endswitch
                                    </svg>
                                </span>
                                @php($planAudience = (string) data_get($plan, 'audience', 'anyone'))
                                @if ($planAudience !== 'anyone')
                                    <span data-strength-plan-audience class="inline-flex items-center rounded-full border border-white/12 bg-white/[0.05] px-3.5 py-1.5 font-[var(--tenant-font-mono)] text-[0.6rem] uppercase tracking-[0.14em] text-white/62">{{ __('website.ui.plan_audience_'.$planAudience) }}</span>
                                @endif
                            </div>

                            {{-- Name --}}
                            <h3 class="mt-5 font-[var(--tenant-font-display)] text-2xl font-black uppercase leading-tight text-white sm:text-[1.6rem]">{{ $plan['name'] }}</h3>
                            <p data-strength-plan-persona class="mt-2 font-[var(--tenant-font-mono)] text-[0.64rem] font-bold uppercase tracking-[0.14em] text-[var(--strength-accent)]/80">{{ $planPersona($plan, $isHighlighted) }}</p>

                            @if ($isHighlighted)
                                <p class="mt-1.5 font-[var(--tenant-font-mono)] text-[0.64rem] uppercase tracking-[0.1em] text-white/44">Best value for consistent training</p>
                            @endif

                            {{-- Price --}}
                            <div class="mt-6 border-t pt-6 @if ($isHighlighted) border-[var(--strength-accent)]/18 @else border-white/10 @endif">
                                <p data-strength-price-line class="font-[var(--tenant-font-display)] font-black leading-none tracking-tight text-white">
                                    <span data-strength-price-amount class="block whitespace-nowrap text-[clamp(2.25rem,6vw,5.25rem)]">{{ $compactPrice($plan) }}</span>
                                    @if ($billingPeriodLabel($plan) !== '')
                                        <span data-strength-price-sub class="mt-2 block font-[var(--tenant-font-mono)] text-sm font-bold uppercase tracking-[0.08em] text-[var(--strength-accent)]/70">{{ $billingPeriodLabel($plan) }}</span>
                                    @endif
                                </p>
                            </div>

                            {{-- Billing pill --}}
                            @if ($billingSummary($plan) !== '')
                                <div class="mt-4">
                                    <span data-strength-plan-billing @class([
                                        'inline-flex items-center rounded-full border px-3.5 py-1.5 font-[var(--tenant-font-mono)] text-[0.6rem] uppercase tracking-[0.14em]',
                                        'border-[var(--strength-accent)]/20 bg-[var(--strength-accent)]/7 text-[var(--strength-accent)]/75' => $isHighlighted,
                                        'border-white/10 bg-white/[0.045] text-white/50' => ! $isHighlighted,
                                    ])>{{ $billingSummary($plan) }}</span>
                                </div>
                            @endif

                            {{-- Benefits --}}
                            <ul class="mt-6 flex-1 space-y-2.5 text-sm leading-6">
                                @foreach ($planBenefits($plan) as $benefit)
                                    <li data-strength-plan-benefit class="flex items-start gap-3 text-white/70">
                                        <span class="mt-0.5 inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full text-[var(--strength-accent)]">
                                            <svg aria-hidden="true" class="h-3.5 w-3.5" viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 7 2.5 2.5L11 4"></path></svg>
                                        </span>
                                        <span>{{ $benefit }}</span>
                                    </li>
                                @endforeach
                            </ul>

                            {{-- CTA --}}
                            <a
                                href="{{ $planCtaHref($plan) }}"
                                class="mt-6 flex min-h-12 w-full items-center justify-center rounded-[10px] border border-[var(--strength-accent)] bg-[var(--strength-accent-fill)] font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_10px_34px_rgba(var(--strength-accent-rgb),0.18)] transition-all duration-300 hover:scale-[1.02] hover:shadow-[0_0_15px_rgba(var(--strength-accent-rgb),0.4)]"
                            >
                                {{ __('website.ui.choose_plan') }}
                            </a>
                        </article>
                    @empty
                        <div class="rounded-2xl border border-white/10 bg-white/[0.03] p-7 text-sm text-white/56 sm:col-span-2 lg:col-span-3">
                            Memberships are being finalised. Contact the team and we'll help you get started.
                        </div>
                    @endforelse
                </div>
            </div>
        </section>

        {{-- BENEFITS STRIP --}}
        <section data-strength-benefit-strip class="border-y border-white/8 bg-black px-5 py-12 sm:px-8 lg:py-20">
            <div class="mx-auto max-w-[72rem]">
                <div data-strength-benefits-grid class="grid overflow-hidden rounded-2xl bg-white/[0.04] outline outline-1 outline-white/8 md:grid-cols-2 xl:grid-cols-4">
                    @foreach ($benefits as $i => $benefit)
                        <article @class([
                            'flex gap-4 bg-[#080808] p-5 transition-all duration-300 hover:-translate-y-1 hover:bg-[#0e0e0e] lg:gap-5 lg:p-7 xl:p-8',
                            'md:border-r md:border-white/8' => $i % 2 === 0 && $i < 3,
                            'md:border-t md:border-white/8 xl:border-t-0' => $i >= 2,
                            'xl:border-r xl:border-white/8' => $i < 3,
                        ])>
                            <span class="inline-flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl border border-[var(--strength-accent)]/22 bg-[var(--strength-accent)]/9 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.08)]">
                                <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                                    @switch($benefit['icon'])
                                        @case('coach')
                                            <path d="M12 12a4 4 0 1 0-4-4 4 4 0 0 0 4 4Z"></path><path d="M4 21a8 8 0 0 1 16 0"></path>
                                            @break
                                        @case('access')
                                            <path d="M9 12h6"></path><path d="M12 9v6"></path><circle cx="12" cy="12" r="9"></circle>
                                            @break
                                        @case('billing')
                                            <path d="M6 7h12"></path><path d="M6 12h12"></path><path d="M6 17h8"></path><rect x="3" y="3" width="18" height="18" rx="2"></rect>
                                            @break
                                        @default
                                            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
                                    @endswitch
                                </svg>
                            </span>
                            <div>
                                <h3 class="font-[var(--tenant-font-display)] text-sm font-black uppercase leading-tight text-[var(--strength-accent)]">{{ $benefit['title'] }}</h3>
                                <p class="mt-2 text-sm leading-6 text-white/58">{{ $benefit['copy'] }}</p>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- TESTIMONIALS --}}
        <section data-strength-social-proof class="bg-black px-5 py-12 sm:px-8 lg:py-28">
            <div class="mx-auto max-w-[72rem]">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <p class="font-[var(--tenant-font-mono)] text-[0.68rem] uppercase tracking-[0.24em] text-[var(--strength-accent)]">Member proof</p>
                        <h2 class="mt-4 font-[var(--tenant-font-display)] text-[1.75rem] font-black uppercase leading-tight text-white sm:text-4xl">Train with structure.<br>Stay for progress.</h2>
                    </div>
                    <div class="flex items-center gap-2.5 self-start rounded-full border border-[var(--strength-accent)]/22 bg-[var(--strength-accent)]/9 px-5 py-2.5 sm:self-auto">
                        <span class="flex gap-px text-[var(--strength-accent)]" aria-hidden="true">
                            @for ($i = 0; $i < 5; $i++)
                                <svg class="h-4 w-4 fill-current" viewBox="0 0 20 20"><path d="m10 1.8 2.4 5 5.5.8-4 3.9.9 5.5-4.8-2.6L5.2 17l.9-5.5-4-3.9 5.5-.8L10 1.8Z"></path></svg>
                            @endfor
                        </span>
                        <span class="whitespace-nowrap font-[var(--tenant-font-mono)] text-[0.68rem] uppercase tracking-[0.1em] text-white/70">4.9 / 5 from 500+ members</span>
                    </div>
                </div>

                <div class="mt-10 grid gap-5 lg:grid-cols-3">
                    @foreach (array_slice($testimonials, 0, 3) as $testimonial)
                        <figure class="flex flex-col justify-between rounded-2xl border border-white/10 bg-[linear-gradient(145deg,rgba(255,255,255,0.058),rgba(255,255,255,0.016))] p-5 shadow-[inset_0_1px_0_rgba(255,255,255,0.07)] transition-all duration-300 hover:-translate-y-1 hover:border-[var(--strength-accent)]/25 hover:shadow-[0_18px_60px_rgba(var(--strength-accent-rgb),0.07)] sm:p-8">
                            <div>
                                <div class="flex gap-0.5 text-[var(--strength-accent)]" aria-hidden="true">
                                    @for ($i = 0; $i < 5; $i++)
                                        <svg class="h-5 w-5 fill-current" viewBox="0 0 20 20"><path d="m10 1.8 2.4 5 5.5.8-4 3.9.9 5.5-4.8-2.6L5.2 17l.9-5.5-4-3.9 5.5-.8L10 1.8Z"></path></svg>
                                    @endfor
                                </div>
                                <blockquote class="mt-6 text-base leading-7 text-white/76">"{{ $testimonial['quote'] }}"</blockquote>
                            </div>
                            <figcaption class="mt-6 font-[var(--tenant-font-mono)] text-[0.62rem] uppercase tracking-[0.18em] text-white/38">{{ $testimonial['name'] }}</figcaption>
                        </figure>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- DAY PASS --}}
        @if ($hasDayPass)
        <section id="day-pass" data-strength-day-pass-cta class="bg-black px-5 py-12 sm:px-8 lg:py-16">
            <div data-strength-offer-section class="mx-auto max-w-[72rem] overflow-hidden rounded-3xl border border-white/12 shadow-[0_48px_130px_rgba(0,0,0,0.65),inset_0_1px_0_rgba(255,255,255,0.07)]">
                <div class="grid lg:grid-cols-[55%_45%]">
                    <div class="bg-[linear-gradient(140deg,rgba(var(--strength-accent-rgb),0.1),rgba(255,255,255,0.04),rgba(4,4,4,0.99))] px-5 py-10 sm:px-10 lg:px-14 lg:py-16">
                        <p class="font-[var(--tenant-font-mono)] text-[0.68rem] font-bold uppercase tracking-[0.24em] text-[var(--strength-accent)]">Try it risk-free</p>
                        <h2 class="mt-5 font-[var(--tenant-font-display)] text-[1.75rem] font-black uppercase leading-tight text-white sm:text-4xl lg:text-6xl">Start With a Day Pass</h2>
                        <p class="mt-6 max-w-md text-base leading-7 text-white/62">Experience the floor, meet the coaching team, and feel the training before committing to a membership.</p>
                        <span class="mt-6 inline-flex rounded-full border border-[var(--strength-accent)]/22 bg-[var(--strength-accent)]/9 px-4 py-2 font-[var(--tenant-font-mono)] text-[0.65rem] uppercase tracking-[0.14em] text-[var(--strength-accent)]">No commitment. Just results.</span>

                        <div class="mt-8 flex flex-col gap-3.5 sm:flex-row sm:flex-wrap">
                            <a data-strength-day-pass-primary href="{{ $membershipCtaHref }}" class="group inline-flex min-h-[3.25rem] w-full items-center justify-center gap-2.5 rounded-full border border-[var(--strength-accent)] bg-[var(--strength-accent-fill)] px-8 font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_10px_44px_rgba(var(--strength-accent-rgb),0.24)] transition-all duration-300 hover:-translate-y-0.5 hover:scale-[1.02] hover:shadow-[0_16px_64px_rgba(var(--strength-accent-rgb),0.44)] sm:min-h-[3.5rem] sm:w-auto">
                                {{ $membershipCtaLabel }}
                                <span aria-hidden="true" class="text-sm font-bold leading-none transition-transform duration-200 group-hover:translate-x-0.5">›</span>
                            </a>
                            <a href="#plans" class="inline-flex min-h-[3.25rem] w-full items-center justify-center rounded-full border border-white/22 px-8 font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-white transition-all duration-300 hover:-translate-y-0.5 hover:border-[var(--strength-accent)] hover:text-[var(--strength-accent)] sm:min-h-[3.5rem] sm:w-auto">
                                Compare Plans
                            </a>
                        </div>
                    </div>

                    <div class="relative min-h-[24rem] border-t border-white/10 lg:border-l lg:border-t-0">
                        <img src="{{ $website['content']['memberships']['feature']['media_url'] }}" alt="{{ $website['gym']['name'] }} training floor" class="h-full w-full object-cover opacity-88">
                        <div class="absolute inset-0 bg-[linear-gradient(135deg,rgba(0,0,0,0.7),transparent_55%,rgba(0,0,0,0.38))]"></div>
                        <div class="absolute inset-0 bg-gradient-to-t from-black/55 via-transparent to-transparent"></div>
                        <div class="absolute bottom-7 right-7 text-right">
                            <p class="font-[var(--tenant-font-display)] text-2xl font-black uppercase leading-tight text-white">No commitment.</p>
                            <p class="font-[var(--tenant-font-display)] text-2xl font-black uppercase leading-tight text-[var(--strength-accent)]">Just results.</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
        @endif

        {{-- FINAL CTA --}}
        <section data-strength-final-cta class="bg-black px-5 pb-20 pt-8 sm:px-8 lg:pb-28">
            <div class="mx-auto max-w-[72rem] overflow-hidden rounded-2xl border border-white/10 bg-[linear-gradient(145deg,rgba(255,255,255,0.062),rgba(255,255,255,0.018))] shadow-[0_32px_100px_rgba(0,0,0,0.62),inset_0_1px_0_rgba(255,255,255,0.08)]">
                <div data-strength-final-cta-row class="grid items-center gap-6 p-5 sm:p-10 lg:grid-cols-[1.4fr_0.85fr_auto] lg:gap-10 lg:p-12">
                    <div>
                        <h2 class="font-[var(--tenant-font-display)] text-xl font-black uppercase leading-tight text-white sm:text-3xl">{{ $hasDayPass ? 'Train Today on a Day Pass.' : 'Find Your Membership.' }}</h2>
                        <p class="mt-3 text-sm leading-6 text-white/60">{{ $hasDayPass ? 'Get unlimited access, feel the environment, and see why members stay.' : 'Compare our available plans and choose the membership that fits your training.' }}</p>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        @foreach (($hasDayPass ? [['1', 'Visit'], ['All', 'Equipment'], ['No', 'Commitment']] : [[$planCount, 'Plans'], ['Clear', 'Pricing'], ['Your', 'Goals']]) as [$top, $bottom])
                            <div class="flex flex-col items-center justify-center rounded-xl border border-white/12 bg-white/[0.04] px-2 py-4 text-center">
                                <span class="font-[var(--tenant-font-display)] text-xl font-black uppercase leading-none text-white">{{ $top }}</span>
                                <span class="mt-1.5 font-[var(--tenant-font-mono)] text-[0.55rem] uppercase tracking-[0.1em] text-white/44">{{ $bottom }}</span>
                            </div>
                        @endforeach
                    </div>
                    <a href="{{ $membershipCtaHref }}" class="inline-flex min-h-[3.5rem] w-full items-center justify-center whitespace-nowrap rounded-xl border border-[var(--strength-accent)] bg-[var(--strength-accent-fill)] px-8 text-center font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_12px_44px_rgba(var(--strength-accent-rgb),0.2)] transition-all duration-300 hover:-translate-y-0.5 hover:scale-[1.02] hover:shadow-[0_18px_70px_rgba(var(--strength-accent-rgb),0.4)] lg:w-auto">
                        {{ $membershipCtaLabel }}
                    </a>
                </div>
            </div>
        </section>

    </div>
@endsection
