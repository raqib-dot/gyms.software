@extends('tenant.templates.layout')

@section('content')
    @php
        $contactHref = data_get($website, 'pages.contact.visible') ? data_get($website, 'pages.contact.href', '/contact') : data_get($website, 'pages.home.href', '/');
        $contactEnquiryHref = rtrim($contactHref, '/') . '/enquiry';
        $membershipsHref = data_get($website, 'pages.memberships.visible') ? data_get($website, 'pages.memberships.href', '/memberships') : data_get($website, 'pages.home.href', '/');
        $heroImage = data_get($website, 'content.contact.hero.media_url') ?: asset('assets/images/hero/luxury-gym-interior-04.jpg');
        $featureImage = data_get($website, 'content.contact.visit.media_url') ?: asset('assets/images/hero/luxury-gym-interior-08.jpg');
        $phone = trim((string) data_get($website, 'gym.phone', ''));
        $email = trim((string) data_get($website, 'gym.email', ''));
        $address = trim((string) data_get($website, 'gym.full_address', ''));
        // One row per day the gym has set, each with its own day name. A gym
        // with no hours saved shows no hours rather than ones it never chose.
        $openingHours = array_values((array) data_get($website, 'gym.opening_hours', []));
        $contactActions = [
            ['title' => 'Apply', 'copy' => 'For those ready to train in a focused, high-standard environment.', 'cta' => 'Apply now', 'href' => $membershipsHref, 'icon' => 'user'],
            ['title' => 'Visit', 'copy' => 'Book a private tour and experience the space before committing.', 'cta' => 'Book a tour', 'href' => '#message', 'icon' => 'calendar'],
            ['title' => 'Enquire', 'copy' => 'Ask a question or speak to the team directly.', 'cta' => 'Contact us', 'href' => '#message', 'icon' => 'chat'],
        ];
        $whyPoints = [
            ['title' => 'Limited membership', 'copy' => 'We keep numbers low to protect the quality of the experience.'],
            ['title' => 'No overcrowding', 'copy' => 'Space to train properly, every time you walk in.'],
            ['title' => 'Coaching-led environment', 'copy' => 'Expert coaching, structured sessions, real results.'],
            ['title' => 'Designed for serious training', 'copy' => 'Premium equipment and a space built for performance.'],
        ];
    @endphp

    <div data-page-identity="boutique-contact-concierge" data-boutique-meta-store="contact" class="bg-white text-[#1C2B33]">
        <section class="relative isolate min-h-[23rem] overflow-hidden bg-[#050505]">
            <img src="{{ $heroImage }}" alt="{{ $website['gym']['name'] }} reception and training space" class="absolute inset-0 h-full w-full object-cover opacity-65">
            <div class="absolute inset-0 bg-gradient-to-r from-black via-black/72 to-black/20"></div>
            <div class="relative mx-auto flex min-h-[23rem] max-w-[90rem] items-center px-6 py-16 sm:px-10 lg:px-16">
                <div class="max-w-[38rem] text-white">
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#47A5FA]">Contact</p>
                    <h1 class="mt-5 text-6xl font-extrabold leading-[1.02] tracking-[-0.04em] sm:text-7xl">Start here.</h1>
                    <p class="mt-5 max-w-[32rem] text-xl font-medium leading-8 text-white/90">Apply for membership, book a private tour, or get in touch with the team.</p>
                    <div class="mt-8 flex flex-wrap gap-4">
                        <a href="{{ $membershipsHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_16px_34px_rgba(0,100,224,0.3)] transition duration-200 hover:scale-[1.03] hover:bg-[#0143B5]">Apply for membership <span class="ml-3" aria-hidden="true">-&gt;</span></a>
                        <a href="#visit" class="inline-flex min-h-12 items-center justify-center rounded-full border border-white/80 px-8 text-sm font-bold uppercase tracking-[0.02em] text-white transition duration-200 hover:scale-[1.03] hover:bg-white hover:text-[#050505]">Book a private tour <span class="ml-3" aria-hidden="true">-&gt;</span></a>
                    </div>
                </div>
            </div>
        </section>

        <section class="mx-auto max-w-[82rem] px-6 py-12 text-center sm:px-10 lg:px-16">
            <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#0064E0]">Three ways to connect</p>
            <h2 class="mt-3 text-4xl font-extrabold tracking-[-0.03em] text-[#050505]">How can we help?</h2>
            <div class="mt-8 grid gap-5 md:grid-cols-3">
                @foreach ($contactActions as $action)
                    <article data-boutique-contact-card class="flex min-h-[16rem] flex-col items-center rounded-[0.75rem] border border-[#DEE3E9] bg-white p-8 shadow-[0_12px_30px_rgba(28,43,51,0.08)]">
                        <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-[#E8F3FF] text-[#0064E0]">
                            @if ($action['icon'] === 'calendar')
                                <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="5" width="16" height="15" rx="2"></rect><path d="M8 3v4"></path><path d="M16 3v4"></path><path d="M4 10h16"></path><path d="M8 14h.01"></path><path d="M12 14h.01"></path><path d="M16 14h.01"></path></svg>
                            @elseif ($action['icon'] === 'chat')
                                <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a8 8 0 0 1-8 8H7l-4 3 1.5-5A8 8 0 1 1 21 12Z"></path><path d="M8 12h.01"></path><path d="M12 12h.01"></path><path d="M16 12h.01"></path></svg>
                            @else
                                <svg aria-hidden="true" class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"></circle><path d="M4 21a8 8 0 0 1 16 0"></path></svg>
                            @endif
                        </span>
                        <h3 class="mt-5 text-xl font-extrabold text-[#050505]">{{ $action['title'] }}</h3>
                        <p class="mt-4 max-w-[16rem] text-sm leading-6 text-[#465A69]">{{ $action['copy'] }}</p>
                        <a href="{{ $action['href'] }}" class="mt-auto inline-flex min-h-11 items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-bold uppercase tracking-[0.02em] text-white transition hover:scale-[1.03] hover:bg-[#0143B5]">{{ $action['cta'] }} <span class="ml-3" aria-hidden="true">-&gt;</span></a>
                    </article>
                @endforeach
            </div>
        </section>

        <section id="visit" class="bg-[#F1F4F7] px-6 py-12 sm:px-10 lg:px-16">
            <div class="mx-auto grid max-w-[82rem] gap-10 lg:grid-cols-[0.82fr_1.18fr] lg:items-center">
                <div>
                    <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#0064E0]">Visit the space</p>
                    <h2 class="mt-4 text-4xl font-extrabold tracking-[-0.03em] text-[#050505]">We'd love to show you around.</h2>
                    <p class="mt-5 max-w-[24rem] text-base leading-7 text-[#465A69]">Located in a quiet, accessible setting - designed for focused training.</p>
                    <div class="mt-8 space-y-6 text-sm leading-6 text-[#050505]">
                        <div class="flex gap-4">
                            <span class="mt-1 text-[#0064E0]">[+]</span>
                            <p><strong>{{ $website['gym']['name'] }}</strong><br>{{ $address !== '' ? $address : 'Address details coming soon' }}</p>
                        </div>
                        @if ($openingHours !== [])
                            <div class="flex gap-4">
                                <span class="mt-1 text-[#0064E0]">[ ]</span>
                                <p><strong>Opening Hours</strong>@foreach ($openingHours as $row)<br><span data-boutique-contact-hours-row>{{ $row['day'] }}: {{ $row['hours'] }}</span>@endforeach</p>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="relative min-h-[21rem] overflow-hidden rounded-[0.75rem] border border-[#DEE3E9] bg-[#E7EBEF] shadow-[0_14px_34px_rgba(28,43,51,0.1)]">
                    <div class="absolute inset-0 opacity-70" style="background-image: linear-gradient(90deg, rgba(70,90,105,.12) 1px, transparent 1px), linear-gradient(rgba(70,90,105,.12) 1px, transparent 1px); background-size: 42px 42px;"></div>
                    <div class="absolute inset-0 bg-[radial-gradient(circle_at_70%_35%,rgba(49,162,76,0.2),transparent_14rem),radial-gradient(circle_at_25%_70%,rgba(0,100,224,0.14),transparent_12rem)]"></div>
                    <img src="{{ $featureImage }}" alt="{{ $website['gym']['name'] }} location preview" loading="lazy" class="absolute inset-0 h-full w-full object-cover opacity-15 grayscale">
                    <div class="absolute left-[55%] top-[35%] flex h-16 w-16 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-[#0064E0] text-white shadow-[0_18px_34px_rgba(0,100,224,0.34)]">
                        <svg aria-hidden="true" class="h-9 w-9" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7Zm0 9.5A2.5 2.5 0 1 1 12 6a2.5 2.5 0 0 1 0 5.5Z"></path></svg>
                    </div>
                    <div class="absolute left-[24%] top-[47%] rounded-[0.75rem] bg-white px-6 py-5 shadow-[0_18px_38px_rgba(28,43,51,0.18)]">
                        <p class="font-extrabold text-[#050505]">{{ $website['gym']['name'] }}</p>
                        <p class="mt-1 max-w-[12rem] text-sm leading-5 text-[#465A69]">{{ $address !== '' ? $address : 'Location details coming soon' }}</p>
                    </div>
                </div>
            </div>
        </section>

        <section id="message" class="mx-auto grid max-w-[82rem] gap-8 px-6 py-10 sm:px-10 lg:grid-cols-[0.82fr_1.18fr] lg:px-16">
            <div>
                <p class="text-sm font-bold uppercase tracking-[0.04em] text-[#0064E0]">Get in touch</p>
                <h2 class="mt-4 text-4xl font-extrabold tracking-[-0.03em] text-[#050505]">Send us a message.</h2>
                <p class="mt-5 text-base leading-7 text-[#465A69]">We'll get back to you within 24 hours.</p>
                @if (session('success'))
                    <p class="mt-5 rounded-[0.5rem] bg-green-50 px-4 py-3 text-sm font-semibold text-green-800">{{ session('success') }}</p>
                @endif
                {{-- A refused or held-back enquiry has to say so, or the visitor sees the same form and thinks it was sent. --}}
                @php
                    $enquiryProblems = collect([session('error')])->merge($errors->all())->filter(fn ($problem) => is_string($problem) && trim($problem) !== '')->unique()->values();
                @endphp
                @if ($enquiryProblems->isNotEmpty())
                    <div role="alert" data-contact-enquiry-errors class="mt-5 rounded-[0.5rem] bg-red-50 px-4 py-3 text-sm font-semibold text-red-800">
                        <ul class="list-disc space-y-1 pl-5">
                            @foreach ($enquiryProblems as $problem)
                                <li>{{ $problem }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
            <form method="POST" action="{{ $contactEnquiryHref }}" class="grid gap-3" novalidate>
                @csrf
                <input type="hidden" name="subject" value="{{ is_string(old('subject')) ? old('subject') : 'Website contact enquiry' }}">
                <div class="grid gap-3 sm:grid-cols-2">
                    <input name="full_name" value="{{ is_string(old('full_name')) ? old('full_name') : '' }}" required placeholder="Full name" class="min-h-11 rounded-[0.5rem] border border-[#CBD2D9] bg-white px-4 text-sm text-[#1C2B33] outline-none transition focus:border-[#0064E0] focus:ring-4 focus:ring-[#0064E0]/10">
                    <input type="email" name="email" value="{{ is_string(old('email')) ? old('email') : '' }}" required placeholder="Email address" class="min-h-11 rounded-[0.5rem] border border-[#CBD2D9] bg-white px-4 text-sm text-[#1C2B33] outline-none transition focus:border-[#0064E0] focus:ring-4 focus:ring-[#0064E0]/10">
                </div>
                <input name="phone" value="{{ is_string(old('phone')) ? old('phone') : '' }}" placeholder="Phone number" class="min-h-11 rounded-[0.5rem] border border-[#CBD2D9] bg-white px-4 text-sm text-[#1C2B33] outline-none transition focus:border-[#0064E0] focus:ring-4 focus:ring-[#0064E0]/10">
                <textarea name="message" required rows="5" placeholder="Your message" class="rounded-[0.5rem] border border-[#CBD2D9] bg-white px-4 py-3 text-sm text-[#1C2B33] outline-none transition focus:border-[#0064E0] focus:ring-4 focus:ring-[#0064E0]/10">{{ is_string(old('message')) ? old('message') : '' }}</textarea>
                <label class="flex items-start gap-3 rounded-[0.5rem] border border-[#CBD2D9] bg-white px-4 py-3">
                    <input type="checkbox" name="transactional_consent" value="1" {{ old('transactional_consent') ? 'checked' : '' }} required class="mt-1 h-4 w-4 rounded border-[#CBD2D9] text-[#0064E0] focus:ring-[#0064E0]">
                    <span class="text-sm leading-5 text-[#465A69]"><strong class="block text-[#1C2B33]">Send essential reply emails *</strong>Required so the team can respond to your enquiry.</span>
                </label>
                <label class="flex items-start gap-3 rounded-[0.5rem] border border-[#CBD2D9] bg-white px-4 py-3">
                    <input type="checkbox" name="marketing_consent" value="1" {{ old('marketing_consent') ? 'checked' : '' }} class="mt-1 h-4 w-4 rounded border-[#CBD2D9] text-[#0064E0] focus:ring-[#0064E0]">
                    <span class="text-sm leading-5 text-[#465A69]"><strong class="block text-[#1C2B33]">Send gym updates</strong>Optional offers, announcements, and training updates.</span>
                </label>
                <button type="submit" class="inline-flex min-h-11 w-fit items-center justify-center rounded-full bg-[#0064E0] px-8 text-sm font-bold uppercase tracking-[0.02em] text-white transition hover:scale-[1.03] hover:bg-[#0143B5]">Send message <span class="ml-3" aria-hidden="true">-&gt;</span></button>
            </form>
        </section>

        <section data-boutique-contact-why-banner class="grid overflow-hidden bg-[#050505] text-white lg:min-h-[15rem] lg:grid-cols-[36%_64%]">
            <div class="relative min-h-[13rem] lg:min-h-full">
                <img src="{{ $featureImage }}" alt="{{ $website['gym']['name'] }} training floor" loading="lazy" class="absolute inset-0 h-full w-full object-cover opacity-72">
                <div class="absolute inset-0 bg-gradient-to-r from-black/10 via-black/20 to-[#050505]/55"></div>
            </div>
            <div class="flex flex-col justify-center px-6 py-8 sm:px-10 lg:px-14">
                <p class="text-xs font-bold uppercase tracking-[0.06em] text-[#47A5FA]">Why flex</p>
                <h2 class="mt-3 text-3xl font-extrabold leading-tight tracking-[-0.03em]">A different kind of gym.</h2>
                <div class="mt-7 grid gap-5 md:grid-cols-4">
                    @foreach ($whyPoints as $point)
                        <div class="grid gap-3 border-white/18 md:min-h-[6.75rem] md:border-r md:pr-5 md:last:border-r-0">
                            <span class="inline-flex h-11 w-11 items-center justify-center rounded-full border border-[#0064E0] text-[#47A5FA]">
                                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 20 7v6c0 5-3.5 7.5-8 8-4.5-.5-8-3-8-8V7z"></path><path d="m9 12 2 2 4-5"></path></svg>
                            </span>
                            <h3 class="text-sm font-extrabold leading-5">{{ $point['title'] }}</h3>
                            <p class="text-xs font-medium leading-5 text-white/74">{{ $point['copy'] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="px-6 py-8 sm:px-10 lg:px-16">
            <div class="mx-auto flex max-w-[82rem] flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <h2 class="text-3xl font-extrabold tracking-[-0.025em] text-[#050505]">Membership is limited.</h2>
                    <p class="mt-3 max-w-[42rem] text-base leading-7 text-[#465A69]">We keep our membership intentionally low to maintain the quality of the space and experience.</p>
                </div>
                <a href="{{ $membershipsHref }}" class="inline-flex min-h-12 items-center justify-center rounded-full bg-[#0064E0] px-10 text-sm font-bold uppercase tracking-[0.02em] text-white shadow-[0_14px_30px_rgba(0,100,224,0.22)] transition hover:scale-[1.03] hover:bg-[#0143B5]">Apply for membership <span class="ml-3" aria-hidden="true">-&gt;</span></a>
            </div>
        </section>

    </div>
@endsection
