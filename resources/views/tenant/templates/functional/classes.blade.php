@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="functional-classes-circuit">
        <x-tenant.website.hero
            badge="Class grid"
            eyebrow="Functional timetable"
            :title="$website['content']['classes']['hero']['heading']"
            :copy="$website['content']['classes']['hero']['subheading']"
            :image="$website['content']['classes']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' schedule'"
            :primary-label="'See the board'"
            :primary-href="'#functional-board'"
            :chips="['Team training', 'Coach blocks', 'Dense schedule']"
            :note="'This page is built to feel denser than the homepage, with a mobile rail and a clearer desktop board for regular members.'"
        />

        <div id="functional-board">
            <x-tenant.website.schedule-board
                :classes="$website['classes']"
                heading="A board built for members who plan training around the week."
                copy="The schedule becomes horizontal and thumb-friendly on mobile, then compresses into a cleaner desktop grid."
            />
        </div>

        <section class="grid gap-6 xl:grid-cols-[1fr_1fr]">
            <article class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Coach energy</p>
                <p class="mt-4 text-base leading-relaxed text-white/74">Use class naming, timing, and location cues to make the board feel like a real coaching tool instead of a flat list.</p>
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['classes']['schedule']['media_url']"
                    :alt="$website['gym']['name'] . ' functional classes support image'"
                    badge="Class energy"
                    note="Pair the denser timetable with a second visual that reinforces team training and coaching tempo."
                    style="min-height: 20rem;"
                />

                <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                    <x-tenant.website.section-heading eyebrow="Operational clarity" title="Members should know what the session is and when it starts within seconds." copy="The denser grid is intentional: functional gyms often have more repeat visits and faster booking decisions." tone="dark" />
                </article>
            </div>
        </section>
    </div>
@endsection

