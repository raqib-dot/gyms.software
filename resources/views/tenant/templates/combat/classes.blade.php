@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="combat-classes-fightcard">
        <x-tenant.website.hero
            badge="Fight card"
            eyebrow="Combat timetable"
            :title="$website['content']['classes']['hero']['heading']"
            :copy="$website['content']['classes']['hero']['subheading']"
            :image="$website['content']['classes']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' combat classes'"
            :primary-label="'Choose a discipline'"
            :primary-href="'#combat-board'"
            :chips="['Technique', 'Conditioning', 'Sparring prep']"
            :note="'The class page reads like an active fight card: fast, direct, and built around the next session.'"
        />

        <div id="combat-board">
            <x-tenant.website.schedule-board
                :classes="$website['classes']"
                heading="Sessions that separate technique work from pure engine."
                copy="Use the rail on mobile and the grid on desktop to keep the timetable feeling decisive."
            />
        </div>

        <section class="grid gap-6 xl:grid-cols-[1fr_1fr]">
            <article class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Discipline-led</p>
                <p class="mt-4 text-base leading-relaxed text-white/74">Boxing, kickboxing, and mixed martial-arts clubs need pages that feel sharper and more operational than the default boutique treatment.</p>
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['classes']['schedule']['media_url']"
                    :alt="$website['gym']['name'] . ' combat class support image'"
                    badge="Fight prep"
                    note="Give the classes page a second visual hit so the timetable feels like an active fight card."
                    style="min-height: 20rem;"
                />

                <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                    <x-tenant.website.section-heading eyebrow="Why it lands" title="The timetable should feel coached, not cluttered." copy="Use short lines, stronger labels, and clearer discipline framing throughout the schedule." tone="dark" />
                </article>
            </div>
        </section>
    </div>
@endsection

