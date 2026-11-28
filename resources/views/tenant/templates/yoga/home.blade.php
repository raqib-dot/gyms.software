@extends('tenant.templates.layout')

@section('content')
    @php
        $previewClasses = array_slice($website['classes'], 0, 2);
        $previewPlans = array_slice($website['plans'], 0, 2);
    @endphp

    <x-tenant.website.hero
        badge="Ritual / practice"
        eyebrow="Yoga studio"
        :title="$website['hero']['heading']"
        :copy="$website['hero']['subheading']"
        :image="$website['hero']['media_url']"
        :image-alt="$website['gym']['name'] . ' yoga studio'"
        :primary-label="$website['hero']['cta_label']"
        :primary-href="data_get($website, 'pages.classes.visible') ? '/classes' : '#yoga-story'"
        :secondary-label="$website['gym']['email'] !== '' ? $website['gym']['email'] : null"
        :secondary-href="$website['gym']['email'] !== '' ? 'mailto:' . $website['gym']['email'] : null"
        :chips="['Practice-led', 'Airy spacing', 'Mind-body tone']"
        :note="'Yoga needs more ritual and more room. The layout stays cleaner, slower, and more breath-led than the other templates.'"
    />

    <section id="yoga-story" class="grid gap-6 xl:grid-cols-[1.02fr_0.98fr]">
        <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Studio mood" title="A softer public site for studios built around practice and ritual." copy="Use more whitespace, simpler language, and a calmer rhythm so members feel the tone before they book a class." tone="dark" />

            <div class="mt-6 grid gap-4">
                @foreach (['Guided practice styles and gentle framing', 'A calmer schedule presentation for returning students', 'Memberships that feel like practice support rather than hard upsell'] as $line)
                    <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5 text-sm leading-relaxed text-slate-600">{{ $line }}</div>
                @endforeach
            </div>
        </article>

        <div class="grid gap-6">
            <x-tenant.website.media-card
                :image="$website['content']['home']['story']['media_url']"
                :alt="$website['gym']['name'] . ' yoga environment'"
                badge="Practice tone"
                note="The page should feel lighter and more spacious without slipping into generic wellness cliches."
                style="min-height: 24rem;"
            />

            <div class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Member promise</p>
                <p class="mt-4 text-base leading-relaxed text-white/74">Let the homepage feel like the first minute inside the studio: calm, clear, and intentional.</p>
            </div>
        </div>
    </section>

    <section class="grid gap-6 xl:grid-cols-2">
        <div class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Classes preview" title="Practice styles and next sessions stay visible without turning noisy." copy="Keep enough structure for fast booking, but hold onto the calmer pace." />

            <div class="mt-6 grid gap-4">
                @forelse ($previewClasses as $class)
                    <div class="rounded-[1.5rem] border border-white/10 bg-black/15 p-5">
                        <p class="text-xs font-extrabold uppercase tracking-[0.28em] text-white/50">{{ $class['next_session'] ?: 'Live class' }}</p>
                        <h3 class="mt-3 tenant-font-display text-2xl font-black tracking-tight text-white">{{ $class['name'] }}</h3>
                    </div>
                @empty
                    <div class="rounded-[1.5rem] border border-white/10 bg-black/15 p-5 text-sm text-white/72">Visible classes will appear here once they are published.</div>
                @endforelse
            </div>
        </div>

        <div class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Membership preview" title="Memberships framed as ongoing support for practice." copy="The public pricing page can still use a featured tier, but the tone stays softer and more supportive." tone="dark" />

            <div class="mt-6 grid gap-4">
                @foreach ($previewPlans as $index => $plan)
                    <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" tone="light" />
                @endforeach
            </div>
        </div>
    </section>
@endsection




