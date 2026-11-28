@extends('tenant.templates.layout')

@section('seo_title')
Classes & Training Sessions — {{ $website['gym']['name'] }}
@endsection
@section('seo_description')
Book strength and conditioning classes at {{ $website['gym']['name'] }}. Expert-led sessions built around progressive overload, movement quality, and real results.
@endsection
@section('seo_keywords')
{{ $website['gym']['name'] }} classes, strength classes, conditioning classes, fitness classes, group training, bootcamp, HIIT, powerlifting classes
@endsection

@section('content')
    <div data-page-identity="strength-classes-powerblock" data-strength-cinema="classes">
        <section class="relative isolate min-h-[34rem] overflow-hidden border-b border-white/10 bg-black">
            <img src="{{ $website['content']['classes']['hero']['media_url'] }}" alt="{{ $website['gym']['name'] }} class timetable" class="absolute inset-0 h-full w-full object-cover opacity-75">
            <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.78),rgba(0,0,0,0.34)_48%,rgba(0,0,0,0.7))]"></div>

            <div class="relative mx-auto flex min-h-[34rem] max-w-[92rem] items-end px-5 py-12 sm:px-8 lg:py-16">
                <div class="max-w-5xl">
                    <p class="font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.18em] text-white/64">Training timetable</p>
                    <h1 class="mt-5 font-[var(--tenant-font-display)] text-5xl font-extrabold uppercase leading-none text-white sm:text-7xl lg:text-8xl">{{ $website['content']['classes']['hero']['heading'] }}</h1>
                    <p class="mt-6 max-w-2xl text-base leading-7 text-white/74 sm:text-lg">{{ $website['content']['classes']['hero']['subheading'] }}</p>
                    <div class="mt-8">
                        <a href="{{ data_get($website, 'pages.memberships.visible') ? '/memberships' : '/contact' }}" class="inline-flex min-h-12 items-center justify-center rounded-full border border-white bg-white px-6 font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-black transition hover:bg-black hover:text-white">
                            {{ data_get($website, 'pages.memberships.visible') ? 'View memberships' : 'Contact the gym' }}
                        </a>
                    </div>
                </div>
            </div>
        </section>

        <section class="border-b border-white/10 bg-black px-5 py-16 sm:px-8 lg:py-24">
            <div class="mx-auto max-w-[92rem]">
                <div class="grid gap-8 lg:grid-cols-[0.9fr_1.1fr] lg:items-end">
                    <div>
                        <p class="font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.18em] text-white/54">Live sessions</p>
                        <h2 class="mt-4 font-[var(--tenant-font-display)] text-4xl font-extrabold uppercase leading-none text-white sm:text-5xl">Pick your next session.</h2>
                    </div>
                    <p class="max-w-2xl text-base leading-7 text-white/68">Pick your next session and know exactly what you are walking into.</p>
                </div>

                <div data-schedule-rail="mobile" class="-mx-5 mt-9 overflow-x-auto px-5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden lg:hidden">
                    <div class="flex min-w-max gap-4">
                        @forelse ($website['classes'] as $class)
                            <article class="w-[20rem] rounded-lg border border-white/10 bg-white/[0.03] p-5">
                                <p class="font-[var(--tenant-font-mono)] text-[0.68rem] uppercase tracking-[0.18em] text-white/48">{{ $class['next_session'] ?: __('website.ui.schedule_pending') }}</p>
                                <h3 class="mt-3 font-[var(--tenant-font-display)] text-2xl font-extrabold uppercase text-white">{{ $class['name'] }}</h3>
                                @if ($class['description'] !== '')
                                    <p class="mt-3 text-sm leading-6 text-white/62">{{ $class['description'] }}</p>
                                @endif
                                <div class="mt-5 flex flex-wrap gap-2 font-[var(--tenant-font-mono)] text-[0.68rem] uppercase tracking-[0.14em] text-white/58">
                                    @if ($class['duration'] !== '')
                                        <span class="rounded-full border border-white/22 px-3 py-2">{{ $class['duration'] }}</span>
                                    @endif
                                    @if ($class['location'] !== '')
                                        <span class="rounded-full border border-white/22 px-3 py-2">{{ $class['location'] }}</span>
                                    @endif
                                </div>
                            </article>
                        @empty
                            <article class="w-[20rem] rounded-lg border border-white/10 bg-white/[0.03] p-5 text-sm leading-6 text-white/62">New classes are being added soon. Contact the team to ask what is running this week.</article>
                        @endforelse
                    </div>
                </div>

                <div data-schedule-grid="desktop" class="mt-9 hidden border-y border-white/10 lg:block">
                    @forelse ($website['classes'] as $class)
                        <article class="grid gap-5 border-b border-white/10 py-6 last:border-b-0 lg:grid-cols-[0.7fr_1fr_0.8fr] lg:items-center">
                            <p class="font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.18em] text-white/48">{{ $class['next_session'] ?: __('website.ui.schedule_pending') }}</p>
                            <div>
                                <h3 class="font-[var(--tenant-font-display)] text-3xl font-extrabold uppercase text-white">{{ $class['name'] }}</h3>
                                @if ($class['description'] !== '')
                                    <p class="mt-2 text-sm leading-6 text-white/62">{{ $class['description'] }}</p>
                                @endif
                            </div>
                            <div class="font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.14em] text-white/58 lg:text-right">
                                @if ($class['duration'] !== '')
                                    <span>{{ $class['duration'] }}</span>
                                @endif
                                @if ($class['location'] !== '')
                                    <span class="block">{{ $class['location'] }}</span>
                                @endif
                            </div>
                        </article>
                    @empty
                        <p class="py-6 text-sm leading-6 text-white/62">New classes are being added soon. Contact the team to ask what is running this week.</p>
                    @endforelse
                </div>
            </div>
        </section>

        <section class="grid bg-black lg:grid-cols-2">
            <div class="min-h-[26rem] border-b border-white/10 lg:border-b-0 lg:border-r lg:border-white/10">
                <img src="{{ $website['content']['classes']['schedule']['media_url'] }}" alt="{{ $website['gym']['name'] }} coaching floor" class="h-full w-full object-cover">
            </div>
            <div class="px-5 py-16 sm:px-8 lg:px-12 lg:py-24">
                <p class="font-[var(--tenant-font-mono)] text-xs uppercase tracking-[0.18em] text-white/54">Session focus</p>
                <h2 class="mt-4 font-[var(--tenant-font-display)] text-4xl font-extrabold uppercase leading-none text-white sm:text-5xl">Every session has a purpose.</h2>
                <div class="mt-8 divide-y divide-white/10 border-y border-white/10">
                    @foreach (data_get($template, 'copy_defaults.classes.editorial.highlights', []) as $highlight)
                        <article class="py-5">
                            <h3 class="font-[var(--tenant-font-display)] text-2xl font-extrabold uppercase text-white">{{ $highlight['title'] }}</h3>
                            <p class="mt-2 text-sm leading-6 text-white/62">{{ $highlight['copy'] }}</p>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>
    </div>
@endsection
