@extends('tenant.templates.layout')

@section('seo_title')
Contact — {{ $website['gym']['name'] }}
@endsection
@section('seo_description')
Get in touch with {{ $website['gym']['name'] }}. Find our address, phone number, email, and opening hours. We're ready to help you start training.
@endsection
@section('seo_keywords')
{{ $website['gym']['name'] }} contact, gym location, gym address, gym phone number, gym opening hours
@endsection

@section('content')
    @php
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : '/contact';
        $membershipsHref = data_get($website, 'pages.memberships.visible') ? data_get($website, 'pages.memberships.href', '/memberships') : $contactHref;
        $hasDayPass = (bool) data_get($website, 'availability.has_public_day_pass');
        $membershipCtaHref = data_get($website, 'pages.memberships.visible')
            ? rtrim($membershipsHref, '/') . ($hasDayPass ? '#day-pass' : '#plans')
            : $contactHref;
        $contactEnquiryHref = rtrim($contactHref, '/') . '/enquiry';
        $phone = trim((string) $website['gym']['phone']);
        $email = trim((string) $website['gym']['email']);
        $address = trim((string) $website['gym']['full_address']);
        $city = trim((string) data_get($website, 'gym.city', ''));
        $postcode = trim((string) data_get($website, 'gym.postcode', ''));
        $phoneHref = $phone !== '' ? 'tel:' . preg_replace('/[^\d+]/', '', $phone) : $contactHref . '#strength-contact-form';
        $emailHref = $email !== '' ? 'mailto:' . $email : $contactHref . '#strength-contact-form';
        $directionsHref = $address !== ''
            ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address)
            : $contactHref;
        $displayAddress = $address !== '' ? $address : 'Address details coming soon.';
        $visitLine = trim(implode(', ', array_filter([$city, $postcode])));
        $mapLabel = $visitLine !== '' ? $visitLine : 'Find us at the gym';
    @endphp

    <div data-page-identity="strength-contact-compound" data-strength-cinema="contact" class="bg-[radial-gradient(circle_at_78%_10%,rgba(var(--strength-accent-rgb),0.10),transparent_24rem),linear-gradient(180deg,#050505_0%,#0a0a0a_42%,#050505_100%)]">
        <section class="relative isolate overflow-hidden border-b border-white/10 bg-black">
            <img src="{{ $website['content']['contact']['hero']['media_url'] }}" alt="{{ $website['gym']['name'] }} contact page" class="absolute inset-0 h-full w-full object-cover opacity-58">
            <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.94)_0%,rgba(0,0,0,0.76)_34%,rgba(0,0,0,0.42)_62%,rgba(0,0,0,0.88)_100%)]"></div>
            <div class="absolute inset-x-0 bottom-0 h-40 bg-gradient-to-t from-[#050505] to-transparent"></div>

            <div data-strength-hero-content class="relative mx-auto flex min-h-[30rem] max-w-[75rem] items-end px-5 pb-16 pt-20 sm:px-8 lg:min-h-[36rem] lg:pb-20">
                <div class="max-w-3xl">
                    <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Contact us</p>
                    <h1 class="mt-4 font-[var(--tenant-font-display)] text-[clamp(3.2rem,8vw,7.5rem)] font-black uppercase leading-[0.86] tracking-tight text-white">Get in Touch.</h1>
                    <p class="mt-7 max-w-xl text-base leading-7 text-white/78 sm:text-lg">Questions about memberships, training, or getting started? We'll get back to you quickly.</p>
                </div>
            </div>
        </section>

        <section data-strength-contact-options class="relative z-10 -mt-10 px-5 sm:px-8">
            <div class="mx-auto grid max-w-[75rem] overflow-hidden rounded-2xl border border-white/10 bg-[#101010]/88 shadow-[0_24px_80px_rgba(0,0,0,0.58),inset_0_1px_0_rgba(255,255,255,0.08)] backdrop-blur lg:grid-cols-3">
                <a href="{{ $phoneHref }}" class="group flex items-center gap-5 border-b border-white/10 p-6 transition duration-300 hover:bg-white/[0.04] lg:border-b-0 lg:border-r">
                    <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/70 bg-[var(--strength-accent)]/8 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.14)] transition duration-300 group-hover:scale-105 group-hover:bg-[var(--strength-accent-fill)] group-hover:text-[var(--strength-accent-ink)]">
                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.8 19.8 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.9.32 1.77.59 2.61a2 2 0 0 1-.45 2.11L8 9.69a16 16 0 0 0 6.31 6.31l1.25-1.25a2 2 0 0 1 2.11-.45c.84.27 1.71.47 2.61.59A2 2 0 0 1 22 16.92Z"></path>
                        </svg>
                    </span>
                    <span>
                        <span class="block font-[var(--tenant-font-display)] text-lg font-black uppercase text-white">Call Us</span>
                        <span class="mt-1 block text-sm font-semibold text-white/78">{{ $phone !== '' ? $phone : 'Quick answers, instant help' }}</span>
                        <span class="mt-1 block text-sm text-white/56">Speak directly with the team</span>
                    </span>
                </a>

                <a href="#strength-contact-location" class="group flex items-center gap-5 border-b border-white/10 p-6 transition duration-300 hover:bg-white/[0.04] lg:border-b-0 lg:border-r">
                    <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/70 bg-[var(--strength-accent)]/8 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.14)] transition duration-300 group-hover:scale-105 group-hover:bg-[var(--strength-accent-fill)] group-hover:text-[var(--strength-accent-ink)]">
                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                            <circle cx="12" cy="10" r="3"></circle>
                        </svg>
                    </span>
                    <span>
                        <span class="block font-[var(--tenant-font-display)] text-lg font-black uppercase text-white">Visit the Gym</span>
                        <span class="mt-1 block text-sm font-semibold text-white/78">{{ $visitLine !== '' ? $visitLine : 'Come see the space' }}</span>
                        <span class="mt-1 block text-sm text-white/56">See the space and meet us</span>
                    </span>
                </a>

                <a href="{{ $emailHref }}" class="group flex items-center gap-5 p-6 transition duration-300 hover:bg-white/[0.04]">
                    <span class="inline-flex h-14 w-14 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/70 bg-[var(--strength-accent)]/8 text-[var(--strength-accent)] shadow-[0_0_24px_rgba(var(--strength-accent-rgb),0.14)] transition duration-300 group-hover:scale-105 group-hover:bg-[var(--strength-accent-fill)] group-hover:text-[var(--strength-accent-ink)]">
                        <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="m22 7-8.97 5.7a2 2 0 0 1-2.06 0L2 7"></path>
                            <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                        </svg>
                    </span>
                    <span>
                        <span class="block font-[var(--tenant-font-display)] text-lg font-black uppercase text-white">Send a Message</span>
                        <span class="mt-1 block text-sm font-semibold text-white/78">{{ $email !== '' ? $email : 'Use the contact form' }}</span>
                        <span class="mt-1 block text-sm text-white/56">We'll reply within 24 hours</span>
                    </span>
                </a>
            </div>
        </section>

        <section id="strength-contact-form" data-strength-contact-form class="px-5 py-16 sm:px-8 lg:py-20">
            <div class="mx-auto grid max-w-[75rem] gap-8 rounded-2xl border border-white/10 bg-[linear-gradient(135deg,#080808_0%,#111_55%,#070707_100%)] p-6 shadow-[0_28px_90px_rgba(0,0,0,0.58),inset_0_1px_0_rgba(255,255,255,0.07)] lg:grid-cols-[1.15fr_0.85fr] lg:p-10">
                <div>
                    <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Send us a message</p>
                    <h2 class="mt-4 max-w-xl font-[var(--tenant-font-display)] text-[clamp(2.8rem,5vw,5rem)] font-black uppercase leading-[0.9] tracking-tight text-white">We'll get back to you.</h2>
                    <p class="mt-5 max-w-lg text-base leading-7 text-white/68">Tell us what you need and the team will point you in the right direction.</p>

                    @if (session('success'))
                        <div class="mt-7 rounded-2xl border border-[var(--strength-accent)]/30 bg-[var(--strength-accent)]/10 px-5 py-4 text-sm font-semibold text-[var(--strength-accent-bright)]">{{ session('success') }}</div>
                    @endif

                    <form method="POST" action="{{ $contactEnquiryHref }}" class="mt-8 grid gap-4" novalidate>
                        @csrf
                        <input type="hidden" name="subject" value="{{ is_string(old('subject')) ? old('subject') : 'Website contact enquiry' }}">

                        <div class="grid gap-4 sm:grid-cols-2">
                            <label>
                                <span class="text-xs font-black uppercase tracking-[0.18em] text-white/62">Name</span>
                                <input name="full_name" type="text" value="{{ is_string(old('full_name')) ? old('full_name') : '' }}" required placeholder="Full Name" class="mt-2 min-h-14 w-full rounded-xl border border-white/10 bg-white/[0.06] px-4 text-base text-white outline-none transition duration-200 placeholder:text-white/38 focus:border-[var(--strength-accent)]/70 focus:bg-white/[0.08] focus:ring-2 focus:ring-[var(--strength-accent)]/20">
                                @error('full_name')
                                    <span class="mt-1 block text-xs text-rose-300">{{ $message }}</span>
                                @enderror
                            </label>

                            <label>
                                <span class="text-xs font-black uppercase tracking-[0.18em] text-white/62">Email</span>
                                <input name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" required placeholder="Email Address" class="mt-2 min-h-14 w-full rounded-xl border border-white/10 bg-white/[0.06] px-4 text-base text-white outline-none transition duration-200 placeholder:text-white/38 focus:border-[var(--strength-accent)]/70 focus:bg-white/[0.08] focus:ring-2 focus:ring-[var(--strength-accent)]/20">
                                @error('email')
                                    <span class="mt-1 block text-xs text-rose-300">{{ $message }}</span>
                                @enderror
                            </label>
                        </div>

                        <label>
                            <span class="text-xs font-black uppercase tracking-[0.18em] text-white/62">Phone (optional)</span>
                            <input name="phone" type="text" value="{{ is_string(old('phone')) ? old('phone') : '' }}" placeholder="Phone Number (Optional)" class="mt-2 min-h-14 w-full rounded-xl border border-white/10 bg-white/[0.06] px-4 text-base text-white outline-none transition duration-200 placeholder:text-white/38 focus:border-[var(--strength-accent)]/70 focus:bg-white/[0.08] focus:ring-2 focus:ring-[var(--strength-accent)]/20">
                            @error('phone')
                                <span class="mt-1 block text-xs text-rose-300">{{ $message }}</span>
                            @enderror
                        </label>

                        <label>
                            <span class="text-xs font-black uppercase tracking-[0.18em] text-white/62">Message</span>
                            <textarea name="message" rows="5" required placeholder="How can we help?" class="mt-2 w-full rounded-xl border border-white/10 bg-white/[0.06] px-4 py-4 text-base text-white outline-none transition duration-200 placeholder:text-white/38 focus:border-[var(--strength-accent)]/70 focus:bg-white/[0.08] focus:ring-2 focus:ring-[var(--strength-accent)]/20">{{ is_string(old('message')) ? old('message') : '' }}</textarea>
                            @error('message')
                                <span class="mt-1 block text-xs text-rose-300">{{ $message }}</span>
                            @enderror
                        </label>

                        <label class="flex items-start gap-3 rounded-xl border border-white/10 bg-white/[0.045] p-4">
                            <input type="checkbox" name="transactional_consent" value="1" {{ old('transactional_consent') ? 'checked' : '' }} required class="mt-1 h-4 w-4 rounded border-white/30 bg-white/20 text-[var(--strength-accent)] focus:ring-[var(--strength-accent)]">
                            <span class="text-sm leading-5 text-white/70"><strong class="block text-white">Send essential reply emails *</strong>Required so the team can respond to your enquiry.</span>
                        </label>

                        <label class="flex items-start gap-3 rounded-xl border border-white/10 bg-white/[0.045] p-4">
                            <input type="checkbox" name="marketing_consent" value="1" {{ old('marketing_consent') ? 'checked' : '' }} class="mt-1 h-4 w-4 rounded border-white/30 bg-white/20 text-[var(--strength-accent)] focus:ring-[var(--strength-accent)]">
                            <span class="text-sm leading-5 text-white/70"><strong class="block text-white">Send gym updates</strong>Optional offers, announcements, and training updates.</span>
                        </label>

                        <button type="submit" class="group inline-flex min-h-14 w-full items-center justify-center gap-3 rounded-xl bg-[var(--strength-accent-fill)] px-6 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent-ink)] shadow-[0_0_34px_rgba(var(--strength-accent-rgb),0.26)] transition duration-300 hover:scale-[1.02] hover:bg-[var(--strength-accent-hover)] hover:shadow-[0_0_46px_rgba(var(--strength-accent-rgb),0.42)]">
                            Send Message
                            <svg aria-hidden="true" class="h-4 w-4 transition duration-300 group-hover:translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M5 12h14"></path>
                                <path d="m12 5 7 7-7 7"></path>
                            </svg>
                        </button>
                    </form>

                    <p class="mt-5 inline-flex items-center gap-3 text-sm text-white/66">
                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-full border border-[var(--strength-accent)]/50 text-[var(--strength-accent)]">
                            <svg aria-hidden="true" class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="m20 6-11 11-5-5"></path>
                            </svg>
                        </span>
                        We usually respond within 24 hours.
                    </p>
                </div>

                <aside class="rounded-2xl border border-white/10 bg-white/[0.045] p-6 shadow-[inset_0_1px_0_rgba(255,255,255,0.06)] lg:p-8">
                    <h3 class="font-[var(--tenant-font-display)] text-3xl font-black uppercase leading-none text-white">What can we help with?</h3>

                    <div class="mt-8 divide-y divide-white/10">
                        @foreach ([
                            ['title' => 'Membership Questions', 'copy' => 'Help choosing the right plan for your training.'],
                            ['title' => 'Training & Coaching', 'copy' => 'Ask about coaching, classes, and getting started.'],
                            ['title' => 'Facilities & Access', 'copy' => 'Questions about equipment, access, or opening hours.'],
                            ['title' => 'General Enquiries', 'copy' => "Anything else? We're happy to help."],
                        ] as $item)
                            <div class="flex gap-4 py-5 first:pt-0 last:pb-0">
                                <span class="mt-1 inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--strength-accent)]/35 bg-[var(--strength-accent)]/8 text-[var(--strength-accent)]">
                                    <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M12 3 4 7v5c0 5 3.4 8.2 8 9 4.6-.8 8-4 8-9V7l-8-4Z"></path>
                                        <path d="m9 12 2 2 4-5"></path>
                                    </svg>
                                </span>
                                <span>
                                    <span class="block text-base font-black text-white">{{ $item['title'] }}</span>
                                    <span class="mt-1 block text-sm leading-6 text-white/62">{{ $item['copy'] }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </aside>
            </div>
        </section>

        <section id="strength-contact-location" data-strength-contact-location class="px-5 pb-8 sm:px-8 lg:pb-10">
            <div class="mx-auto grid max-w-[75rem] overflow-hidden rounded-2xl border border-white/10 bg-[#090909] shadow-[0_24px_80px_rgba(0,0,0,0.52)] lg:grid-cols-[0.42fr_0.58fr]">
                <div class="p-8 lg:p-10">
                    <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Find Us</p>
                    <h2 class="mt-4 font-[var(--tenant-font-display)] text-[clamp(2.6rem,5vw,4.5rem)] font-black uppercase leading-[0.9] tracking-tight text-white">Visit the Gym</h2>

                    <div class="mt-8 space-y-7">
                        <div class="flex gap-4">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/60 text-[var(--strength-accent)]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path>
                                    <circle cx="12" cy="10" r="3"></circle>
                                </svg>
                            </span>
                            <p class="text-base leading-7 text-white/76">{{ $displayAddress }}</p>
                        </div>

                        <div class="flex gap-4">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-[var(--strength-accent)]/60 text-[var(--strength-accent)]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="9"></circle>
                                    <path d="M12 7v5l3 2"></path>
                                </svg>
                            </span>
                            <p class="text-base leading-7 text-white/76"><span class="block font-black uppercase text-[var(--strength-accent)]">Open 24/7</span>Train when it suits you. Members get 24/7 access.</p>
                        </div>
                    </div>

                    <a href="{{ $directionsHref }}" target="_blank" rel="noopener" class="group mt-9 inline-flex min-h-14 w-full items-center justify-center gap-3 rounded-xl border border-[var(--strength-accent)] px-6 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent)] transition duration-300 hover:scale-[1.02] hover:bg-[var(--strength-accent-fill)] hover:text-[var(--strength-accent-ink)] hover:shadow-[0_0_34px_rgba(var(--strength-accent-rgb),0.34)]">
                        Get Directions
                        <svg aria-hidden="true" class="h-4 w-4 transition duration-300 group-hover:translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M5 12h14"></path>
                            <path d="m12 5 7 7-7 7"></path>
                        </svg>
                    </a>
                </div>

                <div class="relative min-h-[24rem] overflow-hidden bg-[#161616]">
                    <div class="absolute inset-0 bg-[radial-gradient(circle_at_58%_48%,rgba(var(--strength-accent-rgb),0.16),transparent_14rem),linear-gradient(135deg,#222_0%,#111_45%,#1a1a1a_100%)]"></div>
                    <div class="absolute inset-0 opacity-45">
                        <span class="absolute left-[-12%] top-[18%] h-px w-[130%] rotate-[18deg] bg-white/18"></span>
                        <span class="absolute left-[-8%] top-[44%] h-px w-[125%] -rotate-[24deg] bg-white/16"></span>
                        <span class="absolute left-[14%] top-[-10%] h-[120%] w-px rotate-[34deg] bg-white/14"></span>
                        <span class="absolute left-[44%] top-[-10%] h-[120%] w-px rotate-[14deg] bg-white/16"></span>
                        <span class="absolute left-[72%] top-[-10%] h-[120%] w-px -rotate-[18deg] bg-white/12"></span>
                        <span class="absolute left-[-12%] top-[70%] h-px w-[130%] rotate-[12deg] bg-white/12"></span>
                    </div>
                    <div class="absolute left-1/2 top-1/2 flex -translate-x-1/2 -translate-y-1/2 flex-col items-center gap-3 text-center">
                        <span class="inline-flex h-20 w-20 items-center justify-center rounded-full bg-[var(--strength-accent-fill)] text-[var(--strength-accent-ink)] shadow-[0_0_48px_rgba(var(--strength-accent-rgb),0.42)]">
                            <svg aria-hidden="true" class="h-10 w-10" viewBox="0 0 24 24" fill="currentColor">
                                <path d="M12 2a8 8 0 0 0-8 8c0 5.5 8 12 8 12s8-6.5 8-12a8 8 0 0 0-8-8Zm0 11.2A3.2 3.2 0 1 1 12 6.8a3.2 3.2 0 0 1 0 6.4Z"></path>
                            </svg>
                        </span>
                        <span class="rounded-full border border-white/10 bg-black/50 px-4 py-2 text-xs font-bold uppercase tracking-[0.14em] text-white/72 backdrop-blur">{{ $mapLabel }}</span>
                    </div>
                </div>
            </div>
        </section>

        <section data-strength-contact-final-cta class="px-5 pb-16 sm:px-8 lg:pb-24">
            <div class="mx-auto grid max-w-[75rem] overflow-hidden rounded-2xl border border-white/10 bg-[linear-gradient(135deg,#070707_0%,#111_100%)] shadow-[0_24px_80px_rgba(0,0,0,0.55)] lg:grid-cols-[0.36fr_0.64fr]">
                <div class="relative min-h-[16rem] overflow-hidden">
                    <img src="{{ $website['content']['contact']['visit']['media_url'] }}" alt="{{ $website['gym']['name'] }} training floor" class="absolute inset-0 h-full w-full object-cover grayscale">
                    <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(0,0,0,0.2),rgba(0,0,0,0.76))]"></div>
                </div>

                <div class="flex flex-col gap-8 p-8 lg:flex-row lg:items-center lg:justify-between lg:p-10">
                    <div class="max-w-xl">
                        <p class="font-[var(--tenant-font-mono)] text-xs font-bold uppercase tracking-[0.22em] text-[var(--strength-accent)]">Not sure yet?</p>
                        <h2 class="mt-3 font-[var(--tenant-font-display)] text-[clamp(2.3rem,4vw,4.2rem)] font-black uppercase leading-[0.9] tracking-tight text-white">{{ $hasDayPass ? 'Try the Gym First' : 'Find Your Membership' }}</h2>
                        <p class="mt-4 text-base leading-7 text-white/70">{{ $hasDayPass ? 'Start with a day pass and experience it properly.' : 'Explore our available plans and find the right fit for your training.' }}</p>
                    </div>

                    <a href="{{ $membershipCtaHref }}" class="group inline-flex min-h-14 shrink-0 items-center justify-center gap-3 rounded-xl border border-[var(--strength-accent)] px-7 font-[var(--tenant-font-mono)] text-xs font-black uppercase tracking-[0.14em] text-[var(--strength-accent)] transition duration-300 hover:scale-[1.02] hover:bg-[var(--strength-accent-fill)] hover:text-[var(--strength-accent-ink)] hover:shadow-[0_0_34px_rgba(var(--strength-accent-rgb),0.34)]">
                        {{ $hasDayPass ? 'Start With a Day Pass' : 'View Memberships' }}
                        <svg aria-hidden="true" class="h-4 w-4 transition duration-300 group-hover:translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M5 12h14"></path>
                            <path d="m12 5 7 7-7 7"></path>
                        </svg>
                    </a>
                </div>
            </div>
        </section>
    </div>
@endsection
