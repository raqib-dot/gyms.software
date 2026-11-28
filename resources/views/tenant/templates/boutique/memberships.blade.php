@extends('tenant.templates.layout')

@section('content')
    @php
        $plans = array_values($website['plans']);
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : data_get($website, 'pages.home.href', '/');
        $planPositioning = [
            [
                'name' => 'Full Access Membership',
                'tagline' => 'Complete access. Total flexibility.',
                'description' => 'Unlimited access to the full training floor, recovery areas, and all core facilities. Train on your schedule, with the space and environment to do it properly - every session.',
                'key_line' => 'Designed for consistent, uninterrupted training.',
                'image' => '/assets/images/hero/luxury-gym-interior-12.jpg',
                'icon' => 'infinity',
                'button' => 'Apply now',
            ],
            [
                'name' => 'Off-Peak Membership',
                'tagline' => 'Focused training, quieter hours.',
                'description' => 'Access during off-peak times, with the same premium environment and space to train without interruption. Ideal for those who prefer a quieter, more controlled training experience.',
                'key_line' => 'Train with intent - without the crowds.',
                'image' => '/assets/images/hero/luxury-gym-interior-05.jpg',
                'icon' => 'clock',
                'button' => 'Apply now',
            ],
            [
                'name' => 'Student',
                'tagline' => 'Better training. Smarter choice.',
                'description' => 'Discounted access for students with valid ID. Premium training environment, student-friendly pricing.',
                'key_line' => 'The same standard, with smarter access.',
                'image' => '/assets/images/hero/luxury-gym-interior-08.jpg',
                'icon' => 'shield',
                'button' => 'Apply now',
            ],
            [
                'name' => 'Day Pass',
                'tagline' => 'Experience the difference.',
                'description' => 'Short-term access to the facility for those who want to experience the environment before committing. Full use of the space, without compromise.',
                'key_line' => 'Train once - and you will understand the difference.',
                'image' => '/assets/images/hero/luxury-gym-interior-10.jpg',
                'icon' => 'calendar-check',
                'button' => 'Book a day pass',
            ],
            [
                'name' => 'Weekly Pass',
                'tagline' => 'Train your way, for a week.',
                'description' => '7 days of full access to the gym and all facilities. Perfect for visitors, travel, or short-term goals.',
                'key_line' => 'A full week inside the environment.',
                'image' => '/assets/images/hero/luxury-gym-interior-11.jpg',
                'icon' => 'calendar',
                'button' => 'Book a week pass',
            ],
            [
                'name' => 'Drop-In',
                'tagline' => 'Train on your terms.',
                'description' => 'Flexible access when you need it. No commitment, no hassle. Just great training.',
                'key_line' => 'Premium access without the contract.',
                'image' => '/assets/images/hero/luxury-gym-interior-13.jpg',
                'icon' => 'door',
                'button' => 'Book a drop-in',
            ],
        ];
    @endphp

    <div data-page-identity="boutique-memberships-atelier" data-boutique-meta-store="memberships" class="bg-white text-[#1C2B33]">
        <section class="relative isolate overflow-hidden bg-black px-5 py-16 text-white sm:px-8 lg:py-24">
            <img src="{{ $website['content']['memberships']['hero']['media_url'] }}" alt="{{ $website['gym']['name'] }} memberships" class="absolute inset-0 -z-20 h-full w-full object-cover">
            <div class="absolute inset-0 -z-10 bg-[linear-gradient(90deg,rgba(0,0,0,0.92)_0%,rgba(0,0,0,0.72)_38%,rgba(0,0,0,0.24)_72%,rgba(0,0,0,0.08)_100%)]"></div>
            <div class="mx-auto max-w-[82rem]">
                <div class="max-w-[44rem]">
                    <p class="text-sm font-semibold uppercase tracking-[0.04em] text-[#47A5FA]">MEMBERSHIP</p>
                    <h1 class="mt-5 font-[var(--tenant-font-display)] text-[clamp(3.2rem,7vw,6.25rem)] font-extrabold leading-[0.98] tracking-[-0.06em] text-white">Access,<br>not just a membership.</h1>
                    <p class="mt-6 max-w-xl text-xl leading-8 text-white/88">A private training environment for those who expect more.</p>
                    <div class="mt-7 flex flex-wrap gap-5 text-xs font-bold uppercase tracking-[0.02em] text-white/88">
                        <span class="inline-flex items-center gap-3">
                            <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-8 0v2"></path><circle cx="12" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path><path d="M2 21v-2a4 4 0 0 1 3-3.87"></path><path d="M8 3.13a4 4 0 0 0 0 7.75"></path></svg>
                            No overcrowding
                        </span>
                        <span class="inline-flex items-center gap-3">
                            <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
                            No waiting
                        </span>
                        <span class="inline-flex items-center gap-3">
                            <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 7v6c0 5-3.5 7.5-8 8-4.5-.5-8-3-8-8V7z"></path><path d="m9 12 2 2 4-5"></path></svg>
                            No compromise
                        </span>
                    </div>
                    <a href="#boutique-plans" data-boutique-pill-cta class="mt-9 inline-flex min-h-14 items-center justify-center rounded-full bg-[#0064E0] px-9 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_18px_40px_rgba(0,100,224,0.36)] transition duration-200 hover:-translate-y-0.5 hover:scale-[1.04] hover:bg-[#0143B5]">Apply for Membership -></a>
                </div>
            </div>
        </section>

        <section class="px-5 py-10 text-center sm:px-8 lg:py-14">
            <div class="mx-auto max-w-4xl">
                <p class="text-sm font-semibold uppercase tracking-[0.04em] text-[#0064E0]">WHAT YOUR MEMBERSHIP INCLUDES</p>
                <h2 class="mt-3 font-[var(--tenant-font-display)] text-[clamp(2rem,4vw,3.35rem)] font-extrabold leading-tight tracking-[-0.045em] text-[#1C2B33]">More than a gym. A better way to train.</h2>
                <p class="mx-auto mt-4 max-w-2xl text-base leading-7 text-[#465A69]">Every membership gives you full access to a carefully designed training environment - built for focus, consistency, and results.</p>
            </div>
        </section>

        <section id="boutique-plans" data-boutique-pricing-gallery class="bg-[#F1F4F7] px-5 py-12 sm:px-8 lg:py-16">
            <div class="mx-auto max-w-[78rem]">
                <div class="mx-auto max-w-3xl text-center">
                    <h2 class="font-[var(--tenant-font-display)] text-[clamp(1.6rem,3vw,2.25rem)] font-extrabold uppercase leading-tight tracking-[0]">Choose your access</h2>
                </div>

                <div class="mt-10 grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                    @forelse ($plans as $index => $plan)
                        @php
                            $positioning = $planPositioning[$index % count($planPositioning)];
                            $planName = trim((string) data_get($plan, 'name', $positioning['name']));
                            $planDescription = trim((string) data_get($plan, 'description', '')) ?: $positioning['description'];
                            $planPrice = trim((string) data_get($plan, 'price', ''));
                            $planBilling = trim((string) data_get($plan, 'billing', ''));
                            $planBadge = trim((string) data_get($plan, 'badge', ''));
                            $checkoutPath = data_get($plan, 'checkout_path');
                            $planAudience = (string) data_get($plan, 'audience', 'anyone');
                            $visualBadge = $planBadge !== '' || $index === 1 || (bool) data_get($plan, 'is_featured', false);
                            $billingLabel = $planBilling !== '' ? ucfirst($planBilling) : '';
                            $lowerName = str($planName)->lower();
                            $ctaLabel = match (true) {
                                $lowerName->contains('day') => 'Book a day pass',
                                $lowerName->contains('week') => 'Book a week pass',
                                $lowerName->contains('drop') => 'Book a drop-in',
                                default => 'Apply now',
                            };
                        @endphp
                        <article
                            data-boutique-membership-card
                            @if ($visualBadge)
                                data-featured-plan="most-popular"
                            @endif
                            class="relative flex min-h-[26rem] flex-col overflow-hidden rounded-[1rem] border border-[#DEE3E9] bg-white shadow-[0_14px_34px_rgba(28,43,51,0.1)] transition duration-300 hover:-translate-y-1 hover:shadow-[0_20px_46px_rgba(28,43,51,0.16)]"
                        >
                            @if ($visualBadge)
                                <span class="absolute left-1/2 top-0 z-20 -translate-x-1/2 rounded-b-full bg-[#0064E0] px-5 py-2 text-xs font-bold uppercase tracking-[0.02em] text-white">{{ $planBadge !== '' ? $planBadge : __('website.ui.most_popular') }}</span>
                            @endif
                            <img src="{{ $positioning['image'] }}" alt="{{ $planName }} access at {{ $website['gym']['name'] }}" loading="lazy" class="h-36 w-full object-cover">
                            <div class="relative flex flex-1 flex-col px-6 pb-6 pt-10">
                                <span class="absolute -top-8 left-6 inline-flex h-16 w-16 items-center justify-center rounded-full bg-[#0064E0] text-white shadow-[0_14px_28px_rgba(0,100,224,0.32)]">
                                    @if ($positioning['icon'] === 'clock')
                                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8"></circle><path d="M12 8v5l3 2"></path></svg>
                                    @elseif ($positioning['icon'] === 'shield')
                                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 7v6c0 5-3.5 7.5-8 8-4.5-.5-8-3-8-8V7z"></path><path d="m9 12 2 2 4-5"></path></svg>
                                    @elseif ($positioning['icon'] === 'calendar-check')
                                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="5" width="16" height="15" rx="2"></rect><path d="M8 3v4"></path><path d="M16 3v4"></path><path d="M4 10h16"></path><path d="m9 15 2 2 4-5"></path></svg>
                                    @elseif ($positioning['icon'] === 'calendar')
                                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="5" width="16" height="15" rx="2"></rect><path d="M8 3v4"></path><path d="M16 3v4"></path><path d="M4 10h16"></path><path d="M8 14h.01"></path><path d="M12 14h.01"></path><path d="M16 14h.01"></path></svg>
                                    @elseif ($positioning['icon'] === 'door')
                                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h7"></path><path d="M14 8l5 4-5 4"></path><path d="M19 12H9"></path></svg>
                                    @else
                                        <svg aria-hidden="true" class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18.5 8.5c-1.9-1.9-5-1.9-6.9 0L12 9l.4-.5c1.9-1.9 5-1.9 6.9 0s1.9 5 0 6.9-5 1.9-6.9 0L12 15l-.4.5c-1.9 1.9-5 1.9-6.9 0s-1.9-5 0-6.9 5-1.9 6.9 0L12 9"></path></svg>
                                    @endif
                                </span>
                                <h3 class="text-2xl font-extrabold uppercase tracking-[-0.025em] text-[#1C2B33]">{{ $planName }}</h3>
                                @if ($planAudience !== 'anyone')
                                    <span class="mt-2 inline-flex w-fit items-center rounded-full border border-[#DEE3E9] bg-[#F1F4F7] px-3 py-1 text-[0.68rem] font-bold uppercase tracking-[0.02em] text-[#465A69]">{{ __('website.ui.plan_audience_'.$planAudience) }}</span>
                                @endif
                                <p class="mt-2 text-sm font-bold text-[#0064E0]">
                                    @if ($planPrice !== '')
                                        {{ $planPrice }}@if ($billingLabel !== '') <span class="font-semibold text-[#465A69]">/ {{ $billingLabel }}</span>@endif
                                    @else
                                        {{ $positioning['tagline'] }}
                                    @endif
                                </p>
                                <p class="mt-3 text-sm leading-6 text-[#465A69]">{{ $planDescription }}</p>
                                <div class="mt-auto pt-6">
                                    @if ($checkoutPath)
                                        <a href="{{ $checkoutPath }}" class="inline-flex min-h-11 w-full items-center justify-center rounded-full bg-[#0064E0] px-6 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_12px_26px_rgba(0,100,224,0.24)] transition duration-200 hover:scale-[1.03] hover:bg-[#0143B5]">{{ $ctaLabel }}</a>
                                    @else
                                        <a href="{{ $contactHref }}" class="inline-flex min-h-11 w-full items-center justify-center rounded-full bg-[#0064E0] px-6 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_12px_26px_rgba(0,100,224,0.24)] transition duration-200 hover:scale-[1.03] hover:bg-[#0143B5]">{{ $ctaLabel }}</a>
                                    @endif
                                </div>
                            </div>
                        </article>
                    @empty
                        <article data-boutique-membership-card class="rounded-[1.5rem] bg-white p-6 text-sm leading-6 text-[#5D6C7B] shadow-[0_12px_28px_rgba(28,43,51,0.08)]">Visible plans appear here once they are published.</article>
                    @endforelse
                </div>
            </div>
        </section>

        <section class="bg-[#0A0D0F] px-5 py-12 text-white sm:px-8 lg:py-16">
            <div class="mx-auto grid max-w-[78rem] overflow-hidden rounded-[1.5rem] border border-white/10 bg-[#101417] shadow-[0_18px_50px_rgba(5,5,5,0.26)] lg:grid-cols-[1fr_1fr_0.55fr]">
                <div class="p-6 sm:p-10">
                    <div class="flex gap-6">
                        <span class="inline-flex h-16 w-16 shrink-0 items-center justify-center rounded-full text-[#0064E0]">
                            <svg aria-hidden="true" class="h-14 w-14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-8 0v2"></path><circle cx="12" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path><path d="M2 21v-2a4 4 0 0 1 3-3.87"></path><path d="M8 3.13a4 4 0 0 0 0 7.75"></path></svg>
                        </span>
                        <div>
                            <h2 class="text-xl font-extrabold uppercase tracking-[0]">Why membership is limited</h2>
                            <p class="mt-4 text-base leading-7 text-white/82">We cap membership to maintain the quality of the space and the experience.</p>
                            <ul class="mt-5 space-y-2 text-sm leading-6 text-white/82">
                                <li class="flex gap-3"><span class="text-[#47A5FA]">&#10003;</span>No overcrowding</li>
                                <li class="flex gap-3"><span class="text-[#47A5FA]">&#10003;</span>No waiting for equipment</li>
                                <li class="flex gap-3"><span class="text-[#47A5FA]">&#10003;</span>No drop in standards</li>
                            </ul>
                            <p class="mt-5 text-sm leading-6 text-white/82">Every member has the space to train properly - every time they walk in.</p>
                        </div>
                    </div>
                </div>
                <div class="border-t border-white/12 p-6 sm:p-10 lg:border-l lg:border-t-0">
                    <div class="flex gap-6">
                        <span class="inline-flex h-16 w-16 shrink-0 items-center justify-center rounded-full text-[#0064E0]">
                            <svg aria-hidden="true" class="h-14 w-14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 14.6 8.5l6 .9-4.3 4.2 1 5.9L12 16.7 6.7 19.5l1-5.9-4.3-4.2 6-.9Z"></path></svg>
                        </span>
                        <div>
                            <h2 class="text-xl font-extrabold uppercase tracking-[0]">Not a standard gym</h2>
                            <p class="mt-4 text-base leading-7 text-white/82">Most gyms sell access.<br>We provide an environment.</p>
                            <p class="mt-5 text-base leading-7 text-white/82">Most gyms optimise for volume.<br>We prioritise how you train.</p>
                            <p class="mt-5 text-base font-bold leading-7 text-[#47A5FA]">If you value your training, the difference is clear.</p>
                        </div>
                    </div>
                </div>
                <div class="relative min-h-[18rem] lg:min-h-full">
                    <img src="{{ $website['content']['memberships']['feature']['media_url'] }}" alt="{{ $website['gym']['name'] }} membership standard" loading="lazy" class="absolute inset-0 h-full w-full object-cover opacity-70">
                    <div class="absolute inset-0 bg-gradient-to-r from-[#101417] via-transparent to-transparent lg:bg-gradient-to-l"></div>
                </div>
            </div>
        </section>

        <section class="px-5 py-6 sm:px-8">
            <div class="mx-auto grid max-w-[78rem] gap-5 rounded-[1.25rem] bg-white p-5 shadow-[0_10px_30px_rgba(28,43,51,0.08)] md:grid-cols-[0.45fr_1fr_auto] md:items-center">
                <div class="flex items-center gap-4">
                    <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border border-[#DEE3E9] text-[#0064E0]">
                        <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
                    </span>
                    <h2 class="text-base font-extrabold uppercase tracking-[0] text-[#1C2B33]">Membership is limited</h2>
                </div>
                <p class="text-sm leading-6 text-[#465A69]">We keep our membership intentionally low to protect the standard of the environment. If you are serious about your training, apply below.</p>
                <a href="#boutique-plans" class="inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_12px_26px_rgba(0,100,224,0.24)] transition duration-200 hover:-translate-y-0.5 hover:scale-[1.04] hover:bg-[#0143B5]">Apply for Membership -></a>
            </div>
        </section>
    </div>
@endsection
