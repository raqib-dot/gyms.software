@props(['title', 'value', 'icon', 'color' => 'primary', 'trend' => null, 'trendUp' => true, 'subtext' => null])

@php
    $iconBg = 'bg-neutral-900';
@endphp

<div {{ $attributes->merge(['class' => 'relative overflow-hidden bg-white rounded-xl p-6 border border-neutral-200 transition-all duration-300 group hover:-translate-y-0.5']) }}
     style="box-shadow: rgba(19, 19, 22, 0.7) 0px 1px 5px -4px, rgba(34, 42, 53, 0.08) 0px 0px 0px 1px, rgba(34, 42, 53, 0.05) 0px 4px 8px 0px;">

    <div class="flex items-center justify-between mb-4">
        <div class="w-10 h-10 rounded-lg {{ $iconBg }} flex items-center justify-center"
             style="box-shadow: rgba(255,255,255,0.15) 0px 2px 0px inset;">
            <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                {{ $icon }}
            </svg>
        </div>

        @if($trend !== null)
            <div class="flex items-center gap-1 {{ $trendUp ? 'text-emerald-700' : 'text-error-600' }} bg-neutral-50 border border-neutral-200 px-2 py-1 rounded-md">
                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $trendUp ? 'M5 10l7-7m0 0l7 7m-7-7v18' : 'M19 14l-7 7m0 0l-7-7m7 7V3' }}"/>
                </svg>
                <span class="text-xs font-bold">{{ $trend }}%</span>
            </div>
        @endif

        {{ $header_slot ?? '' }}
    </div>

    <div>
        <h3 class="text-3xl font-semibold text-neutral-900 tracking-tight">{{ $value }}</h3>
        <p class="text-sm font-medium text-neutral-500 mt-1">{{ $title }}</p>

        @if($subtext)
            <p class="text-xs text-neutral-400 mt-3 flex items-center gap-1">
                {{ $subtext }}
            </p>
        @endif

        {{ $slot }}
    </div>
</div>
