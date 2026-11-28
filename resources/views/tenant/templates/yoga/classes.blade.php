@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="yoga-classes-flow">
        <x-tenant.website.hero
            badge="Practice board"
            eyebrow="Yoga classes"
            :title="$website['content']['classes']['hero']['heading']"
            :copy="$website['content']['classes']['hero']['subheading']"
            :image="$website['content']['classes']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' classes'"
            :primary-label="'See the board'"
            :primary-href="'#yoga-board'"
            :chips="['Flows', 'Breath-led', 'Guided practice']"
            :note="'The timetable still needs to be usable, but the overall feel should stay softer and more considered than the default fitness treatment.'"
        />

        <div id="yoga-board">
            <x-tenant.website.schedule-board
                :classes="$website['classes']"
                heading="A schedule board that feels calm without becoming vague."
                copy="The mobile rail stays thumb-friendly, and the desktop board stays crisp enough for regular students planning the week."
            />
        </div>

        <section class="grid gap-6 xl:grid-cols-[1fr_1fr]">
            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Practice-first" title="Keep class discovery soft, clear, and guided." copy="The schedule should support existing students and new enquiries without dropping into generic timetable visuals." tone="dark" />
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['classes']['schedule']['media_url']"
                    :alt="$website['gym']['name'] . ' yoga classes support image'"
                    badge="Flow rhythm"
                    note="Use the support image to keep the schedule grounded in the studio atmosphere rather than a plain timetable."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Flow rhythm</p>
                    <p class="mt-4 text-base leading-relaxed text-white/74">The class page should feel paced and intentional rather than dense and transactional.</p>
                </aside>
            </div>
        </section>
    </div>
@endsection

