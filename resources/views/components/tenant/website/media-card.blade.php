@props([
    'image',
    'alt' => '',
    'ratio' => 'aspect-video',
    'badge' => null,
    'note' => null,
    'overlay' => true,
    'class' => '',
])

<div {{ $attributes->merge(['class' => "group relative isolate overflow-hidden rounded-[2rem] border border-white/10 bg-black/20 shadow-2xl shadow-black/25 {$ratio} {$class}"]) }} data-reveal>
    <img src="{{ $image }}" alt="{{ $alt }}" class="h-full w-full object-cover transition duration-700 group-hover:scale-105">
    @if ($overlay)
        <div class="absolute inset-0 bg-[linear-gradient(180deg,rgba(2,6,23,0.08),rgba(2,6,23,0.72))]"></div>
    @endif

    @if ($badge)
        <div class="absolute right-4 top-4 rounded-full border border-white/15 bg-black/30 px-4 py-2 text-[0.68rem] font-extrabold uppercase tracking-[0.28em] text-white/80 backdrop-blur-xl">
            {{ $badge }}
        </div>
    @endif

    @if ($note)
        <div class="absolute bottom-4 left-4 max-w-xs rounded-[1.5rem] border border-white/10 bg-black/35 px-4 py-4 text-sm leading-relaxed text-white/80 backdrop-blur-xl">
            {{ $note }}
        </div>
    @endif
</div>
