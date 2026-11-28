@extends('layouts.public')

@section('title', 'Privacy Policy')

@section('seo')
    @php
        $localeResolver = app(\App\Services\LocaleResolver::class);
        $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
        $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
        $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
        $privacyLocalizedUrl = route('privacy.localized', ['locale' => $currentLocaleSegment]);
        $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
        $privacyAlternateUrls = [];
        foreach ($localeResolver->supportedLocales() as $seoLocale) {
            $privacyAlternateUrls[$localeResolver->toHreflang($seoLocale)] = route('privacy.localized', [
                'locale' => $localeResolver->toUrlSegment($seoLocale),
            ]);
        }

        $privacyKeywords = [
            'gym software privacy policy',
            'fitness app data protection',
            'gym member data privacy',
            'biometric data policy gym',
            'gym management gdpr policy',
            'gym software data protection policy',
        ];

        $privacySchema = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'name' => 'Privacy Policy',
                'url' => $privacyLocalizedUrl,
                'description' => 'Privacy policy for Gyms Software covering data collection, processing, retention, and biometric access workflows.',
                'dateModified' => '2026-02-07',
                'inLanguage' => str_replace('_', '-', app()->getLocale()),
                'isPartOf' => [
                    '@type' => 'WebSite',
                    'name' => 'Gyms Software',
                    'url' => $homeLocalizedUrl,
                ],
                'about' => [
                    '@type' => 'Thing',
                    'name' => 'Data privacy and protection for gym management software',
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $homeLocalizedUrl],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Privacy Policy', 'item' => $privacyLocalizedUrl],
                ],
            ],
        ];
    @endphp

    <x-seo-meta
        title="Privacy Policy & Data Protection | Gyms Software"
        description="Read how Gyms Software handles personal, account, and biometric data for gym operators and members, including retention and privacy rights information."
        :keywords="$privacyKeywords"
        image="images/og/privacy.jpg"
        image-alt="A privacy document, keyhole shield and database symbol"
        :url="$privacyLocalizedUrl"
        type="article"
        :jsonLd="$privacySchema"
        :alternates="$privacyAlternateUrls"
        :x-default="route('privacy.localized', ['locale' => $fallbackLocaleSegment])"
    />
@endsection

@section('content')
<div class="mk-shell mk-legal-page min-h-screen" data-marketing-page="true">
    <section class="mk-section mk-legal-hero" data-reveal>
        <div class="mk-legal-container">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <h1 class="text-4xl sm:text-5xl font-extrabold tracking-tighter">Privacy Policy</h1>
                <a href="{{ $homeLocalizedUrl }}" class="btn btn-secondary">Back to home</a>
            </div>

            <p class="mt-4 text-sm text-white/60">Last updated: February 7, 2026</p>

            <p class="mt-6 max-w-3xl text-lg text-white/75">
                This Privacy Policy explains how <strong>{{ config('app.name', 'Gyms Software') }}</strong> processes personal data when you visit our website
                or use our gym management platform.
            </p>
        </div>
    </section>

    <section class="mk-section mk-legal-body" data-reveal>
        <div class="mk-legal-container">
        <div class="mk-legal-copy">
            <section>
                <h2 class="text-lg font-semibold text-neutral-900">1) Roles: customers vs members</h2>
                <p class="mt-2">
                    If you’re a <strong>gym/customer</strong> using the platform, you typically act as the <strong>data controller</strong> for your members’ data
                    and we act as a <strong>data processor</strong> processing that data on your instructions.
                    If you are a <strong>gym member</strong>, please contact your gym directly for requests about your membership data.
                </p>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">2) Data we collect</h2>
                <ul class="mt-2 list-disc pl-5 space-y-1">
                    <li><strong>Account & profile data:</strong> name, email, role/permissions, login and security events.</li>
                    <li><strong>Member management data:</strong> membership status, visit history, bookings, notes, and audit logs (as configured by the gym).</li>
                    <li><strong>Payments & billing:</strong> transaction metadata, invoices, and payment status (payment details are handled by payment providers where applicable).</li>
                    <li><strong>Biometric access (optional):</strong> fingerprint enrollment templates/identifiers used for check-in/access control (where enabled by the gym).</li>
                    <li><strong>Device/usage data:</strong> IP address, browser/device information, and activity logs for security and reliability.</li>
                </ul>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">3) How we use data</h2>
                <ul class="mt-2 list-disc pl-5 space-y-1">
                    <li>Provide and operate the platform (memberships, bookings, billing, reporting, and kiosk workflows).</li>
                    <li>Secure accounts, prevent abuse, and investigate incidents.</li>
                    <li>Provide customer support and respond to requests.</li>
                    <li>Improve performance and reliability of the service.</li>
                </ul>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">4) Legal bases (where applicable)</h2>
                <p class="mt-2">
                    Depending on the context, we process personal data based on <strong>contract</strong> (to provide the service), <strong>legitimate interests</strong>
                    (security and service improvement), and/or <strong>consent</strong> (for optional communications).
                    Gyms are responsible for establishing their own legal basis for member-facing processing.
                </p>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">5) Biometric data</h2>
                <p class="mt-2">
                    If enabled, biometric check-in uses fingerprint data for identification/access. We aim to store only what’s necessary for matching
                    (for example, a template/identifier rather than a raw fingerprint image).
                    Biometric processing may be subject to additional requirements under applicable law; gyms should enable this feature only where they have an appropriate
                    legal basis and have provided suitable member notices.
                </p>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">6) Sharing and subprocessors</h2>
                <p class="mt-2">
                    We share personal data with service providers who help us operate the platform (for example: hosting, email delivery, payment processors).
                    We do not sell personal data.
                </p>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">7) Retention</h2>
                <p class="mt-2">
                    We retain personal data for as long as needed to provide the service, meet legal/financial obligations, resolve disputes, and enforce agreements.
                    Retention periods may vary by data type and customer configuration.
                </p>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">8) Your choices and rights</h2>
                <p class="mt-2">
                    Depending on your location, you may have rights to access, correct, delete, or restrict processing of your data, and to object or request portability.
                    If you’re a gym member, your request may need to be handled by your gym as the controller.
                </p>
            </section>

            <section>
                <h2 class="text-lg font-semibold text-neutral-900">9) Contact</h2>
                <p class="mt-2">
                    Questions about this policy? Contact us via <a class="text-primary-600 hover:text-primary-700 font-medium" href="{{ $contactLocalizedUrl }}">the contact page</a>
                    or email <a class="text-primary-600 hover:text-primary-700 font-medium" href="mailto:support@gyms.software">support@gyms.software</a>.
                </p>
            </section>
        </div>
        </div>
    </section>
</div>
@endsection
