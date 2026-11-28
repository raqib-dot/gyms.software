@props([
    'items' => [],
    'tone' => 'dark',
])

@php
    $panelTone = $tone === 'light'
        ? 'border-slate-200 bg-white text-slate-950'
        : 'border-white/10 bg-white/6 text-white';
    $labelTone = $tone === 'light' ? 'text-slate-500' : 'text-white/55';
    $valueTone = $tone === 'light' ? 'text-slate-950' : 'text-white';
@endphp

<div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-reveal>
    @foreach ($items as $item)
        <div @class([$panelTone, 'rounded-[1.5rem] border px-4 py-4 shadow-xl shadow-black/10 backdrop-blur-xl'])>
            <p @class([$labelTone, 'text-[0.68rem] font-extrabold uppercase tracking-[0.28em]'])>{{ $item['label'] }}</p>
            <p @class([$valueTone, 'mt-3 font-[var(--tenant-font-display)] text-xl font-black tracking-tight'])>{{ $item['value'] }}</p>
            @if (!empty($item['copy']))
                <p @class([$labelTone, 'mt-2 text-sm leading-relaxed'])>{{ $item['copy'] }}</p>
            @endif
        </div>
    @endforeach
</div>
