@extends('layouts.public')

@section('title', 'Terms & Conditions')

@section('seo')
    @php
        $localeResolver = app(\App\Services\LocaleResolver::class);
        $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
        $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
        $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
        $termsLocalizedUrl = route('terms.localized', ['locale' => $currentLocaleSegment]);
        $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
        $acceptableUseLocalizedUrl = route('acceptable-use.localized', ['locale' => $currentLocaleSegment]);
        $termsAlternateUrls = [];
        foreach ($localeResolver->supportedLocales() as $seoLocale) {
            $termsAlternateUrls[$localeResolver->toHreflang($seoLocale)] = route('terms.localized', [
                'locale' => $localeResolver->toUrlSegment($seoLocale),
            ]);
        }

        $termsKeywords = [
            'gym software terms and conditions',
            'fitness software terms of service',
            'gym software service agreement',
            'gym management platform agreement',
            'email compliance terms',
            'fitness app user terms',
        ];

        $termsSchema = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'name' => 'Terms & Conditions',
                'url' => $termsLocalizedUrl,
                'description' => 'Terms and conditions for using Gyms Software, including account security, acceptable use, billing, email sending, communication rules, and liability terms.',
                'dateModified' => '2026-05-04',
                'inLanguage' => str_replace('_', '-', app()->getLocale()),
                'isPartOf' => [
                    '@type' => 'WebSite',
                    'name' => 'Gyms Software',
                    'url' => $homeLocalizedUrl,
                ],
                'about' => [
                    '@type' => 'Thing',
                    'name' => 'Legal terms for gym management software usage',
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $homeLocalizedUrl],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Terms & Conditions', 'item' => $termsLocalizedUrl],
                ],
            ],
        ];
    @endphp

    <x-seo-meta
        title="Terms & Conditions | Gyms Software"
        description="Review Gyms Software terms covering account use, customer responsibilities, billing, email sending, acceptable use, service availability, and legal limitations."
        :keywords="$termsKeywords"
        image="images/og/terms.jpg"
        image-alt="A service agreement document with a blue pen and checkmark"
        :url="$termsLocalizedUrl"
        type="article"
        :jsonLd="$termsSchema"
        :alternates="$termsAlternateUrls"
        :x-default="route('terms.localized', ['locale' => $fallbackLocaleSegment])"
    />
@endsection

