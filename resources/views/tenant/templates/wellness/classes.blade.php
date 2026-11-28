@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="wellness-classes-club">
        <x-tenant.website.hero
            badge="Guided sessions"
            eyebrow="Wellness classes"
            :title="$website['content']['classes']['hero']['heading']"
            :copy="$website['content']['classes']['hero']['subheading']"
            :image="$website['content']['classes']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' classes'"
            :primary-label="'Explore the timetable'"
            :primary-href="'#wellness-board'"
            :chips="['Guided experiences', 'Recovery rhythm', 'Calmer pace']"
            :note="'The schedule still needs strong usability, but the overall tone should stay closer to an upscale club than a hard-sell bootcamp.'"
        />

        <div id="wellness-board">
            <x-tenant.website.schedule-board
                :classes="$website['classes']"
                heading="A lighter visual rhythm for classes and guided sessions."
                copy="Keep the mobile rail fast and the desktop board crisp without losing the quieter brand tone."
            />
        </div>

        <section class="grid gap-6 xl:grid-cols-[1fr_1fr]">
            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Club feel" title="Let the timetable feel helpful rather than noisy." copy="Members should be able to plan their visits quickly, but the page still needs to carry the premium brand mood." tone="dark" />
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['classes']['schedule']['media_url']"
                    :alt="$website['gym']['name'] . ' wellness classes support image'"
                    badge="Quiet rhythm"
                    note="Use the support image to keep the timetable calm, premium, and clearly wellness-led."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Quiet confidence</p>
                    <p class="mt-4 text-base leading-relaxed text-white/74">The classes page should feel measured, curated, and precise instead of over-decorated.</p>
                </aside>
            </div>
        </section>
    </div>
@endsection

