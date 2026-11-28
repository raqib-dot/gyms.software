@extends('tenant.templates.layout')

@section('content')
    @php
        $plans = array_values($website['plans']);
        $featuredPlan = collect($plans)->firstWhere('is_featured', true) ?? ($plans[0] ?? null);
        $membershipsHref = data_get($website, 'pages.memberships.visible') ? data_get($website, 'pages.memberships.href', '/memberships') : data_get($website, 'pages.contact.href', '/contact');
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : $membershipsHref;
        $tourHref = $contactHref;
        $heroImage = $website['hero']['media_url'] !== '' ? $website['hero']['media_url'] : $template['hero_image_path'];
        $storyImage = data_get($website, 'content.home.story.media_url', $heroImage);
        $planPrice = is_array($featuredPlan) ? ($featuredPlan['price'] ?? 'Membership') : 'Membership';
        $planName = is_array($featuredPlan) ? ($featuredPlan['name'] ?? 'Boutique Membership') : 'Boutique Membership';
        $planDescription = is_array($featuredPlan) && trim((string) ($featuredPlan['description'] ?? '')) !== ''
            ? trim((string) $featuredPlan['description'])
            : 'For members who want coaching, structure, and accountability.';
        $membershipChecklist = [
            '24/7 premium gym access',
            'Small-group coached sessions',
            'Personal onboarding',
            'Monthly progress review',
            'Strength and conditioning programming',
            'Recovery and mobility support',
            'Member-only booking',
            'Limited membership capacity',
        ];
        $membershipShowcasePlans = collect($plans)
            ->filter(fn ($plan) => is_array($plan))
            ->map(function (array $plan) use ($membershipChecklist, $membershipsHref): array {
                $features = collect(data_get($plan, 'features', []))
                    ->filter(fn ($feature) => is_string($feature) && trim($feature) !== '')
                    ->map(fn ($feature) => trim($feature))
                    ->values()
                    ->all();

                // A plan the gym only sells to women or only to men says so on
                // the card. Plans open to anyone carry no label.
                $audience = (string) data_get($plan, 'audience', 'anyone');

                return [
                    'name' => trim((string) ($plan['name'] ?? 'Boutique Membership')),
                    'price' => trim((string) ($plan['price'] ?? 'Membership')),
                    'billing' => trim((string) ($plan['billing'] ?? '')),
                    'audience_label' => $audience !== 'anyone'
                        ? (string) __('website.ui.plan_audience_'.$audience)
                        : '',
                    'description' => trim((string) ($plan['description'] ?? '')) !== ''
                        ? trim((string) $plan['description'])
                        : 'For members who want coaching, structure, and accountability.',
                    'href' => trim((string) ($plan['checkout_path'] ?? '')) !== ''
                        ? trim((string) $plan['checkout_path'])
                        : $membershipsHref,
                    'features' => count($features) > 0 ? array_slice($features, 0, 8) : $membershipChecklist,
                ];
            })
            ->values();
        if ($membershipShowcasePlans->isEmpty()) {
            $membershipShowcasePlans = collect([[
                'name' => $planName,
                'price' => $planPrice,
                'billing' => is_array($featuredPlan) ? trim((string) ($featuredPlan['billing'] ?? '')) : '',
                'audience_label' => '',
                'description' => $planDescription,
                'href' => $membershipsHref,
                'features' => $membershipChecklist,
            ]]);
        }
        $activeShowcasePlan = $membershipShowcasePlans->first();
        $trustItems = [
            ['icon' => 'person', 'title' => 'Limited Membership', 'copy' => 'You\'ll never be just a number here'],
            ['icon' => 'check', 'title' => 'Expert Coaching', 'copy' => 'Real coaches. Real progress.'],
            ['icon' => 'clock', 'title' => '24/7 Access', 'copy' => 'Train around your life'],
            ['icon' => 'chart', 'title' => 'Measurable Results', 'copy' => 'We track it. You see it.'],
        ];
        $experiencePoints = [
            'Programs built specifically around your goals',
            'Small-group coaching — not just classes',
            'Expert coaches who know your name',
            'Monthly reviews to keep your results moving',
            'Recovery and mobility built into every week',
            'Real accountability from day one',
        ];
        $processSteps = [
            ['title' => 'Assessment', 'copy' => 'We find out exactly what you want — and what\'s been holding you back.', 'icon' => 'coach'],
            ['title' => 'Your Plan', 'copy' => 'We build a program around your body, your goals, and your schedule.', 'icon' => 'clipboard'],
            ['title' => 'Coaching', 'copy' => 'Train with expert coaches in small groups — never lost in a crowd.', 'icon' => 'barbell'],
            ['title' => 'Review and Improve', 'copy' => 'We track your results and keep adjusting until you\'re getting them.', 'icon' => 'chart'],
        ];
        $reviews = [
            ['quote' => 'This is not a normal gym. The coaching, community and attention to detail are next level.', 'name' => 'James T.'],
            ['quote' => 'I have achieved more in 3 months here than I did in 2 years anywhere else.', 'name' => 'Sarah M.'],
            ['quote' => 'The best investment I have made in myself. Worth every penny.', 'name' => 'David R.'],
        ];
    @endphp

    <div data-boutique-meta-store="home" class="bg-white text-[#1C2B33]">
        <section data-boutique-product-hero class="relative overflow-hidden border-b border-[#DEE3E9] bg-white">
            <div class="mx-auto grid max-w-[90rem] lg:min-h-[43rem] lg:grid-cols-[0.95fr_1.05fr]">
                <div class="relative z-10 flex items-center px-5 py-14 sm:px-8 lg:px-16 lg:py-20 xl:pl-24">
                    <div class="max-w-[42rem]">
                        <p class="text-sm font-bold uppercase tracking-[-0.01em] text-[#0064E0]">Training that actually gets you somewhere.</p>
                        <h1 class="mt-6 font-[var(--tenant-font-display)] text-[clamp(3.3rem,6vw,6rem)] font-semibold leading-[1.04] tracking-[-0.055em] text-[#1C2B33]">
                            Expert coaching.<br>
                            Real accountability.<br>
                            <span class="text-[#0064E0]">Results you can see.</span>
                        </h1>
                        <p class="mt-6 max-w-xl text-lg leading-8 text-[#465A69]">
                            Most gyms are just a room full of equipment. We're a team of coaches, a community that keeps you coming back, and a program built specifically around your goals — not a generic plan off the shelf.
                        </p>
                        <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                            <a href="{{ $membershipsHref }}" data-boutique-pill-cta class="inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-semibold tracking-[-0.01em] text-white shadow-[0_14px_34px_rgba(0,100,224,0.24)] transition duration-200 hover:-translate-y-0.5 hover:scale-[1.04] hover:bg-[#0143B5]">
                                Apply for Membership
                            </a>
                            <a href="{{ $tourHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full border-2 border-[#CBD2D9] px-8 text-sm font-semibold tracking-[-0.01em] text-[#1C2B33] transition duration-200 hover:-translate-y-0.5 hover:bg-[#465A69] hover:text-white">
                                Book a Private Tour
                            </a>
                        </div>
                        <div class="mt-9 flex flex-col gap-4 sm:flex-row sm:items-center">
                            <div class="flex -space-x-3">
                                @foreach (['JT', 'SM', 'DR', 'AK', 'LP'] as $initials)
                                    <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border-2 border-white bg-[#E8F3FF] text-xs font-bold text-[#0064E0] shadow-[0_8px_18px_rgba(28,43,51,0.10)]">{{ $initials }}</span>
                                @endforeach
                            </div>
                            <div>
                                <p class="text-sm font-semibold text-[#1C2B33]">Spots are filling up. Don't miss yours.</p>
                                <p class="mt-1 text-xs leading-5 text-[#5D6C7B]">Join a community that shows up and gets results.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="relative min-h-[26rem] overflow-hidden lg:min-h-full">
                    <div aria-hidden="true" class="absolute inset-y-0 left-0 z-10 hidden w-48 bg-gradient-to-r from-white via-white/80 to-transparent lg:block"></div>
                    <img src="{{ $heroImage }}" alt="{{ $website['gym']['name'] }} boutique training floor" class="h-full min-h-[26rem] w-full object-cover">
                    <div class="absolute inset-0 bg-gradient-to-t from-black/10 via-transparent to-transparent"></div>
                </div>
            </div>
        </section>

        <section id="boutique-about" class="border-b border-[#DEE3E9] bg-white px-5 py-7 sm:px-8">
            <div class="mx-auto grid max-w-[78rem] gap-5 md:grid-cols-2 lg:grid-cols-4 lg:divide-x lg:divide-[#DEE3E9]">
                @foreach ($trustItems as $item)
                    <article class="flex items-center gap-4 px-2 py-3 lg:px-6">
                        <span class="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-full border border-[#DEE3E9] bg-white text-[#1C2B33]">
                            @if ($item['icon'] === 'person')
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle></svg>
                            @elseif ($item['icon'] === 'check')
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="m8.5 12.5 2.3 2.3 4.8-5.2"></path></svg>
                            @elseif ($item['icon'] === 'clock')
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
                            @else
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19V5"></path><path d="M4 19h16"></path><path d="m7 15 4-4 3 3 5-7"></path></svg>
                            @endif
                        </span>
                        <div>
                            <h2 class="text-sm font-bold uppercase tracking-[-0.01em] text-[#1C2B33]">{{ $item['title'] }}</h2>
                            <p class="mt-1 text-sm text-[#5D6C7B]">{{ $item['copy'] }}</p>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        <section id="boutique-coaching" data-boutique-alternating-surface class="mx-auto grid max-w-[78rem] gap-10 px-5 py-16 sm:px-8 lg:grid-cols-[0.9fr_1.1fr] lg:items-center lg:py-20">
            <div>
                <p class="text-sm font-bold uppercase tracking-[-0.01em] text-[#0064E0]">The Boutique Experience</p>
                <h2 class="mt-5 font-[var(--tenant-font-display)] text-[clamp(2.4rem,4.6vw,4.1rem)] font-semibold leading-[1.08] tracking-[-0.05em] text-[#1C2B33]">It's not just a gym.<br>It's your edge.</h2>
                <p class="mt-5 max-w-xl text-base leading-7 text-[#465A69]">Most people spend years going to the gym and have nothing to show for it. We fix that. Expert coaching, intelligent programming, and the accountability to actually follow through — every week.</p>
                <ul class="mt-7 space-y-3">
                    @foreach ($experiencePoints as $point)
                        <li class="flex items-start gap-3 text-sm text-[#1C2B33]">
                            <svg aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 text-[#0064E0]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m20 6-11 11-5-5"></path></svg>
                            <span>{{ $point }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
            <div class="overflow-hidden rounded-[1.5rem] bg-[#F1F4F7] shadow-[0_18px_46px_rgba(28,43,51,0.16)]">
                <img src="{{ $storyImage }}" alt="{{ $website['gym']['name'] }} premium studio coaching" class="aspect-[16/9] w-full object-cover">
            </div>
        </section>

        <section id="boutique-memberships-preview" class="px-5 pb-16 sm:px-8 lg:pb-20">
            <div data-boutique-plan-rotator data-rotation-delay="3300" class="mx-auto max-w-[64rem] rounded-[1.5rem] border border-[#CBD2D9] bg-white p-6 shadow-[0_18px_46px_rgba(28,43,51,0.10)] sm:p-9">
                <script @cspNonce type="application/json" data-boutique-plan-rotator-data>@json($membershipShowcasePlans->values()->all())</script>
                <div data-plan-panel class="grid gap-8 transition duration-300 ease-out lg:grid-cols-[0.95fr_1px_1.05fr] lg:items-center">
                    <article data-boutique-membership-card>
                        <p data-plan-name class="text-sm font-bold uppercase tracking-[-0.01em] text-[#0064E0]">{{ $activeShowcasePlan['name'] }}</p>
                        <div class="mt-4 flex flex-wrap items-end gap-x-3 gap-y-1">
                            <p data-plan-price class="font-[var(--tenant-font-display)] text-[clamp(3.5rem,7vw,5.5rem)] font-semibold leading-none tracking-[-0.06em] text-[#1C2B33]">{{ $activeShowcasePlan['price'] }}</p>
                            <p data-plan-billing @class(['pb-2 text-lg font-medium text-[#1C2B33]', 'hidden' => $activeShowcasePlan['billing'] === ''])>{{ $activeShowcasePlan['billing'] }}</p>
                        </div>
                        <p data-plan-description class="mt-5 max-w-sm text-sm leading-6 text-[#465A69]">{{ $activeShowcasePlan['description'] }}</p>
                        <a href="{{ $activeShowcasePlan['href'] }}" data-plan-cta data-boutique-pill-cta class="mt-6 inline-flex min-h-11 items-center justify-center rounded-full bg-[#0064E0] px-7 text-sm font-semibold tracking-[-0.01em] text-white shadow-[0_12px_28px_rgba(0,100,224,0.22)] transition duration-200 hover:-translate-y-0.5 hover:scale-[1.04] hover:bg-[#0143B5]">
                            Apply for Membership
                        </a>
                        <p class="mt-4 flex max-w-xs items-start gap-2 text-xs leading-5 text-[#5D6C7B]">
                            <svg aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 text-[#465A69]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="11" width="14" height="10" rx="2"></rect><path d="M8 11V8a4 4 0 0 1 8 0v3"></path></svg>
                            Spots are strictly limited. Once we're full, we're full.
                        </p>
                    </article>

                    <div class="hidden h-full w-px bg-[#DEE3E9] lg:block"></div>

                    <div data-plan-features class="grid gap-3 sm:grid-cols-2 lg:grid-cols-1">
                        @foreach (array_slice($activeShowcasePlan['features'], 0, 8) as $point)
                            <div class="flex items-start gap-3 text-sm text-[#1C2B33]">
                                <span class="mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border border-[#0064E0] text-[#0064E0]">
                                    <svg aria-hidden="true" class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m20 6-11 11-5-5"></path></svg>
                                </span>
                                <span>{{ $point }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
                @if ($membershipShowcasePlans->count() > 1)
                    <div class="mt-8 flex items-center justify-center gap-4 border-t border-[#DEE3E9] pt-6" aria-label="Membership plan carousel controls">
                        <button
                            type="button"
                            data-plan-control="previous"
                            class="inline-flex h-11 w-11 items-center justify-center rounded-full border border-[#CBD2D9] bg-white text-[#1C2B33] shadow-[0_8px_18px_rgba(28,43,51,0.08)] transition duration-200 hover:-translate-y-0.5 hover:border-[#0064E0] hover:text-[#0064E0] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0064E0] focus-visible:ring-offset-2"
                            aria-label="Show previous membership plan"
                        >
                            <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m15 18-6-6 6-6"></path>
                            </svg>
                        </button>
                        <div class="flex min-h-11 items-center gap-2" aria-label="Membership plans">
                            @foreach ($membershipShowcasePlans->values() as $plan)
                                <button
                                    type="button"
                                    data-plan-dot="{{ $loop->index }}"
                                    @class([
                                        'h-2.5 rounded-full transition-all duration-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0064E0] focus-visible:ring-offset-2',
                                        'w-7 bg-[#0064E0]' => $loop->first,
                                        'w-2.5 bg-[#CBD2D9] hover:bg-[#8595A4]' => ! $loop->first,
                                    ])
                                    aria-label="Show {{ $plan['name'] }}"
                                    aria-current="{{ $loop->first ? 'true' : 'false' }}"
                                ></button>
                            @endforeach
                        </div>
                        <button
                            type="button"
                            data-plan-control="next"
                            class="inline-flex h-11 w-11 items-center justify-center rounded-full border border-[#CBD2D9] bg-white text-[#1C2B33] shadow-[0_8px_18px_rgba(28,43,51,0.08)] transition duration-200 hover:-translate-y-0.5 hover:border-[#0064E0] hover:text-[#0064E0] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0064E0] focus-visible:ring-offset-2"
                            aria-label="Show next membership plan"
                        >
                            <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m9 18 6-6-6-6"></path>
                            </svg>
                        </button>
                    </div>
                @endif
            </div>
        </section>

        <section class="mx-auto max-w-[78rem] px-5 pb-16 sm:px-8 lg:pb-20">
            <div>
                <p class="text-sm font-bold uppercase tracking-[-0.01em] text-[#0064E0]">Your first 30 days</p>
                <h2 class="mt-3 font-[var(--tenant-font-display)] text-[clamp(2rem,4vw,3.25rem)] font-semibold leading-tight tracking-[-0.045em] text-[#1C2B33]">A clear process. Real progress.</h2>
            </div>
            <div class="mt-7 grid gap-5 md:grid-cols-2 lg:grid-cols-4">
                @foreach ($processSteps as $step)
                    <article data-boutique-product-card class="relative rounded-[1.25rem] bg-[#F7F8FA] p-6 shadow-[0_10px_26px_rgba(28,43,51,0.05)] transition duration-300 hover:-translate-y-1 hover:shadow-[0_18px_42px_rgba(28,43,51,0.10)]">
                        <span class="inline-flex h-12 w-12 items-center justify-center rounded-full bg-white text-[#465A69] shadow-[0_8px_22px_rgba(28,43,51,0.08)]">
                            @if ($step['icon'] === 'coach')
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle></svg>
                            @elseif ($step['icon'] === 'clipboard')
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="4" width="12" height="17" rx="2"></rect><path d="M9 9h6"></path><path d="M9 13h6"></path><path d="M9 17h3"></path></svg>
                            @elseif ($step['icon'] === 'barbell')
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7v10"></path><path d="M18 7v10"></path><path d="M3 9v6"></path><path d="M21 9v6"></path><path d="M6 12h12"></path></svg>
                            @else
                                <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19V5"></path><path d="M4 19h16"></path><path d="m7 15 4-4 3 3 5-7"></path></svg>
                            @endif
                        </span>
                        <h3 class="mt-5 text-base font-bold text-[#1C2B33]">{{ $loop->iteration }}. {{ $step['title'] }}</h3>
                        <p class="mt-2 text-sm leading-6 text-[#465A69]">{{ $step['copy'] }}</p>
                    </article>
                @endforeach
            </div>
        </section>

        <section class="mx-auto max-w-[78rem] px-5 pb-16 sm:px-8 lg:pb-20">
            <p class="text-sm font-bold uppercase tracking-[-0.01em] text-[#0064E0]">What our members say</p>
            <div class="mt-6 grid gap-6 md:grid-cols-3">
                @foreach ($reviews as $review)
                    <article class="rounded-[1.25rem] border border-[#DEE3E9] bg-white p-6 shadow-[0_10px_26px_rgba(28,43,51,0.05)]">
                        <p class="font-serif text-4xl leading-none text-[#CBD2D9]">&ldquo;</p>
                        <p class="mt-1 min-h-20 text-sm leading-6 text-[#1C2B33]">{{ $review['quote'] }}</p>
                        <div class="mt-5 flex items-center justify-between gap-4">
                            <p class="text-sm font-medium text-[#1C2B33]">{{ $review['name'] }}</p>
                            <p class="text-sm tracking-[0.18em] text-[#0064E0]">*****</p>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        <section class="px-5 pb-16 sm:px-8 lg:pb-20">
            <div class="mx-auto grid max-w-[78rem] items-center gap-6 rounded-[1.5rem] bg-[#E8F3FF] px-6 py-8 sm:px-10 lg:grid-cols-[1fr_auto_auto]">
                <div>
                    <h2 class="font-[var(--tenant-font-display)] text-[clamp(2rem,3.5vw,3.2rem)] font-semibold leading-tight tracking-[-0.045em] text-[#1C2B33]">Your best shape starts here.</h2>
                    <p class="mt-2 max-w-xl text-sm leading-6 text-[#465A69]">Spots are strictly limited. If you've been putting it off, stop. Apply today and let's get you started.</p>
                </div>
                <a href="{{ $membershipsHref }}" data-boutique-pill-cta class="inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-semibold text-white shadow-[0_12px_28px_rgba(0,100,224,0.22)] transition duration-200 hover:-translate-y-0.5 hover:scale-[1.04] hover:bg-[#0143B5]">
                    Apply for Membership
                </a>
                <a href="{{ $tourHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full border-2 border-[#CBD2D9] bg-white px-8 text-sm font-semibold text-[#1C2B33] transition duration-200 hover:-translate-y-0.5 hover:bg-[#465A69] hover:text-white">
                    Book a Private Tour
                </a>
            </div>
        </section>
    </div>
    <script @cspNonce>
        (() => {
            const root = document.querySelector('[data-boutique-plan-rotator]');

            if (!root) {
                return;
            }

            const dataNode = root.querySelector('[data-boutique-plan-rotator-data]');
            const nameNode = root.querySelector('[data-plan-name]');
            const priceNode = root.querySelector('[data-plan-price]');
            const billingNode = root.querySelector('[data-plan-billing]');
            const descriptionNode = root.querySelector('[data-plan-description]');
            const ctaNode = root.querySelector('[data-plan-cta]');
            const featuresNode = root.querySelector('[data-plan-features]');
            const panelNode = root.querySelector('[data-plan-panel]');
            const previousButton = root.querySelector('[data-plan-control="previous"]');
            const nextButton = root.querySelector('[data-plan-control="next"]');
            const dots = Array.from(root.querySelectorAll('[data-plan-dot]'));
            let plans = [];

            try {
                plans = JSON.parse(dataNode ? dataNode.textContent : '[]');
            } catch (error) {
                plans = [];
            }

            if (!Array.isArray(plans) || plans.length < 2) {
                return;
            }

            const updateDots = () => {
                dots.forEach((dot, index) => {
                    const isActive = index === activeIndex;
                    dot.setAttribute('aria-current', String(isActive));
                    dot.className = isActive
                        ? 'h-2.5 w-7 rounded-full bg-[#0064E0] transition-all duration-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0064E0] focus-visible:ring-offset-2'
                        : 'h-2.5 w-2.5 rounded-full bg-[#CBD2D9] transition-all duration-300 hover:bg-[#8595A4] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0064E0] focus-visible:ring-offset-2';
                });
            };

            const renderFeature = (feature) => {
                const item = document.createElement('div');
                item.className = 'flex items-start gap-3 text-sm text-[#1C2B33]';
                item.innerHTML = '<span class="mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border border-[#0064E0] text-[#0064E0]"><svg aria-hidden="true" class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m20 6-11 11-5-5"></path></svg></span>';

                const label = document.createElement('span');
                label.textContent = feature;
                item.appendChild(label);

                return item;
            };

            const renderPlan = (plan) => {
                if (panelNode) {
                    panelNode.classList.add('opacity-0', 'translate-y-2');
                }

                if (nameNode) {
                    nameNode.textContent = plan.name || 'Boutique Membership';
                }

                if (priceNode) {
                    priceNode.textContent = plan.price || 'Membership';
                }

                if (billingNode) {
                    billingNode.textContent = plan.billing || '';
                    billingNode.classList.toggle('hidden', !plan.billing);
                }

                if (descriptionNode) {
                    descriptionNode.textContent = plan.description || 'For members who want coaching, structure, and accountability.';
                }

                if (ctaNode && plan.href) {
                    ctaNode.setAttribute('href', plan.href);
                }

                if (featuresNode && Array.isArray(plan.features)) {
                    featuresNode.replaceChildren(...plan.features.slice(0, 8).map(renderFeature));
                }

                updateDots();

                window.setTimeout(() => {
                    if (panelNode) {
                        panelNode.classList.remove('opacity-0', 'translate-y-2');
                    }
                }, 40);
            };

            const delay = Number.parseInt(root.dataset.rotationDelay || '3300', 10);
            let activeIndex = 0;
            let rotationTimer = null;

            const showPlan = (index) => {
                activeIndex = (index + plans.length) % plans.length;
                renderPlan(plans[activeIndex]);
            };

            const startRotation = () => {
                window.clearInterval(rotationTimer);
                rotationTimer = window.setInterval(() => {
                    showPlan(activeIndex + 1);
                }, Number.isFinite(delay) && delay > 0 ? delay : 3300);
            };

            previousButton?.addEventListener('click', () => {
                showPlan(activeIndex - 1);
                startRotation();
            });

            nextButton?.addEventListener('click', () => {
                showPlan(activeIndex + 1);
                startRotation();
            });

            dots.forEach((dot) => {
                dot.addEventListener('click', () => {
                    showPlan(Number.parseInt(dot.dataset.planDot || '0', 10));
                    startRotation();
                });
            });

            updateDots();
            startRotation();
        })();
    </script>
@endsection