@section('content')
<div class="mk-shell mk-legal-page min-h-screen" data-marketing-page="true">
    <section class="mk-section mk-legal-hero" data-reveal>
        <div class="mk-legal-container">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <h1 class="text-4xl sm:text-5xl font-extrabold tracking-tighter">Terms &amp; Conditions</h1>
                <a href="{{ $homeLocalizedUrl }}" class="btn btn-secondary">Back to home</a>
            </div>

            <p class="mt-4 text-sm text-white/60">Last updated: May 4, 2026</p>

            <p class="mt-6 max-w-3xl text-lg text-white/75">
                These Terms &amp; Conditions govern your use of <strong>{{ config('app.name', 'Gyms Software') }}</strong> (the "Service").
                By creating an account or using the Service on behalf of a business, you agree to these terms.
            </p>
        </div>
    </section>

    <section class="mk-section mk-legal-body" data-reveal>
        <div class="mk-legal-container">
            <div class="mk-legal-copy">
                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">1) Who can use the Service</h2>
                    <p class="mt-2">
                        The Service is intended for businesses operating gyms, fitness facilities, sports facilities, wellness studios, and related organisations.
                        You represent that you have authority to bind the business you work for.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">2) Accounts and security</h2>
                    <ul class="mt-2 list-disc pl-5 space-y-1">
                        <li>You are responsible for maintaining the confidentiality of staff credentials and configuring roles and permissions appropriately.</li>
                        <li>You must promptly notify us of suspected unauthorised access.</li>
                        <li>You must not share login credentials, kiosk secrets, API keys, or payment-provider credentials with unauthorised people.</li>
                    </ul>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">3) Acceptable use</h2>
                    <ul class="mt-2 list-disc pl-5 space-y-1">
                        <li>Do not use the Service to break the law, infringe rights, harass people, facilitate fraud, or distribute malware.</li>
                        <li>Do not attempt to access data that is not yours or bypass security controls.</li>
                        <li>Do not interfere with the normal operation of the Service, including excessive automated requests or abusive integrations.</li>
                    </ul>
                    <p class="mt-2">
                        Your use of the Service is also governed by our
                        <a class="text-primary-600 hover:text-primary-700 font-medium" href="{{ $acceptableUseLocalizedUrl }}">Acceptable Use Policy</a>.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">4) Customer data</h2>
                    <p class="mt-2">
                        You retain ownership of the data you upload to the Service. You are responsible for ensuring you have the right to collect and use member data,
                        including member contact details, attendance data, payment records, emergency contact information, and any biometric or access-control data you enable.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">5) Email, messaging, and sender responsibilities</h2>
                    <p class="mt-2">
                        The Service may send transactional and operational emails such as verification messages, password resets, staff invitations, membership confirmations,
                        payment notices, booking updates, support replies, and service notifications. If you use marketing, campaign, or bulk messaging features, you must send
                        only to recipients who have specifically requested or consented to receive those messages.
                    </p>
                    <ul class="mt-2 list-disc pl-5 space-y-1">
                        <li>You must not send spam, phishing, deceptive mail, cold outreach, purchased-list campaigns, scraped-list campaigns, or unsolicited bulk email.</li>
                        <li>You are responsible for maintaining accurate recipient records, consent records, unsubscribe records, and suppression lists.</li>
                        <li>You must promptly honour unsubscribes, objections, complaints, bounced addresses, and suppression requests.</li>
                        <li>We may pause, throttle, block, or terminate email sending that creates excessive bounces, complaints, rejects, spam reports, or provider risk.</li>
                    </ul>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">6) Infrastructure providers</h2>
                    <p class="mt-2">
                        Our Service may use payment providers, communications providers, mailbox providers, hosting providers, analytics services, and other subprocessors.
                        You agree not to use the Service in any way that would cause us, our customers, or our providers to violate applicable provider terms, including
                        rules relating to requested mail, sender reputation, bounce handling, complaint handling, and abusive content.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">7) Payments and third-party services</h2>
                    <p class="mt-2">
                        Fees are billed as described in your plan, order form, or package selection. Payment processing, bank collection, card processing, SMS, email,
                        hosting, analytics, and related services may be provided by third parties under their own terms.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">8) Availability and changes</h2>
                    <p class="mt-2">
                        We aim to keep the Service available and secure, but we do not guarantee uninterrupted availability. We may update the Service from time to time,
                        including adding, changing, or removing features.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">9) Suspension and termination</h2>
                    <p class="mt-2">
                        You may stop using the Service at any time. We may suspend, restrict, or terminate access if you materially breach these terms, if required by law,
                        or if needed to protect the Service, other customers, email deliverability, payment providers, infrastructure providers, or our reputation.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">10) Disclaimers and limitation of liability</h2>
                    <p class="mt-2">
                        The Service is provided on an "as is" basis to the extent permitted by law. To the maximum extent permitted, we exclude liability for indirect,
                        incidental, special, consequential, or punitive damages.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">11) Contact</h2>
                    <p class="mt-2">
                        Questions about these terms? Contact us via
                        <a class="text-primary-600 hover:text-primary-700 font-medium" href="{{ $contactLocalizedUrl }}">the contact page</a>
                        or email <a class="text-primary-600 hover:text-primary-700 font-medium" href="mailto:support@gyms.software">support@gyms.software</a>.
                    </p>
                </section>
            </div>
        </div>
    </section>
</div>
@endsection
