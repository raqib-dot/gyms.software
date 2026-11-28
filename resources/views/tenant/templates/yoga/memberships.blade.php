@extends('tenant.templates.layout')

@section('content')
    @php
        $plans = array_values($website['plans']);
    @endphp

    <div class="space-y-8" data-page-identity="yoga-memberships-practice">
        <x-tenant.website.hero
            badge="Practice support"
            eyebrow="Membership options"
            :title="$website['content']['memberships']['hero']['heading']"
            :copy="$website['content']['memberships']['hero']['subheading']"
            :image="$website['content']['memberships']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' memberships'"
            :primary-label="'Explore plans'"
            :primary-href="'#yoga-plans'"
            :chips="['Recommended plan', 'All visible tiers', 'Supportive framing']"
            :note="'Use the featured plan to guide new students, but keep the page supportive rather than sales-heavy.'"
        />

        <section id="yoga-plans" class="grid gap-5 lg:grid-cols-2">
            @foreach ($plans as $index => $plan)
                <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" />
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-[0.94fr_1.06fr]">
            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['memberships']['feature']['media_url']"
                    :alt="$website['gym']['name'] . ' memberships support image'"
                    badge="Practice support"
                    note="Use the support image to keep plan comparison grounded in practice care rather than a hard sell."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Featured tier</p>
                    <p class="mt-4 text-base leading-relaxed text-white/74">The recommendation stays visible, but the pricing tone remains calm and grounded in practice support.</p>
                </aside>
            </div>

            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Supportive framing" title="Frame memberships around consistency, access, and practice care." copy="Yoga memberships rarely benefit from aggressive sales language, so the structure does the work while the tone stays gentle." tone="dark" />
            </article>
        </section>
    </div>
@endsection

