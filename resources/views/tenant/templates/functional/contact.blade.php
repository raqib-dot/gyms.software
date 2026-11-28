@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="functional-contact-huddle">
        <x-tenant.website.hero
            badge="Visit / contact"
            eyebrow="Find the gym"
            :title="$website['content']['contact']['hero']['heading']"
            :copy="$website['content']['contact']['hero']['subheading']"
            :image="$website['content']['contact']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' contact'"
            :primary-label="$website['gym']['email'] !== '' ? $website['gym']['email'] : 'Call the gym'"
            :primary-href="$website['gym']['email'] !== '' ? 'mailto:' . $website['gym']['email'] : ($website['gym']['phone'] !== '' ? 'tel:' . preg_replace('/\s+/', '', $website['gym']['phone']) : '/memberships')"
            :chips="['Talk to a coach', 'Visit', 'Join the next session']"
            :note="'Functional gyms usually close through direct conversation, so the contact page stays practical and coach-facing.'"
        />

        <section class="grid gap-6 xl:grid-cols-[0.95fr_1.05fr]">
            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Direct contact" title="Keep the last step fast and clear." copy="Email, phone, and address stay synced from the gym record so the site never drifts out of date." tone="dark" />

                <div class="mt-6 grid gap-4">
                    @foreach ([
                        ['label' => 'Phone', 'value' => $website['gym']['phone']],
                        ['label' => 'Email', 'value' => $website['gym']['email']],
                        ['label' => 'Address', 'value' => $website['gym']['full_address']],
                    ] as $item)
                        @if ($item['value'] !== '')
                            <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 p-5">
                                <p class="text-xs font-extrabold uppercase tracking-[0.28em] text-slate-500">{{ $item['label'] }}</p>
                                <p class="mt-3 text-base leading-relaxed text-slate-700">{{ $item['value'] }}</p>
                            </div>
                        @endif
                    @endforeach
                </div>
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['contact']['visit']['media_url']"
                    :alt="$website['gym']['name'] . ' visit support image'"
                    badge="Team arrival"
                    note="Use the support image to give the last step more community and coaching presence."
                    style="min-height: 20rem;"
                />

                <aside class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                    <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Opening hours</p>
                    <div class="mt-6 grid gap-3">
                        @forelse ($website['gym']['opening_hours'] as $row)
                            <div class="rounded-[1.5rem] border border-white/10 bg-black/15 px-4 py-4 text-sm text-white/78">
                                <span class="font-bold text-white">{{ $row['day'] }}</span>
                                <span class="mt-1 block">{{ $row['hours'] }}</span>
                            </div>
                        @empty
                            <div class="rounded-[1.5rem] border border-white/10 bg-black/15 px-4 py-4 text-sm text-white/72">Opening hours appear here when they are configured.</div>
                        @endforelse
                    </div>
                </aside>
            </div>
        </section>
    </div>
@endsection

