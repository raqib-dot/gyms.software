@extends('tenant.templates.layout')

@section('content')
    @php
        $classes = array_values($website['classes']);
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : data_get($website, 'pages.home.href', '/');
        $membershipsHref = data_get($website, 'pages.memberships.visible') ? data_get($website, 'pages.memberships.href', '/memberships') : $contactHref;
        $heroImage = data_get($website, 'content.classes.hero.media_url') ?: asset('assets/images/classes/hiit-class-intense-01.jpg');
        $featureImage = data_get($website, 'content.classes.schedule.media_url') ?: asset('assets/images/classes/hiit-class-intense-05.jpg');
        $classCards = [
            [
                'name' => 'Strength',
                'description' => 'Structured strength sessions focused on progressive overload, technique, and measurable progress.',
                'image' => asset('assets/images/classes/hiit-class-intense-02.jpg'),
                'icon' => 'dumbbell',
            ],
            [
                'name' => 'Conditioning',
                'description' => 'High-intensity sessions designed to improve endurance, capacity, and overall fitness.',
                'image' => asset('assets/images/classes/hiit-class-intense-03.jpg'),
                'icon' => 'pulse',
            ],
            [
                'name' => 'Hybrid',
                'description' => 'A balance of strength and conditioning, built for performance and physique.',
                'image' => asset('assets/images/classes/hiit-class-intense-04.jpg'),
                'icon' => 'cross',
            ],
            [
                'name' => 'Recovery / Mobility',
                'description' => 'Slower-paced sessions focused on movement quality, flexibility, and long-term sustainability.',
                'image' => asset('assets/images/classes/hiit-class-intense-06.jpg'),
                'icon' => 'lotus',
            ],
        ];
        $categoryFor = function (string $name, int $index): string {
            $lower = str($name)->lower();

            return match (true) {
                $lower->contains('recover') || $lower->contains('mobility') || $lower->contains('flow') || $lower->contains('sculpt') => 'Recovery',
                $lower->contains('condition') || $lower->contains('hiit') || $lower->contains('engine') => 'Conditioning',
                $lower->contains('hybrid') || $lower->contains('circuit') => 'Hybrid',
                default => ['Strength', 'Conditioning', 'Hybrid', 'Recovery'][$index % 4],
            };
        };
    @endphp

    <div data-boutique-meta-store="classes" data-page-identity="boutique-classes-performance" class="bg-white text-[#1C2B33]">
        <section class="relative isolate min-h-[21rem] overflow-hidden bg-[#050505]">
            <img src="{{ $heroImage }}" alt="Coached classes at {{ $website['gym']['name'] }}" class="absolute inset-0 h-full w-full object-cover opacity-65">
            <div class="absolute inset-0 bg-gradient-to-r from-black via-black/70 to-black/15"></div>
            <div class="relative mx-auto flex min-h-[21rem] max-w-[90rem] items-center px-6 py-16 sm:px-10 lg:px-16">
                <div class="max-w-[36rem] text-white">
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">Classes</p>
                    <h1 class="mt-5 text-5xl font-extrabold leading-[1.05] tracking-[-0.03em] sm:text-6xl">Train with intent.</h1>
                    <p class="mt-5 max-w-[31rem] text-xl font-medium leading-8 text-white/90">Structured sessions designed to build strength, improve conditioning, and keep you consistent.</p>
                    <a href="#schedule" class="mt-8 inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_16px_34px_rgba(0,100,224,0.3)] transition duration-200 hover:scale-[1.03] hover:bg-[#0143B5]">
                        View schedule
                        <span class="ml-3" aria-hidden="true">-&gt;</span>
                    </a>
                </div>
            </div>
        </section>

        <section class="mx-auto max-w-[82rem] px-6 py-10 sm:px-10 lg:px-16">
            <div>
                <h2 class="text-3xl font-extrabold tracking-[-0.025em] text-[#050505]">Our Classes</h2>
                <p class="mt-3 max-w-[45rem] text-base leading-7 text-[#465A69]">A range of coached sessions to help you train better, move better, and perform better.</p>
            </div>

            <div class="mt-7 grid gap-5 md:grid-cols-2 xl:grid-cols-4">
                @foreach ($classCards as $card)
                    <article class="flex min-h-[22rem] flex-col overflow-hidden rounded-[0.75rem] border border-[#DEE3E9] bg-white shadow-[0_12px_30px_rgba(28,43,51,0.1)]">
                        <img src="{{ $card['image'] }}" alt="{{ $card['name'] }} class at {{ $website['gym']['name'] }}" loading="lazy" class="h-40 w-full object-cover">
                        <div class="relative flex flex-1 flex-col px-5 pb-5 pt-10">
                            <span class="absolute -top-7 left-5 inline-flex h-14 w-14 items-center justify-center rounded-full bg-[#0064E0] text-white shadow-[0_12px_24px_rgba(0,100,224,0.28)]">
                                @if ($card['icon'] === 'pulse')
                                    <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l2-6 4 12 2-6h6"></path></svg>
                                @elseif ($card['icon'] === 'cross')
                                    <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 7l10 10"></path><path d="M17 7 7 17"></path></svg>
                                @elseif ($card['icon'] === 'lotus')
                                    <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20c-4-2-6-5-6-9 3 0 5 2 6 5 1-3 3-5 6-5 0 4-2 7-6 9Z"></path><path d="M12 16c-2-2-3-5-1-9l1-2 1 2c2 4 1 7-1 9Z"></path></svg>
                                @else
                                    <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7v10"></path><path d="M18 7v10"></path><path d="M3 10v4"></path><path d="M21 10v4"></path><path d="M6 12h12"></path></svg>
                                @endif
                            </span>
                            <h3 class="text-xl font-extrabold uppercase tracking-[-0.02em] text-[#1C2B33]">{{ $card['name'] }}</h3>
                            <p class="mt-3 text-sm leading-6 text-[#465A69]">{{ $card['description'] }}</p>
                            <a href="#schedule" class="mt-auto pt-5 text-sm font-extrabold uppercase tracking-[0.02em] text-[#0064E0]">View sessions <span aria-hidden="true">-&gt;</span></a>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        <section class="mx-auto max-w-[82rem] px-6 pb-8 sm:px-10 lg:px-16">
            <div class="grid overflow-hidden rounded-[0.75rem] bg-[#050505] shadow-[0_18px_44px_rgba(28,43,51,0.18)] lg:grid-cols-[1.05fr_0.95fr]">
                <img src="{{ $featureImage }}" alt="Featured strength class at {{ $website['gym']['name'] }}" loading="lazy" class="h-full min-h-[17rem] w-full object-cover opacity-80">
                <div class="p-8 text-white lg:p-10">
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">Featured class</p>
                    <h2 class="mt-4 text-4xl font-extrabold tracking-[-0.03em]">Strength Session</h2>
                    <p class="mt-4 max-w-[33rem] text-base leading-7 text-white/85">Build strength with purpose. Each session is coached, structured, and scalable for all levels.</p>
                    <div class="mt-7 grid gap-4 sm:grid-cols-3">
                        @foreach ([['Coached', 'every rep'], ['Progressive', 'programming'], ['Small group', 'environment']] as $item)
                            <div class="flex gap-3">
                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[#0064E0]">
                                    <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20v-8"></path><path d="M8 16h8"></path><circle cx="12" cy="7" r="3"></circle></svg>
                                </span>
                                <p class="text-sm font-semibold leading-5">{{ $item[0] }}<br><span class="font-medium text-white/70">{{ $item[1] }}</span></p>
                            </div>
                        @endforeach
                    </div>
                    <a href="#schedule" class="mt-8 inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-bold uppercase tracking-[0.02em] text-white transition duration-200 hover:scale-[1.03] hover:bg-[#0143B5]">Book a session <span class="ml-3" aria-hidden="true">-&gt;</span></a>
                </div>
            </div>
        </section>

        <section id="schedule" class="mx-auto max-w-[82rem] px-6 py-8 sm:px-10 lg:px-16">
            <div class="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h2 class="text-3xl font-extrabold tracking-[-0.025em] text-[#050505]">Upcoming Sessions</h2>
                    <div class="mt-4 flex flex-wrap gap-3">
                        @foreach (['All classes', 'Strength', 'Conditioning', 'Hybrid', 'Recovery / Mobility'] as $index => $filter)
                            <span class="rounded-full px-5 py-2 text-xs font-bold uppercase tracking-[0.02em] {{ $index === 0 ? 'bg-[#0064E0] text-white' : 'bg-[#F1F4F7] text-[#465A69]' }}">{{ $filter }}</span>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="mt-7 overflow-hidden rounded-[0.5rem] border border-[#DEE3E9] bg-white shadow-[0_12px_30px_rgba(28,43,51,0.08)]">
                <div class="hidden grid-cols-[1fr_2.2fr_1.5fr_1.4fr_1fr_1fr_1fr] gap-4 border-b border-[#DEE3E9] bg-[#F7F8FA] px-6 py-4 text-xs font-bold uppercase tracking-[0.02em] text-[#5D6C7B] md:grid">
                    <span>Time</span><span>Class</span><span>Category</span><span>Coach</span><span>Duration</span><span>Spaces</span><span></span>
                </div>
                @forelse ($classes as $index => $class)
                    @php
                        // Every column comes from the class's next real session. A
                        // class with nothing booked in shows that, not a demo time.
                        $spacesLeft = data_get($class, 'spaces_left');
                        $category = $categoryFor((string) data_get($class, 'name', ''), $index);
                        $tone = match ($category) {
                            'Conditioning' => 'bg-green-100 text-green-800',
                            'Hybrid' => 'bg-purple-100 text-purple-800',
                            'Recovery' => 'bg-orange-100 text-orange-800',
                            default => 'bg-blue-100 text-blue-800',
                        };
                    @endphp
                    <div class="grid gap-3 border-b border-[#DEE3E9] px-6 py-4 text-sm last:border-b-0 md:grid-cols-[1fr_2.2fr_1.5fr_1.4fr_1fr_1fr_1fr] md:items-center">
                        <p class="font-bold text-[#050505]">{{ data_get($class, 'next_session') ?: __('website.ui.schedule_pending') }}</p>
                        <p class="font-semibold text-[#050505]">{{ data_get($class, 'name', 'Strength Session') }}</p>
                        <p><span class="rounded-md px-2 py-1 text-xs font-bold uppercase {{ $tone }}">{{ $category }}</span></p>
                        <p class="font-medium text-[#465A69]">{{ data_get($class, 'coach') }}</p>
                        <p class="text-[#465A69]">{{ data_get($class, 'session_duration') ?: data_get($class, 'duration') }}</p>
                        <p class="font-bold {{ data_get($class, 'is_full') ? 'text-[#465A69]' : 'text-[#0064E0]' }}">{{ data_get($class, 'is_full') ? 'Full' : ($spacesLeft !== null ? $spacesLeft.' left' : '') }}</p>
                        <p><a href="{{ $contactHref }}" class="inline-flex min-h-9 w-full items-center justify-center rounded-md border border-[#0064E0] px-4 text-xs font-bold uppercase text-[#0064E0] transition hover:bg-[#0064E0] hover:text-white">Book</a></p>
                    </div>
                @empty
                    <div class="px-6 py-8 text-center text-sm font-semibold text-[#465A69]">Fresh sessions are being added soon. Contact the team to ask what is running this week.</div>
                @endforelse
            </div>

            <div class="mt-6 text-center">
                <a href="{{ $contactHref }}" class="text-sm font-extrabold uppercase tracking-[0.02em] text-[#0064E0]">View full schedule <span aria-hidden="true">-&gt;</span></a>
            </div>
        </section>

        <section class="mx-auto max-w-[82rem] px-6 py-8 sm:px-10 lg:px-16">
            <div class="rounded-[0.75rem] bg-[#050505] p-8 text-white lg:p-10">
                <h2 class="text-2xl font-extrabold tracking-[-0.02em]">Why our classes are different</h2>
                <div class="mt-8 grid gap-6 md:grid-cols-4">
                    @foreach ([['Small group sizes', 'More coaching. More attention.'], ['Structured programming', 'Every session has a purpose.'], ['Coaching-led sessions', 'Expert coaching in every class.'], ['No overcrowding', 'Space to train properly, every time.']] as $point)
                        <div class="border-white/15 md:border-r md:pr-6 md:last:border-r-0">
                            <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-[#0064E0]">
                                <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                            </span>
                            <h3 class="mt-4 text-lg font-extrabold">{{ $point[0] }}</h3>
                            <p class="mt-2 text-sm leading-6 text-white/75">{{ $point[1] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="bg-[#0064E0] px-6 py-8 text-white sm:px-10 lg:px-16">
            <div class="mx-auto flex max-w-[82rem] flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <h2 class="text-3xl font-extrabold tracking-[-0.025em]">Not just classes. A better way to train.</h2>
                    <p class="mt-2 text-base font-medium text-white/85">Every session is designed to support consistent, high-quality training.</p>
                </div>
                <a href="{{ $membershipsHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full bg-white px-10 text-sm font-bold uppercase tracking-[0.02em] text-[#0064E0] shadow-[0_14px_30px_rgba(0,0,0,0.18)] transition hover:scale-[1.03]">Apply for membership <span class="ml-3" aria-hidden="true">-&gt;</span></a>
            </div>
        </section>
    </div>
@endsection
