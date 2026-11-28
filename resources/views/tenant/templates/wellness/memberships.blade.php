@extends('tenant.templates.layout')

@section('content')
    @php
        $plans = array_values($website['plans']);
    @endphp

    <div class="space-y-8" data-page-identity="wellness-memberships-reserve">
        <x-tenant.website.hero
            badge="Membership reserve"
            eyebrow="Wellness tiers"
            :title="$website['content']['memberships']['hero']['heading']"
            :copy="$website['content']['memberships']['hero']['subheading']"
            :image="$website['content']['memberships']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' memberships'"
            :primary-label="'See every plan'"
            :primary-href="'#wellness-plans'"
            :chips="['Recommended tier', 'Club benefits', 'Quiet luxury']"
            :note="'Use the featured card to lead the eye, but keep the overall pricing experience composed and premium.'"
        />

        <section id="wellness-plans" class="grid gap-5 lg:grid-cols-2">
            @foreach ($plans as $index => $plan)
                <x-tenant.website.membership-card :plan="$plan" :featured="$index === 0" />
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-[0.94fr_1.06fr]">
            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['memberships']['feature']['media_url']"
                    :alt="$website['gym']['name'] . ' memberships support image'"
                    badge="Featured tier"
                    note="Use the support image to keep the memberships page aspirational and recovery-led."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Featured tier</p>
                    <p class="mt-4 text-base leading-relaxed text-white/74">The recommended tier gets a glow and gradient edge, but the page avoids aggressive sales cues.</p>
                </aside>
            </div>

            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Value framing" title="Sell recovery, access, and atmosphere as much as equipment." copy="Premium wellness gyms need the membership page to feel aspirational, not transactional." tone="dark" />
            </article>
        </section>
    </div>
@endsection

