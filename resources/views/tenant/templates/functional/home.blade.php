@extends('tenant.templates.layout')

@section('content')
    @php
        $previewClasses = array_slice($website['classes'], 0, 4);
        $previewPlans = array_slice($website['plans'], 0, 3);
        $metrics = [
            ['label' => 'Classes live', 'value' => (string) count($website['classes']), 'copy' => 'The public timetable stays synced from the coaching setup.'],
            ['label' => 'Plans visible', 'value' => (string) count($website['plans']), 'copy' => 'Memberships marked visible land straight onto the site.'],
            ['label' => 'Community tone', 'value' => 'Lab / team', 'copy' => 'Built for high-energy group training and challenge-led programming.'],
        ];
    @endphp

    <x-tenant.website.hero
        badge="Performance lab"
        eyebrow="Functional fitness"
        :title="$website['hero']['heading']"
        :copy="$website['hero']['subheading']"
        :image="$website['hero']['media_url']"
        :image-alt="$website['gym']['name'] . ' functional fitness'"
        :primary-label="$website['hero']['cta_label']"
        :primary-href="data_get($website, 'pages.classes.visible') ? '/classes' : '#functional-grid'"
        :secondary-label="$website['gym']['email'] !== '' ? $website['gym']['email'] : null"
        :secondary-href="$website['gym']['email'] !== '' ? 'mailto:' . $website['gym']['email'] : null"
        :chips="['Community-led', 'Metrics first', 'Coach energy']"
        :note="'The functional template reads like a performance lab: denser, data-aware, and tuned for coached groups.'"
    />

    <section id="functional-grid" class="grid gap-6 xl:grid-cols-[1.05fr_0.95fr]">
        <article class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Signal board" title="Lead with pace, metrics, and community proof." copy="Functional gyms usually convert on coaching energy and class cadence, so the homepage needs to feel more alive." />
            <div class="mt-6">
                <x-tenant.website.stacked-metrics :items="$metrics" />
            </div>
        </article>

        <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Programming preview" title="Show the next blocks before the member hits the schedule page." copy="Use short, denser cards and a more technical tone to match the training style." tone="dark" />

            <div class="mt-6 grid gap-4 sm:grid-cols-2">
                @forelse ($previewClasses as $class)
                    <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5">
                        <p class="text-xs font-extrabold uppercase tracking-[0.28em] text-slate-500">{{ $class['next_session'] ?: 'Live class' }}</p>
                        <h3 class="mt-3 tenant-font-display text-xl font-black tracking-tight text-slate-950">{{ $class['name'] }}</h3>
                    </div>
                @empty
                    <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5 text-sm leading-relaxed text-slate-600">Visible classes will turn this into a live programming board.</div>
                @endforelse
            </div>
        </article>
    </section>

    <section class="grid gap-6 xl:grid-cols-[0.92fr_1.08fr]">
        <div class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
            <x-tenant.website.section-heading eyebrow="Memberships" title="Keep plans clear, but frame them through coaching access and training rhythm." copy="Functional members buy consistency, coaching, and accountability more than just open access." tone="dark" />

            <div class="mt-6 grid gap-4">
                @foreach ($previewPlans as $index => $plan)
                    <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" tone="light" />
                @endforeach
            </div>
        </div>

        <x-tenant.website.media-card
            :image="$website['content']['home']['story']['media_url']"
            :alt="$website['gym']['name'] . ' performance lab'"
            badge="Lab atmosphere"
            note="The brand should feel sharper and more disciplined than a generic community gym site."
            style="min-height: 24rem;"
        />
    </section>
@endsection




