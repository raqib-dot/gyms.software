@extends('layouts.public')

@section('title', 'Acceptable Use Policy')

@section('seo')
    @php
        $localeResolver = app(\App\Services\LocaleResolver::class);
        $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
        $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
        $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
        $acceptableUseLocalizedUrl = route('acceptable-use.localized', ['locale' => $currentLocaleSegment]);
        $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
        $termsLocalizedUrl = route('terms.localized', ['locale' => $currentLocaleSegment]);
        $acceptableUseAlternateUrls = [];
        foreach ($localeResolver->supportedLocales() as $seoLocale) {
            $acceptableUseAlternateUrls[$localeResolver->toHreflang($seoLocale)] = route('acceptable-use.localized', [
                'locale' => $localeResolver->toUrlSegment($seoLocale),
            ]);
        }

        $acceptableUseSchema = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'name' => 'Acceptable Use Policy',
                'url' => $acceptableUseLocalizedUrl,
                'description' => 'Acceptable Use Policy for Gyms Software covering lawful use, platform abuse, email sending, transactional communications, and sender responsibilities.',
                'dateModified' => '2026-05-04',
                'inLanguage' => str_replace('_', '-', app()->getLocale()),
                'isPartOf' => [
                    '@type' => 'WebSite',
                    'name' => 'Gyms Software',
                    'url' => $homeLocalizedUrl,
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $homeLocalizedUrl],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Acceptable Use Policy', 'item' => $acceptableUseLocalizedUrl],
                ],
            ],
        ];
    @endphp

    <x-seo-meta
        title="Acceptable Use Policy | Gyms Software"
        description="Review Gyms Software acceptable use rules for lawful platform use, security, data protection, email sending, bounce handling, complaints, and opt-in communications."
        :keywords="['gym software acceptable use policy', 'gym software usage rules', 'email compliance policy', 'gym management platform email policy']"
        :url="$acceptableUseLocalizedUrl"
        type="article"
        :jsonLd="$acceptableUseSchema"
        :alternates="$acceptableUseAlternateUrls"
        :x-default="route('acceptable-use.localized', ['locale' => $fallbackLocaleSegment])"
    />
@endsection

