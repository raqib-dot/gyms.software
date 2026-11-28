@extends('tenant.templates.layout')

@section('seo_title')
Facilities — {{ $website['gym']['name'] }}
@endsection
@section('seo_description')
Explore the facilities at {{ $website['gym']['name'] }}. World-class strength equipment, open gym floor, and everything you need to train at your best.
@endsection
@section('seo_keywords')
{{ $website['gym']['name'] }} facilities, gym equipment, strength equipment, open gym, weightlifting, squat racks, barbells
@endsection

@section('content')
    @php
        $membershipsHref = data_get($website, 'pages.memberships.visible') ? data_get($website, 'pages.memberships.href', '/memberships') : data_get($website, 'pages.contact.href', '/contact');
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : data_get($website, 'pages.home.href', '/');
        $facilityCards = [
            [
                'title' => 'Strength Floor',
                'copy' => 'Premium racks, free weights, and training space built for focused lifting.',
                'icon' => 'barbell',
            ],
            [
                'title' => 'Conditioning Zone',
                'copy' => 'Room to push intervals, finishers, sled work, and high-output sessions.',
                'icon' => 'pulse',
            ],
            [
                'title' => 'Member Access',
                'copy' => 'Clean, practical facilities that make regular training easier to stick with.',
                'icon' => 'access',
            ],
        ];
        $atmosphereImages = [
            [
                'label' => 'Strength floor',
                'url' => data_get($website, 'content.facilities.hero.media_url', $template['hero_image_path']),
            ],
            [
                'label' => 'Coached training',
                'url' => data_get($website, 'content.facilities.feature.media_url', data_get($website, 'content.home.story.media_url', $template['hero_image_path'])),
            ],
            [
                'label' => 'Recovery-ready environment',
                'url' => data_get($website, 'content.contact.visit.media_url', data_get($website, 'content.home.story.media_url', $template['hero_image_path'])),
            ],
        ];
    @endphp

    <div data-page-identity="strength-facilities-floor" data-strength-cinema="facilities" data-strength-luxury-facilities class="bg-[radial-gradient(circle_at_78%_10%,rgba(var(--strength-accent-rgb),0.10),transparent_24rem),linear-gradient(180deg,#050505_0%,#0a0a0a_42%,#050505_100%)]">
        <section class="relative isolate overflow-hidden border-b border-white/10 bg-black">
            <img src="{{ data_get($website, 'content.facilities.hero.media_url', $template['hero_image_path']) }}" alt="{{ $website['gym']['name'] }} facilities" class="absolute inset-0 h-full w-full object-cover opacity-72">
            <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.96)_0%,rgba(0,0,0,0.76)_40%,rgba(0,0,0,0.34)_72%,rgba(0,0,0,0.84)_100%)]"></div>
            <div class="absolute inset-x-0 bottom-0 h-48 bg-gradient-to-t from-[#050505] to-transparent"></div>

            <div data-strength-hero-content class="relative mx-auto flex min-h-[34rem] max-w-[75rem] items-end px-5 pb-16 pt-24 sm:px-8 lg:min-h-[42rem] lg:pb-20">
                <div class="max-w-4xl">
                    <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Facilities</p>
                    <h1 class="mt-5 font-[var(--tenant-font-display)] text-[clamp(3.2rem,8vw,7.8rem)] font-black uppercase leading-[0.86] tracking-tight text-white">Built for serious training</h1>
                    <p class="mt-7 max-w-2xl text-base leading-7 text-white/78 sm:text-lg">A focused strength and conditioning environment with the equipment, access, and space members need to train consistently.</p>
                    <div class="mt-9 flex flex-col gap-4 sm:flex-row">
                        <a href="{{ $membershipsHref }}" class="inline-flex min-h-14 items-center justify-center rounded-xl bg-[var(--strength-accent-fill)] px-8 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_0_34px_rgba(var(--strength-accent-rgb),0.26)] transition duration-300 hover:scale-[1.02] hover:bg-[var(--strength-accent-hover)] hover:shadow-[0_0_46px_rgba(var(--strength-accent-rgb),0.42)]">View Memberships</a>
                        <a href="{{ $contactHref }}" class="inline-flex min-h-14 items-center justify-center rounded-xl border border-white/24 px-8 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-white transition duration-300 hover:scale-[1.02] hover:border-white hover:bg-white hover:text-black">Ask a Question</a>
                    </div>
                </div>
            </div>
        </section>

        <section class="px-5 py-16 sm:px-8 lg:py-24">
            <div class="mx-auto max-w-[75rem]">
                <div class="grid gap-5 lg:grid-cols-3">
                    @foreach ($facilityCards as $card)
                        <article class="group flex min-h-[19rem] flex-col rounded-2xl border border-white/10 bg-[linear-gradient(145deg,rgba(255,255,255,0.07),rgba(255,255,255,0.02))] p-8 shadow-[0_18px_60px_rgba(0,0,0,0.45),inset_0_1px_0_rgba(255,255,255,0.07)] transition duration-300 hover:-translate-y-1 hover:border-[var(--strength-accent)]/45 hover:shadow-[0_26px_86px_rgba(0,0,0,0.62),0_0_34px_rgba(var(--strength-accent-rgb),0.10)]">
                            <span class="inline-flex h-14 w-14 items-center justify-center rounded-2xl border border-[var(--strength-accent)]/45 bg-[var(--strength-accent)]/8 text-[var(--strength-accent)]">
                                <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                    @if ($card['icon'] === 'barbell')
                                        <path d="M4 8v8M8 6v12M16 6v12M20 8v8M8 12h8"></path>
                                    @elseif ($card['icon'] === 'pulse')
                                        <path d="M3 12h4l2-6 4 12 2-6h6"></path>
                                    @else
                                        <path d="M8 11V7a4 4 0 0 1 8 0v4"></path><rect x="5" y="11" width="14" height="10" rx="2"></rect>
                                    @endif
                                </svg>
                            </span>
                            <h2 class="mt-8 font-[var(--tenant-font-display)] text-3xl font-black uppercase leading-none text-white">{{ $card['title'] }}</h2>
                            <p class="mt-5 text-base leading-7 text-white/66">{{ $card['copy'] }}</p>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section data-strength-atmosphere-gallery class="px-5 pb-16 sm:px-8 lg:pb-24">
            <div class="mx-auto max-w-[75rem]">
                <div class="grid gap-8 lg:grid-cols-[0.9fr_1.1fr] lg:items-end">
                    <div>
                        <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Atmosphere</p>
                        <h2 class="mt-4 font-[var(--tenant-font-display)] text-[clamp(2.6rem,5vw,5.4rem)] font-black uppercase leading-[0.88] text-white">Designed like a performance club.</h2>
                        <p class="mt-6 max-w-xl text-base leading-7 text-white/68">Premium gyms sell more than equipment. They sell the feeling of walking into a space where training matters, recovery is respected, and every detail pushes members to raise their standards.</p>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        @foreach ($atmosphereImages as $image)
                            <figure class="group relative min-h-[18rem] overflow-hidden rounded-2xl border border-white/10 bg-black shadow-[0_24px_70px_rgba(0,0,0,0.48)] sm:min-h-[22rem]">
                                <img src="{{ $image['url'] }}" alt="{{ $website['gym']['name'] }} {{ strtolower($image['label']) }}" class="absolute inset-0 h-full w-full object-cover opacity-80 grayscale transition duration-700 group-hover:scale-105 group-hover:grayscale-0">
                                <div class="absolute inset-0 bg-[linear-gradient(180deg,rgba(0,0,0,0.06),rgba(0,0,0,0.78))]"></div>
                                <figcaption class="absolute inset-x-0 bottom-0 p-5 font-[var(--tenant-font-mono)] text-[0.66rem] font-bold uppercase tracking-[0.16em] text-white">{{ $image['label'] }}</figcaption>
                            </figure>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        <section class="px-5 pb-16 sm:px-8 lg:pb-24">
            <div class="mx-auto grid max-w-[75rem] overflow-hidden rounded-2xl border border-white/10 bg-[#090909] shadow-[0_24px_80px_rgba(0,0,0,0.52)] lg:grid-cols-[0.52fr_0.48fr]">
                <div class="p-8 lg:p-12">
                    <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Training environment</p>
                    <h2 class="mt-4 font-[var(--tenant-font-display)] text-[clamp(2.6rem,5vw,4.8rem)] font-black uppercase leading-[0.9] tracking-tight text-white">Everything has a purpose.</h2>
                    <p class="mt-6 max-w-xl text-base leading-7 text-white/70">From strength work to conditioning, the floor is designed to help members move with intent, stay consistent, and make progress without distractions.</p>
                    <p class="mt-5 rounded-2xl border border-[var(--strength-accent)]/20 bg-[var(--strength-accent)]/8 px-5 py-4 text-sm font-semibold leading-6 text-white/78">Recovery-ready environment with space to reset, breathe, and come back stronger between hard sessions.</p>
                </div>
                <div class="relative min-h-[22rem] overflow-hidden">
                    <img src="{{ data_get($website, 'content.facilities.feature.media_url', data_get($website, 'content.contact.visit.media_url', $template['hero_image_path'])) }}" alt="{{ $website['gym']['name'] }} training environment" class="absolute inset-0 h-full w-full object-cover grayscale">
                    <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.72),rgba(0,0,0,0.12))]"></div>
                </div>
            </div>
        </section>
    </div>
@endsection
