@props([
    'classes' => [],
    'heading' => __('website.ui.upcoming_sessions'),
    'copy' => null,
])

<section class="space-y-5" data-reveal>
    <x-tenant.website.section-heading :title="$heading" :copy="$copy" :eyebrow="__('website.ui.class_schedule')" />

    <div data-schedule-rail="mobile" class="-mx-4 overflow-x-auto px-4 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden lg:hidden">
        <div class="flex min-w-max gap-4">
            @foreach ($classes as $class)
                <article class="w-[19rem] rounded-[1.75rem] border border-white/10 bg-white/6 p-5 shadow-xl shadow-black/15 backdrop-blur-xl lg:w-auto">
                    <div class="space-y-3">
                        <div>
                            <p class="text-xs font-extrabold uppercase tracking-[0.3em] text-white/55">{{ $class['next_session'] ?: __('website.ui.schedule_pending') }}</p>
                            <h3 class="mt-3 font-[var(--tenant-font-display)] text-2xl font-black tracking-tight text-white">{{ $class['name'] }}</h3>
                        </div>
                        @if ($class['description'] !== '')
                            <p class="text-sm leading-relaxed text-white/74">{{ $class['description'] }}</p>
                        @endif
                        <div class="flex flex-wrap gap-2 text-xs font-bold uppercase tracking-[0.22em] text-white/62">
                            @if ($class['duration'] !== '')
                                <span class="rounded-full border border-white/10 px-3 py-2">{{ $class['duration'] }}</span>
                            @endif
                            @if ($class['location'] !== '')
                                <span class="rounded-full border border-white/10 px-3 py-2">{{ $class['location'] }}</span>
                            @endif
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    </div>

    <div data-schedule-grid="desktop" class="hidden gap-4 lg:grid lg:grid-cols-3 xl:grid-cols-4">
        @foreach ($classes as $class)
            <article class="rounded-[1.75rem] border border-white/10 bg-white/6 p-5 shadow-xl shadow-black/15 backdrop-blur-xl">
                <div class="space-y-3">
                    <div>
                        <p class="text-xs font-extrabold uppercase tracking-[0.3em] text-white/55">{{ $class['next_session'] ?: __('website.ui.schedule_pending') }}</p>
                        <h3 class="mt-3 font-[var(--tenant-font-display)] text-2xl font-black tracking-tight text-white">{{ $class['name'] }}</h3>
                    </div>
                    @if ($class['description'] !== '')
                        <p class="text-sm leading-relaxed text-white/74">{{ $class['description'] }}</p>
                    @endif
                    <div class="grid gap-2 text-xs font-bold uppercase tracking-[0.22em] text-white/62">
                        @if ($class['duration'] !== '')
                            <span>{{ $class['duration'] }}</span>
                        @endif
                        @if ($class['location'] !== '')
                            <span>{{ $class['location'] }}</span>
                        @endif
                    </div>
                </div>
            </article>
        @endforeach
    </div>
</section>
