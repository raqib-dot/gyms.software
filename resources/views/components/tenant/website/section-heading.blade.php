@props([
    'eyebrow' => null,
    'title',
    'copy' => null,
    'align' => 'left',
    'tone' => 'light',
])

@php
    $isCentered = $align === 'center';
    $textTone = $tone === 'dark' ? 'text-slate-950' : 'text-white';
    $copyTone = $tone === 'dark' ? 'text-slate-600' : 'text-white/72';
    $eyebrowTone = $tone === 'dark'
        ? 'text-slate-500'
        : 'text-[color:color-mix(in_srgb,var(--brand-primary)_72%,white)]';
@endphp

<div @class([$isCentered ? 'mx-auto max-w-3xl text-center' : 'max-w-3xl', 'space-y-3']) data-reveal>
    @if ($eyebrow)
        <p @class([$eyebrowTone, 'text-xs font-extrabold uppercase tracking-[0.32em]'])>{{ $eyebrow }}</p>
    @endif
    <h2 @class([$textTone, 'font-[var(--tenant-font-display)] text-3xl font-black tracking-tight sm:text-4xl lg:text-5xl'])>{{ $title }}</h2>
    @if ($copy)
        <p @class([$copyTone, 'max-w-2xl text-base leading-relaxed sm:text-lg'])>{{ $copy }}</p>
    @endif
</div>
