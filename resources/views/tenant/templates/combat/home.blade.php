@extends('tenant.templates.layout')

@section('content')
    @php
        $previewClasses = array_slice($website['classes'], 0, 3);
        $previewPlans = array_slice($website['plans'], 0, 3);
    @endphp

    <x-tenant.website.hero
        badge="Fight camp energy"
        eyebrow="Combat gym"
        :title="$website['hero']['heading']"
        :copy="$website['hero']['subheading']"
        :image="$website['hero']['media_url']"
        :image-alt="$website['gym']['name'] . ' combat training'"
        :primary-label="$website['hero']['cta_label']"
        :primary-href="data_get($website, 'pages.classes.visible') ? '/classes' : '#combat-programs'"
        :secondary-label="$website['gym']['phone'] !== '' ? $website['gym']['phone'] : null"
        :secondary-href="$website['gym']['phone'] !== '' ? 'tel:' . preg_replace('/\s+/', '', $website['gym']['phone']) : null"
        :chips="['Boxing', 'Striking', 'Fight conditioning']"
        :note="'Sharper contrasts, stronger hierarchy, and more urgency for boxing, kickboxing, and martial-arts operators.'"
    />

    <section id="combat-programs" class="grid gap-6 xl:grid-cols-[1.08fr_0.92fr]">
        <article class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
            <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Fight card</p>
            <h2 class="mt-4 tenant-font-display text-4xl font-black tracking-tight text-white">Programs should feel like disciplines, not generic cards.</h2>

            <div class="mt-6 grid gap-4 sm:grid-cols-3">
                @foreach (['Foundations', 'Sparring prep', 'Conditioning blocks'] as $line)
                    <div class="rounded-[1.5rem] border border-white/10 bg-black/15 p-5 text-sm leading-relaxed text-white/74">{{ $line }}</div>
                @endforeach
            </div>
        </article>

        <aside class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Live disciplines" title="Lead with classes that look like a card, not a brochure." copy="Show the next sessions quickly and let members decide whether they are stepping into technique, conditioning, or fight-camp work." tone="dark" />

            <div class="mt-6 grid gap-4">
                @forelse ($previewClasses as $class)
                    <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5">
                        <p class="text-xs font-extrabold uppercase tracking-[0.28em] text-slate-500">{{ $class['next_session'] ?: 'Live schedule' }}</p>
                        <h3 class="mt-3 tenant-font-display text-2xl font-black tracking-tight text-slate-950">{{ $class['name'] }}</h3>
                    </div>
                @empty
                    <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5 text-sm leading-relaxed text-slate-600">Publish visible classes to turn this into a real fight-card preview.</div>
                @endforelse
            </div>
        </aside>
    </section>

    <section class="grid gap-6 xl:grid-cols-[0.92fr_1.08fr]">
        <div class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Memberships" title="Frame plans like passes into the camp." copy="Give the lead offer the energy of the main event and keep the rest of the line-up visible." tone="dark" />

            <div class="mt-6 grid gap-4">
                @foreach ($previewPlans as $index => $plan)
                    <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" tone="light" />
                @endforeach
            </div>
        </div>

        <x-tenant.website.media-card
            :image="$website['content']['home']['story']['media_url']"
            :alt="$website['gym']['name'] . ' boxing floor'"
            badge="Poster energy"
            note="The public site should land with the same confidence as a well-shot fight poster."
            style="min-height: 24rem;"
        />
    </section>
@endsection