@section('content')
<div class="mk-shell mk-legal-page min-h-screen" data-marketing-page="true">
    <section class="mk-section mk-legal-hero" data-reveal>
        <div class="mk-legal-container">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <h1 class="text-4xl sm:text-5xl font-extrabold tracking-tighter">Acceptable Use Policy</h1>
                <a href="{{ $homeLocalizedUrl }}" class="btn btn-secondary">Back to home</a>
            </div>

            <p class="mt-4 text-sm text-white/60">Last updated: May 4, 2026</p>

            <p class="mt-6 max-w-3xl text-lg text-white/75">
                This Acceptable Use Policy explains how customers, staff users, and integrated systems may use
                <strong>{{ config('app.name', 'Gyms Software') }}</strong>. It is part of our
                <a class="text-white underline decoration-white/40 underline-offset-4 hover:text-white" href="{{ $termsLocalizedUrl }}">Terms &amp; Conditions</a>.
            </p>
        </div>
    </section>

    <section class="mk-section mk-legal-body" data-reveal>
        <div class="mk-legal-container">
            <div class="mk-legal-copy">
                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">1) Lawful and responsible use</h2>
                    <p class="mt-2">
                        You must use the Service only for lawful gym, fitness, wellness, sports, or related business operations. You must not use the Service to
                        violate law, infringe intellectual property rights, harass people, facilitate fraud, or process data that you are not authorised to process.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">2) Security and platform integrity</h2>
                    <ul class="mt-2 list-disc pl-5 space-y-1">
                        <li>Do not attempt to bypass authentication, permissions, payment checks, rate limits, access controls, or audit logging.</li>
                        <li>Do not probe, scan, overload, attack, reverse engineer, or disrupt the Service or its infrastructure.</li>
                        <li>Do not upload malware, malicious scripts, credential-stealing content, or content intended to interfere with other users.</li>
                        <li>Keep staff accounts, API keys, kiosk secrets, email sending identities, and payment credentials secure.</li>
                    </ul>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">3) Data protection and member records</h2>
                    <p class="mt-2">
                        You are responsible for ensuring that member data, health notes, emergency contact details, access-control data, biometric identifiers,
                        and payment-related records are collected and used with a valid legal basis and appropriate notice to your members.
                    </p>
                    <p class="mt-2">
                        Do not use the Service to store unnecessary sensitive data, data obtained without permission, or data unrelated to your legitimate gym operations.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">4) Email and message sending</h2>
                    <p class="mt-2">
                        The Service may send transactional and operational emails, including account verification, password resets, staff invitations, membership confirmations,
                        payment notices, booking updates, support replies, and service notifications. If marketing or bulk messaging tools are enabled, you must use them only
                        where recipients have specifically requested or consented to receive those messages.
                    </p>
                    <ul class="mt-2 list-disc pl-5 space-y-1">
                        <li>Do not send unsolicited bulk email, purchased-list campaigns, scraped-list campaigns, cold outreach, phishing, deceptive messages, or spam.</li>
                        <li>Do not falsify sender identity, headers, reply-to addresses, business identity, or the purpose of a message.</li>
                        <li>Use verified domains and accurate sender details. Configure SPF, DKIM, DMARC, and unsubscribe handling where applicable.</li>
                        <li>Include clear opt-out instructions in non-transactional messages and honour unsubscribe, objection, and suppression requests promptly.</li>
                        <li>Do not send to addresses that have bounced, complained, unsubscribed, objected, or otherwise should be suppressed.</li>
                    </ul>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">5) Bounce, complaint, and suppression handling</h2>
                    <p class="mt-2">
                        You must maintain clean recipient data and respond quickly to delivery problems. Where Gyms Software receives bounce, complaint, unsubscribe,
                        or suppression signals, we may automatically suppress the recipient, pause sending, restrict messaging features, or require corrective action.
                    </p>
                    <ul class="mt-2 list-disc pl-5 space-y-1">
                        <li>Hard-bounced addresses must not be retried unless the recipient has confirmed that the address is valid.</li>
                        <li>Complaint recipients must be removed from future non-essential sending.</li>
                        <li>Excessive bounces, complaints, rejects, spam reports, or low-quality recipient lists may lead to account review or suspension.</li>
                    </ul>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">6) Email infrastructure requirements</h2>
                    <p class="mt-2">
                        Our email delivery may use third-party infrastructure and mailbox providers. Your use of email features must comply with applicable provider
                        rules relating to requested mail, bounce handling, complaints, sender reputation, abusive content, authentication, and suppression handling.
                    </p>
                    <p class="mt-2">
                        We may block, throttle, suspend, or terminate any sending activity that could harm deliverability, breach provider rules, or put our infrastructure
                        or other customers at risk.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">7) Payments, billing, and financial abuse</h2>
                    <p class="mt-2">
                        Do not use the Service to process fraudulent payments, misrepresent membership fees, evade chargeback obligations, or collect payments for unlawful,
                        unsafe, or misleading services. Payment-provider rules and card-network requirements may also apply.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">8) Enforcement</h2>
                    <p class="mt-2">
                        We may investigate suspected violations and may remove content, disable features, throttle usage, require remediation, suspend accounts,
                        terminate access, notify affected providers, or preserve and disclose information where required by law or necessary to protect the Service.
                    </p>
                </section>

                <section>
                    <h2 class="text-lg font-semibold text-neutral-900">9) Reporting abuse</h2>
                    <p class="mt-2">
                        To report abuse, suspicious sending, phishing, data misuse, or security concerns, contact us via
                        <a class="text-primary-600 hover:text-primary-700 font-medium" href="{{ $contactLocalizedUrl }}">the contact page</a>
                        or email <a class="text-primary-600 hover:text-primary-700 font-medium" href="mailto:support@gyms.software">support@gyms.software</a>.
                    </p>
                </section>
            </div>
        </div>
    </section>
</div>
@endsection
