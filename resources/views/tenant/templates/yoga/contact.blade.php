@extends('tenant.templates.layout')

@section('content')
    <div class="space-y-8" data-page-identity="yoga-contact-sanctuary">
        <x-tenant.website.hero
            badge="Sanctuary contact"
            eyebrow="Visit the studio"
            :title="$website['content']['contact']['hero']['heading']"
            :copy="$website['content']['contact']['hero']['subheading']"
            :image="$website['content']['contact']['hero']['media_url']"
            :image-alt="$website['gym']['name'] . ' contact'"
            :primary-label="$website['gym']['email'] !== '' ? $website['gym']['email'] : 'Call the studio'"
            :primary-href="$website['gym']['email'] !== '' ? 'mailto:' . $website['gym']['email'] : ($website['gym']['phone'] !== '' ? 'tel:' . preg_replace('/\s+/', '', $website['gym']['phone']) : '/memberships')"
            :chips="['Find the studio', 'Ask a question', 'Plan your first visit']"
            :note="'Use the contact page like the last calm touchpoint before a student arrives in the room.'"
        />

        <section class="grid gap-6 xl:grid-cols-[1fr_1fr]">
            <article class="rounded-[2rem] border border-slate-200 bg-white p-6 text-slate-950 shadow-2xl sm:p-8" data-reveal>
                <x-tenant.website.section-heading eyebrow="Contact details" title="Give students the essentials without breaking the calmer tone." copy="Keep the final step simple, supportive, and easy to act on." tone="dark" />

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
                    badge="Studio calm"
                    note="Use the second image to make the final step feel quieter, clearer, and more grounded."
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

