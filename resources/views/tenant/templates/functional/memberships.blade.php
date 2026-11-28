@extends('tenant.templates.layout')

@section('content')
    @php
        $plans = array_values($website['plans']);
    @endphp

    <div class="space-y-8" data-page-identity="functional-memberships-lab">
        <x-tenant.website.hero
            badge="Access layers"
            eyebrow="Membership options"
            :title="$website['content']['memberships']['hero']['heading']"
            :copy="$website['content']['memberships']['hero']['subheading']"
            :image="$website['content']['memberships']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' memberships'"
            :primary-label="'Compare plans'"
            :primary-href="'#functional-plans'"
            :chips="['Featured plan', 'All visible plans', 'Community pricing']"
            :note="'Use the featured plan to steer members toward the right level of coached access, not just the cheapest option.'"
        />

        <section id="functional-plans" class="grid gap-5 lg:grid-cols-2 xl:grid-cols-3">
            @foreach ($plans as $index => $plan)
                <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" />
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-[1.02fr_0.98fr]">
            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Value framing" title="Explain plans through coaching, access, and weekly rhythm." copy="Functional members respond better to structure and training cadence than to abstract pricing copy." tone="dark" />
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['memberships']['feature']['media_url']"
                    :alt="$website['gym']['name'] . ' memberships support image'"
                    badge="Recommended tier"
                    note="The secondary image helps the pricing page feel coached and premium before the visitor compares access levels."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Recommended tier</p>
                    <p class="mt-4 text-base leading-relaxed text-white/74">The lead card gets a gradient frame and glow so the recommendation feels deliberate and visible at a glance.</p>
                </aside>
            </div>
        </section>
    </div>
@endsection

