@extends('tenant.templates.layout')

@section('content')
    @php
        $previewPlans = array_slice($website['plans'], 0, 2);
        $previewClasses = array_slice($website['classes'], 0, 2);
    @endphp

    <x-tenant.website.hero
        badge="Wellness reserve"
        eyebrow="Premium wellness gym"
        :title="$website['hero']['heading']"
        :copy="$website['hero']['subheading']"
        :image="$website['hero']['media_url']"
        :image-alt="$website['gym']['name'] . ' wellness floor'"
        :primary-label="$website['hero']['cta_label']"
        :primary-href="data_get($website, 'pages.memberships.visible') ? '/memberships' : '#wellness-story'"
        :secondary-label="$website['gym']['email'] !== '' ? $website['gym']['email'] : null"
        :secondary-href="$website['gym']['email'] !== '' ? 'mailto:' . $website['gym']['email'] : null"
        :chips="['Recovery-led', 'Quiet luxury', 'Hospitality tone']"
        :note="'The wellness template trades noise for composure: luxury restraint, calmer spacing, and more hospitality cues.'"
    />

    <section id="wellness-story" class="grid gap-6 xl:grid-cols-[0.92fr_1.08fr]">
        <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Atmosphere" title="A composed member-facing front door for premium clubs and recovery-led spaces." copy="Use cleaner typography, quieter contrast, and more room around the content so the brand feels elevated instead of generic." tone="dark" />

            <div class="mt-6 grid gap-4">
                @foreach (['Recovery services and classes in one place', 'A softer rhythm without losing conversion clarity', 'Contact and membership details framed like club hospitality'] as $line)
                    <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5 text-sm leading-relaxed text-slate-600">{{ $line }}</div>
                @endforeach
            </div>
        </article>

        <div class="grid gap-6">
            <x-tenant.website.media-card
                :image="$website['content']['home']['story']['media_url']"
                :alt="$website['gym']['name'] . ' wellness facilities'"
                badge="Quiet luxury"
                note="The site should feel more like an upscale club launch than a software-generated template."
                style="min-height: 24rem;"
            />

            <div class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Member promise</p>
                <p class="mt-4 text-base leading-relaxed text-white/74">Let the page say calm, premium, and well-run before a visitor reads any body copy.</p>
            </div>
        </div>
    </section>

    <section class="grid gap-6 xl:grid-cols-2">
        <div class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Classes preview" title="Publish guided sessions without losing the quieter pace." copy="Recovery clubs and wellness gyms still need a live timetable, just without the hard-sell layout." />

            <div class="mt-6 grid gap-4">
                @forelse ($previewClasses as $class)
                    <div class="rounded-[1.5rem] border border-white/10 bg-black/15 p-5">
                        <p class="text-xs font-extrabold uppercase tracking-[0.28em] text-white/50">{{ $class['next_session'] ?: 'Live session' }}</p>
                        <h3 class="mt-3 tenant-font-display text-2xl font-black tracking-tight text-white">{{ $class['name'] }}</h3>
                    </div>
                @empty
                    <div class="rounded-[1.5rem] border border-white/10 bg-black/15 p-5 text-sm text-white/72">Visible classes will appear here once they are published.</div>
                @endforelse
            </div>
        </div>

        <div class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Membership preview" title="Frame plans like club access with recovery-led benefits." copy="The memberships page can carry the detail while the homepage curates the right tone." tone="dark" />

            <div class="mt-6 grid gap-4">
                @foreach ($previewPlans as $index => $plan)
                    <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" tone="light" />
                @endforeach
            </div>
        </div>
    </section>
@endsection




