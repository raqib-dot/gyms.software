@props([
    'plan',
    'featured' => false,
    'badge' => null,
])

@php
    $badgeText = $badge ?: ($featured ? __('website.ui.most_popular') : null);
    // A gym that prices women and men separately needs the card to say which
    // price this is. Plans open to anyone say nothing, as they always have.
    $planAudience = (string) ($plan['audience'] ?? 'anyone');
@endphp

<article
    @if ($featured)
        data-featured-plan="most-popular"
    @endif
    @class([
        'group relative z-0 overflow-visible rounded-[2rem] border p-6 transition duration-300 hover:z-20 focus-within:z-20',
        'border-white/10 bg-white/6 shadow-2xl shadow-black/20 backdrop-blur-xl hover:-translate-y-1' => !$featured,
        'bg-[linear-gradient(180deg,rgba(255,255,255,0.12),rgba(255,255,255,0.06))] shadow-[0_0_56px_color-mix(in_srgb,var(--brand-primary)_28%,transparent)] hover:-translate-y-1 hover:scale-[1.01]' => $featured,
    ])
    @style($featured ? 'border-color: transparent; background-image: linear-gradient(var(--tenant-surface-2), var(--tenant-surface-2)), linear-gradient(135deg, var(--brand-primary), var(--brand-secondary)); background-origin: border-box; background-clip: padding-box, border-box;' : null)
>
    @if ($badgeText)
        <div class="absolute right-5 top-5 rounded-full bg-[linear-gradient(135deg,var(--brand-primary),var(--brand-secondary))] px-3 py-1 text-[0.68rem] font-extrabold uppercase tracking-[0.26em] text-slate-950 shadow-[0_0_28px_color-mix(in_srgb,var(--brand-primary)_36%,transparent)]">
            {{ $badgeText }}
        </div>
    @endif

    <div class="space-y-5">
        <div>
            <p class="text-xs font-extrabold uppercase tracking-[0.3em] text-white/55">{{ $plan['billing'] !== '' ? $plan['billing'] : __('website.ui.membership') }}</p>
            <h3 class="mt-3 font-[var(--tenant-font-display)] text-3xl font-black tracking-tight text-white">{{ $plan['name'] }}</h3>
            @if ($planAudience !== 'anyone')
                <span data-plan-audience class="mt-3 inline-flex rounded-full border border-white/12 bg-white/8 px-3 py-1 text-[0.68rem] font-extrabold uppercase tracking-[0.26em] text-white/70">{{ __('website.ui.plan_audience_'.$planAudience) }}</span>
            @endif
            <p class="mt-4 text-4xl font-black tracking-tight text-white">{{ $plan['price'] }}</p>
        </div>

        @if ($plan['description'] !== '')
            <p class="text-sm leading-relaxed text-white/74">{{ $plan['description'] }}</p>
        @endif

        <div class="pt-2">
            @if ($plan['checkout_path'])
                <a href="{{ $plan['checkout_path'] }}" class="inline-flex min-h-12 items-center justify-center rounded-full bg-[linear-gradient(135deg,var(--brand-primary),var(--brand-secondary))] px-5 text-sm font-black tracking-tight text-slate-950 shadow-[0_0_32px_color-mix(in_srgb,var(--brand-primary)_36%,transparent)] transition duration-200 hover:-translate-y-0.5">
                    {{ __('website.ui.choose_plan') }}
                </a>
            @else
                <span class="inline-flex min-h-12 items-center justify-center rounded-full border border-white/12 bg-white/8 px-5 text-sm font-bold tracking-tight text-white/82">
                    {{ __('website.ui.enquire_now') }}
                </span>
            @endif
        </div>
    </div>
</article>
