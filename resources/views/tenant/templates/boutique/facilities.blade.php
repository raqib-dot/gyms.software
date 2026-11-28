@extends('tenant.templates.layout')

@section('content')
    @php
        // Never fall back to a real gym's name: this template serves every gym.
        $gymName = (string) (data_get($website, 'gym.name') ?: 'our gym');
        $membershipsHref = data_get($website, 'pages.memberships.visible')
            ? data_get($website, 'pages.memberships.href', '/memberships')
            : data_get($website, 'pages.contact.href', '/contact');
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : $membershipsHref;
        $heroImage = data_get($website, 'content.facilities.hero.media_url', $template['hero_image_path']);
        $featureImage = data_get($website, 'content.facilities.feature.media_url', data_get($website, 'content.home.story.media_url', $heroImage));
        $facilityCards = [
            [
                'title' => 'Strength & Performance',
                'copy' => 'A dedicated strength space built for serious training. Olympic platforms, premium machines, and enough room to move without restriction. You will never wait for equipment - and you will never need to adjust your training around others.',
                'image' => '/assets/images/hero/luxury-gym-interior-12.jpg',
                'icon' => 'barbell',
            ],
            [
                'title' => 'Conditioning',
                'copy' => 'High-spec cardio and conditioning equipment integrated into the space - not overcrowded, not an afterthought. Train with intent, not around other people.',
                'image' => '/assets/images/hero/luxury-gym-interior-05.jpg',
                'icon' => 'heart',
            ],
            [
                'title' => 'Recovery',
                'copy' => 'A considered recovery setup including sauna and cold exposure. Built to support performance, not just relaxation. Recover properly. Train consistently.',
                'image' => '/assets/images/lifestyle/fitness-lifestyle-community-06.jpg',
                'icon' => 'drop',
            ],
            [
                'title' => 'Private Training',
                'copy' => 'Quiet, dedicated areas for focused coaching and uninterrupted sessions. No noise. No distractions. Just attention on your training.',
                'image' => '/assets/images/hero/luxury-gym-interior-04.jpg',
                'icon' => 'lock',
            ],
            [
                'title' => 'Changing Facilities',
                'copy' => 'Clean, spacious, and maintained to the same standard as the gym floor. Everything you need - without compromise.',
                'image' => '/assets/images/hero/luxury-gym-interior-08.jpg',
                'icon' => 'square',
            ],
            [
                'title' => 'Member Lounge',
                'copy' => 'A calm, minimal space to reset between sessions or after training. Because consistency is built outside the workout as well.',
                'image' => '/assets/images/hero/luxury-gym-interior-07.jpg',
                'icon' => 'cup',
            ],
        ];
        $benefits = [
            [
                'title' => 'Limited Membership',
                'copy' => 'Membership is deliberately capped to protect space, access, and the overall standard of the environment.',
                'icon' => 'badge',
            ],
            [
                'title' => 'No Overcrowding',
                'copy' => 'You will not queue for equipment. You will not train around people. You will train properly.',
                'icon' => 'target',
            ],
            [
                'title' => 'Coaching Standard',
                'copy' => 'Everything is built around better training - structure, intent, and progression.',
                'icon' => 'timer',
            ],
            [
                'title' => 'Results Focused',
                'copy' => 'This is not a casual gym environment. It is a space for people who expect to see progress.',
                'icon' => 'spark',
            ],
        ];
        $reviews = [
            [
                'name' => 'James L.',
                'meta' => 'Member since 2023',
                'quote' => '"The difference is immediate. More space, better focus, and the best shape I have been in."',
                'image' => '/assets/images/trainers/personal-trainer-coaching-01.jpg',
            ],
            [
                'name' => 'Sophie M.',
                'meta' => 'Member since 2024',
                'quote' => '"This is the first gym where everything actually works together - training, recovery, environment."',
                'image' => '/assets/images/trainers/personal-trainer-coaching-08.jpg',
            ],
            [
                'name' => 'Daniel K.',
                'meta' => 'Member since 2023',
                'quote' => '"Once you train here, it is very hard to go back to a normal gym."',
                'image' => '/assets/images/trainers/personal-trainer-coaching-10.jpg',
            ],
        ];
    @endphp

    <div data-page-identity="boutique-facilities-gallery" data-boutique-meta-store="facilities" class="bg-white text-[#050505]">
        <section class="px-4 pb-8 pt-2 sm:px-6 lg:px-8">
            <div class="relative mx-auto min-h-[31rem] max-w-[92rem] overflow-hidden rounded-[1.75rem] bg-[#050505] shadow-[0_24px_70px_rgba(28,43,51,0.22)]">
                <img src="{{ $heroImage }}" alt="{{ $gymName }} performance training floor" class="absolute inset-0 h-full w-full object-cover">
                <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.88)_0%,rgba(0,0,0,0.64)_34%,rgba(0,0,0,0.18)_68%,rgba(0,0,0,0.06)_100%)]"></div>
                <div class="relative z-10 flex min-h-[31rem] items-center px-6 py-14 sm:px-10 lg:px-16">
                    <div class="max-w-[39rem]">
                        <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">THE FACILITY</p>
                        <h1 class="mt-5 font-[var(--tenant-font-display)] text-[clamp(3rem,6.4vw,5.4rem)] font-extrabold leading-[1.05] tracking-[-0.045em] text-white">
                            A different<br>
                            standard of gym.
                        </h1>
                        <p class="mt-6 max-w-xl text-lg leading-8 text-white/82">A private training environment for those who take their progress seriously. No overcrowding. No distractions. No compromise.</p>
                        <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-center">
                            <a href="{{ $membershipsHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-7 text-sm font-bold text-white shadow-[0_16px_34px_rgba(0,100,224,0.34)] transition duration-200 hover:-translate-y-0.5 hover:bg-[#0143B5]">Apply for Membership</a>
                            <a href="{{ $contactHref }}" class="inline-flex min-h-12 items-center gap-3 rounded-full px-5 text-sm font-bold text-white transition duration-200 hover:bg-white/10">
                                <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border border-white/30 bg-white/10">
                                    <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 12h8"></path><path d="m13 7 5 5-5 5"></path></svg>
                                </span>
                                Book a Private Tour
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="px-4 py-8 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-[82rem]">
                <div class="grid gap-6 lg:grid-cols-[1fr_0.45fr] lg:items-end">
                    <div>
                        <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#0064E0]">Premium spaces</p>
                        <h2 class="mt-3 font-[var(--tenant-font-display)] text-[clamp(2rem,3.5vw,3rem)] font-extrabold leading-tight tracking-[-0.035em] text-[#050505]">Designed with purpose</h2>
                    </div>
                    <p class="max-w-xl text-sm leading-6 text-[#465A69] lg:justify-self-end">FLEX is built differently. Every detail - from the layout of the floor to the equipment we select - is designed to support focused, uninterrupted training. No excess. No wasted space. Just an environment that allows you to train properly, every time you walk in.</p>
                </div>

                <div class="mt-8 rounded-[1.25rem] border border-[#DEE3E9] bg-[#F7F8FA] px-6 py-5 text-lg font-extrabold leading-7 tracking-[-0.02em] text-[#1C2B33] shadow-[0_12px_28px_rgba(28,43,51,0.06)]">
                    Built for professionals, athletes, and individuals who expect more from their training.
                </div>

                <div class="mt-8 grid gap-6 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($facilityCards as $card)
                        <article class="overflow-hidden rounded-[1.2rem] border border-[#DEE3E9] bg-white shadow-[0_14px_34px_rgba(28,43,51,0.08)] transition duration-300 hover:-translate-y-1 hover:shadow-[0_22px_48px_rgba(28,43,51,0.13)]">
                            <img src="{{ $card['image'] }}" alt="{{ $card['title'] }} at {{ $gymName }}" loading="lazy" class="aspect-[16/9] w-full object-cover">
                            <div class="flex gap-5 p-5">
                                <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-black text-white">
                                    @if ($card['icon'] === 'barbell')
                                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7v10"></path><path d="M18 7v10"></path><path d="M3 9v6"></path><path d="M21 9v6"></path><path d="M6 12h12"></path></svg>
                                    @elseif ($card['icon'] === 'heart')
                                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19.5 12.6 12 20l-7.5-7.4a5 5 0 0 1 7.5-6.5 5 5 0 0 1 7.5 6.5Z"></path></svg>
                                    @elseif ($card['icon'] === 'drop')
                                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3s6 6.4 6 11a6 6 0 0 1-12 0c0-4.6 6-11 6-11Z"></path></svg>
                                    @elseif ($card['icon'] === 'lock')
                                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
                                    @elseif ($card['icon'] === 'cup')
                                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8h11v5a5 5 0 0 1-5 5H9a3 3 0 0 1-3-3Z"></path><path d="M17 9h1a3 3 0 0 1 0 6h-1"></path></svg>
                                    @else
                                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="5" width="14" height="14" rx="2"></rect><path d="M9 9h6v6H9z"></path></svg>
                                    @endif
                                </span>
                                <div>
                                    <h3 class="text-lg font-extrabold tracking-[-0.02em] text-[#050505]">{{ $card['title'] }}</h3>
                                    <p class="mt-2 text-sm leading-6 text-[#465A69]">{{ $card['copy'] }}</p>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="px-4 py-5 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-[82rem] gap-5 rounded-[1.55rem] bg-black px-6 py-8 text-white shadow-[0_18px_50px_rgba(5,5,5,0.18)] sm:px-10 lg:grid-cols-[0.65fr_1.35fr] lg:items-center">
                <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">NOT YOUR STANDARD GYM</p>
                <div class="grid gap-4 text-[clamp(1.5rem,2.7vw,2.8rem)] font-extrabold leading-tight tracking-[-0.04em] md:grid-cols-2">
                    <p>Most gyms are built for volume.</p>
                    <p class="text-white/72">Ours is built for focus.</p>
                </div>
            </div>
        </section>

        <section class="px-4 py-5 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-[92rem] gap-8 rounded-[1.55rem] bg-black px-6 py-9 text-white shadow-[0_18px_50px_rgba(5,5,5,0.22)] sm:px-10 lg:grid-cols-[0.9fr_2fr] lg:items-center">
                <div>
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">WHY FLEX</p>
                    <h2 class="mt-4 font-[var(--tenant-font-display)] text-[clamp(1.9rem,3vw,2.6rem)] font-extrabold tracking-[-0.035em]">Not built for everyone</h2>
                </div>
                <div class="grid gap-5 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach ($benefits as $benefit)
                        <article class="flex gap-4">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-[#0064E0]/50 text-[#47A5FA]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 14.6 8.5l6 .9-4.3 4.2 1 5.9L12 16.7 6.7 19.5l1-5.9-4.3-4.2 6-.9Z"></path></svg>
                            </span>
                            <div>
                                <h3 class="text-sm font-extrabold">{{ $benefit['title'] }}</h3>
                                <p class="mt-2 text-sm leading-6 text-white/74">{{ $benefit['copy'] }}</p>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="px-4 py-8 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-[82rem] gap-6 lg:grid-cols-[0.42fr_1fr] lg:items-center">
                <div>
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#0064E0]">MEMBER RESULTS</p>
                    <h2 class="mt-3 font-[var(--tenant-font-display)] text-[clamp(2rem,3.5vw,3rem)] font-extrabold leading-tight tracking-[-0.035em]">What our members say</h2>
                </div>
                <div class="grid gap-5 md:grid-cols-3">
                    @foreach ($reviews as $review)
                        <article class="flex min-h-[18rem] flex-col rounded-[1.25rem] border border-[#DEE3E9] bg-white p-5 shadow-[0_14px_34px_rgba(28,43,51,0.08)]">
                            <div class="grid grid-cols-[4.5rem_1fr] gap-4">
                                <img src="{{ $review['image'] }}" alt="{{ $review['name'] }}" loading="lazy" class="h-[4.5rem] w-[4.5rem] rounded-full object-cover">
                                <div class="min-w-0">
                                    <div class="flex h-5 items-center gap-1 text-[#0064E0]" aria-label="Five star review">
                                        @for ($i = 0; $i < 5; $i++)
                                            <svg aria-hidden="true" class="h-4 w-4 shrink-0 fill-current" viewBox="0 0 24 24"><path d="M12 3 14.7 8.6l6.2.9-4.5 4.4 1.1 6.1L12 17.1 6.5 20l1.1-6.1-4.5-4.4 6.2-.9Z"></path></svg>
                                        @endfor
                                    </div>
                                    <p class="mt-3 text-sm leading-6 text-[#1C2B33]">{{ $review['quote'] }}</p>
                                </div>
                            </div>
                            <div class="mt-auto pt-5">
                                <h3 class="text-sm font-extrabold text-[#050505]">{{ $review['name'] }}</h3>
                                <p class="text-sm text-[#5D6C7B]">{{ $review['meta'] }}</p>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="px-4 py-8 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-[82rem] gap-8 rounded-[1.55rem] border border-[#DEE3E9] bg-[#F7F8FA] p-6 shadow-[0_14px_34px_rgba(28,43,51,0.08)] sm:p-10 lg:grid-cols-[0.85fr_1.15fr] lg:items-center">
                <div>
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#0064E0]">Membership value</p>
                    <h2 class="mt-3 font-[var(--tenant-font-display)] text-[clamp(2rem,3.6vw,3.4rem)] font-extrabold leading-tight tracking-[-0.04em] text-[#050505]">A different standard</h2>
                </div>
                <div class="space-y-5 text-base leading-7 text-[#1C2B33]">
                    <p>Most gyms optimise for volume. We optimise for experience.</p>
                    <p>That means fewer members, more space, and an environment that supports real training - not just access to equipment.</p>
                    <p class="rounded-[1rem] bg-white px-5 py-4 text-lg font-extrabold tracking-[-0.02em] text-[#050505] shadow-[0_8px_20px_rgba(28,43,51,0.06)]">If how you train matters, where you train matters.</p>
                </div>
            </div>
        </section>

        <section class="px-4 pb-8 pt-2 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-[92rem] overflow-hidden rounded-[1.55rem] bg-black text-white shadow-[0_18px_50px_rgba(5,5,5,0.22)] lg:grid-cols-[0.9fr_1.1fr]">
                <div class="px-6 py-10 sm:px-10 lg:px-14">
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">Apply below</p>
                    <h2 class="mt-4 font-[var(--tenant-font-display)] text-[clamp(2rem,4vw,3.35rem)] font-extrabold leading-tight tracking-[-0.04em]">Membership is limited</h2>
                    <p class="mt-5 max-w-xl text-base leading-7 text-white/76">We keep our membership intentionally low to maintain the quality of the space and experience. If you are serious about your training, apply below.</p>
                    <a href="{{ $membershipsHref }}" class="mt-7 inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-7 text-sm font-bold text-white shadow-[0_16px_34px_rgba(0,100,224,0.34)] transition duration-200 hover:-translate-y-0.5 hover:bg-[#0143B5]">Apply for Membership</a>
                </div>
                <div class="relative min-h-[18rem]">
                    <img src="{{ $featureImage }}" alt="{{ $gymName }} premium facilities" loading="lazy" class="absolute inset-0 h-full w-full object-cover">
                    <div class="absolute inset-0 bg-gradient-to-r from-black/35 via-transparent to-black/20"></div>
                </div>
            </div>
        </section>
    </div>
@endsection
