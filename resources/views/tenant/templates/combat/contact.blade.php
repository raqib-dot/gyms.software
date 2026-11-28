@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="combat-contact-corner">
        <x-tenant.website.hero
            badge="Contact the corner"
            eyebrow="Location / enquiries"
            :title="$website['content']['contact']['hero']['heading']"
            :copy="$website['content']['contact']['hero']['subheading']"
            :image="$website['content']['contact']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' contact'"
            :primary-label="$website['gym']['phone'] !== '' ? $website['gym']['phone'] : 'Email the gym'"
            :primary-href="$website['gym']['phone'] !== '' ? 'tel:' . preg_replace('/\s+/', '', $website['gym']['phone']) : ($website['gym']['email'] !== '' ? 'mailto:' . $website['gym']['email'] : '/memberships')"
            :chips="['First session', 'Call ahead', 'Find the gym']"
            :note="'Keep the contact page direct and operational: where to arrive, who to call, and what to expect before stepping onto the floor.'"
        />

        <section class="grid gap-6 xl:grid-cols-[0.95fr_1.05fr]">
            <article class="rounded-[2rem] border border-white/10 bg-white/6 p-6 shadow-2xl shadow-black/20 backdrop-blur-xl sm:p-8" data-reveal>
                <p class="text-xs font-extrabold uppercase tracking-[0.3em] tenant-brand-text">Direct contact</p>
                <div class="mt-6 grid gap-4">
                    @foreach ([
                        ['label' => 'Phone', 'value' => $website['gym']['phone']],
                        ['label' => 'Email', 'value' => $website['gym']['email']],
                        ['label' => 'Address', 'value' => $website['gym']['full_address']],
                    ] as $item)
                        @if ($item['value'] !== '')
                            <div class="rounded-[1.5rem] border border-white/10 bg-black/15 p-5 text-sm text-white/78">
                                <p class="text-xs font-extrabold uppercase tracking-[0.28em] text-white/50">{{ $item['label'] }}</p>
                                <p class="mt-3 leading-relaxed">{{ $item['value'] }}</p>
                            </div>
                        @endif
                    @endforeach
                </div>
            </article>

            <div class="grid gap-6">
                <x-tenant.website.media-card
                    :image="$website['content']['contact']['visit']['media_url']"
                    :alt="$website['gym']['name'] . ' visit support image'"
                    badge="Arrival cue"
                    note="Use the second image to make the location page feel like a clean pre-session briefing."
                    style="min-height: 20rem;"
                />

                <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                    <x-tenant.website.section-heading eyebrow="Opening hours" title="Make the first arrival feel straightforward." copy="When the schedule, hours, and contact record are current, the page becomes a clean last step before the trial or sign-up." tone="dark" />

                    <div class="mt-6 grid gap-3">
                        @forelse ($website['gym']['opening_hours'] as $row)
                            <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 px-4 py-4">
                                <span class="font-bold text-slate-950">{{ $row['day'] }}</span>
                                <span class="mt-1 block text-sm text-slate-600">{{ $row['hours'] }}</span>
                            </div>
                        @empty
                            <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 px-4 py-4 text-sm text-slate-600">Opening hours appear here when they are configured.</div>
                        @endforelse
                    </div>
                </article>
            </div>
        </section>
    </div>
@endsection

