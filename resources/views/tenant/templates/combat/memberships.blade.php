@extends('tenant.templates.layout')

@section('content')
    @php
        $plans = array_values($website['plans']);
    @endphp

    <div class="space-y-8" data-page-identity="combat-memberships-guard">
        <x-tenant.website.hero
            badge="Fight passes"
            eyebrow="Membership access"
            :title="$website['content']['memberships']['hero']['heading']"
            :copy="$website['content']['memberships']['hero']['subheading']"
            :image="$website['content']['memberships']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' memberships'"
            :primary-label="'See the line-up'"
            :primary-href="'#combat-plans'"
            :chips="['Most popular plan', 'Direct debit', 'Fight-camp tiering']"
            :note="'Give the lead plan the main-event treatment while still showing the full visible plan line-up underneath.'"
        />

        <section id="combat-plans" class="grid gap-5 lg:grid-cols-2 xl:grid-cols-3">
            @foreach ($plans as $index => $plan)
                <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" />
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-[1.05fr_0.95fr]">
            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Guard up" title="Plan presentation should feel like access to the floor, the camp, or the corner." copy="Combat gyms convert better when plans are framed by what training unlocks, not just by billing language." tone="dark" />
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['memberships']['feature']['media_url']"
                    :alt="$website['gym']['name'] . ' memberships support image'"
                    badge="Main event"
                    note="The support image keeps the pricing page feeling like floor access, not a plain fee table."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Main event</p>
                    <p class="mt-4 text-base leading-relaxed text-white/74">Use the featured tier to steer newcomers toward the membership the gym actually wants to sell.</p>
                </aside>
            </div>
        </section>
    </div>
@endsection

