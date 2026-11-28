@props([
    'eyebrow' => null,
    'title',
    'copy' => null,
    'image',
    'imageAlt' => '',
    'primaryLabel' => null,
    'primaryHref' => null,
    'secondaryLabel' => null,
    'secondaryHref' => null,
    'chips' => [],
    'align' => 'left',
    'minHeight' => 'min-h-[30rem]',
    'note' => null,
    'badge' => null,
])

@php
    $isCentered = $align === 'center';
@endphp

<section class="group relative isolate overflow-hidden rounded-[2rem] border border-white/10 shadow-[0_30px_90px_rgba(2,6,23,0.34)]" data-reveal>
    <div class="absolute inset-0">
        <img src="{{ $image }}" alt="{{ $imageAlt }}" class="h-full w-full object-cover transition duration-700 group-hover:scale-105">
        <div class="absolute inset-0 bg-[linear-gradient(115deg,rgba(2,6,23,0.88),rgba(2,6,23,0.48)_48%,rgba(2,6,23,0.8))]"></div>
        <div class="absolute inset-0 bg-[radial-gradient(circle_at_top_left,color-mix(in_srgb,var(--brand-primary)_24%,transparent),transparent_34rem)]"></div>
    </div>

    <div class="relative grid {{ $minHeight }} items-end px-6 py-8 sm:px-8 lg:px-10 lg:py-10">
        <div @class([$isCentered ? 'mx-auto max-w-4xl text-center' : 'max-w-3xl', 'space-y-6'])>
            @if ($badge)
                <span class="inline-flex min-h-10 items-center rounded-full border border-white/15 bg-white/10 px-4 text-[0.68rem] font-extrabold uppercase tracking-[0.28em] text-white/80 backdrop-blur-xl">
                    {{ $badge }}
                </span>
            @endif
            @if ($eyebrow)
                <p class="text-xs font-extrabold uppercase tracking-[0.34em] text-[color:color-mix(in_srgb,var(--brand-primary)_76%,white)]">{{ $eyebrow }}</p>
            @endif
            <h1 class="font-[var(--tenant-font-display)] text-4xl font-black tracking-[-0.06em] text-white sm:text-5xl lg:text-7xl">{{ $title }}</h1>
            @if ($copy)
                <p class="max-w-2xl text-base leading-relaxed text-white/74 sm:text-lg">{{ $copy }}</p>
            @endif

            @if ($chips !== [])
                <div class="flex flex-wrap gap-2">
                    @foreach ($chips as $chip)
                        <span class="inline-flex min-h-10 items-center rounded-full border border-white/12 bg-white/8 px-4 text-xs font-bold uppercase tracking-[0.24em] text-white/82 backdrop-blur-xl">
                            {{ $chip }}
                        </span>
                    @endforeach
                </div>
            @endif

            @if ($primaryLabel || $secondaryLabel)
                <div class="flex flex-wrap gap-3">
                    @if ($primaryLabel && $primaryHref)
                        <a href="{{ $primaryHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full bg-[linear-gradient(135deg,var(--brand-primary),var(--brand-secondary))] px-6 text-sm font-black tracking-tight text-slate-950 shadow-[0_0_40px_color-mix(in_srgb,var(--brand-primary)_38%,transparent)] transition duration-200 hover:-translate-y-0.5">
                            {{ $primaryLabel }}
                        </a>
                    @endif
                    @if ($secondaryLabel && $secondaryHref)
                        <a href="{{ $secondaryHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full border border-white/12 bg-white/8 px-6 text-sm font-bold tracking-tight text-white transition duration-200 hover:-translate-y-0.5 hover:border-white/28 hover:bg-white/12">
                            {{ $secondaryLabel }}
                        </a>
                    @endif
                </div>
            @endif
        </div>

        @if ($note)
            <div class="mt-8 max-w-sm rounded-[1.5rem] border border-white/10 bg-black/30 px-4 py-4 text-sm leading-relaxed text-white/78 backdrop-blur-xl">
                {{ $note }}
            </div>
        @endif
    </div>
</section>
