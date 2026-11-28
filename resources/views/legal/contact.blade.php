@php
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $contactEmail = (string) config('services.enquiries.reply_to');
    $contactCopy = (array) __('contact-page.text');
    $contactText = fn (string $text) => $contactCopy[$text] ?? $text;

    $contactAlternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $contactAlternateUrls[$localeResolver->toHreflang($seoLocale)] = route('contact.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $contactKeywords = array_map($contactText, [
        'contact gym software support',
        'gym management software help',
        'fitness software sales contact',
        'gym software deployment support',
        'kiosk and fingerprint setup support',
    ]);

    $contactSchema = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'ContactPage',
            'name' => $contactText('Contact Gyms Software'),
            'url' => $contactLocalizedUrl,
            'description' => $contactText('Contact Gyms Software about pricing, product support, partnerships and general enquiries.'),
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'mainEntity' => [
                '@type' => 'Organization',
                'name' => 'Gyms Software',
                'email' => $contactEmail,
                'url' => $homeLocalizedUrl,
                'address' => [
                    '@type' => 'PostalAddress',
                    'addressLocality' => 'London',
                    'addressCountry' => 'GB',
                ],
                'contactPoint' => [[
                    '@type' => 'ContactPoint',
                    'contactType' => 'sales',
                    'email' => $contactEmail,
                    'url' => $contactLocalizedUrl,
                    'availableLanguage' => array_values(array_map(
                        fn ($supported) => $localeResolver->toHreflang($supported),
                        $localeResolver->supportedLocales(),
                    )),
                ]],
            ],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $contactText('Home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $contactText('Contact'), 'item' => $contactLocalizedUrl],
            ],
        ],
    ];

    $contactIslandPayload = array_merge($contactPayload ?? [], [
        'homeUrl' => $homeLocalizedUrl,
    ]);
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <x-seo-meta
        :title="$contactText('Contact Sales & Support | Gyms Software')"
        :description="$contactText('Talk to the team behind gyms.software. Ask about pricing, get product support, discuss a partnership, or send a general enquiry. We reply within one business day.')"
        :keywords="$contactKeywords"
        image="images/og/contact.jpg"
        image-alt="An envelope, conversation bubbles and a calendar representing contact and demos"
        :url="$contactLocalizedUrl"
        type="website"
        :jsonLd="$contactSchema"
        :alternates="$contactAlternateUrls"
        :x-default="route('contact.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @vite(['resources/css/app.css', 'resources/css/contact-page.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    @if(data_get($contactPayload, 'turnstile.enabled'))
        {{-- Explicit render: the widget belongs to a React tree that does not
             exist yet when this script runs, so auto-render would find nothing. --}}
        <script @cspNonce src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>
    @endif
</head>
<body class="gs-page mk-shell antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page" id="main-content">
        <div id="contact-page-root" data-contact-page-entry="resources/js/contact-page/index.jsx"></div>

        <script @cspNonce type="application/json" id="contact-page-props">
            @json($contactIslandPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
        </script>

        {{-- Without JavaScript the page still says what it is and the form still
             works: this posts to exactly the same route the island does. --}}
        <noscript>
            <section class="mk-section">
                <div class="mk-container cp-noscript">
                    <span class="mk-eyebrow">{{ $contactText('Contact us') }}</span>
                    <h1 class="mk-h1">{{ $contactText('We’re here') }} <span class="mk-gradient">{{ $contactText('to help.') }}</span></h1>
                    <p class="mk-lede">
                        {{ $contactText('Have a question, need support, or want to discuss how gyms.software fits your gym? Our team is ready to help.') }}
                    </p>

                    @if($errors->any())
                        <ul class="cp-noscript-errors">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @endif

                    @if(session('success'))
                        <p class="cp-noscript-success">{{ session('success') }}</p>
                    @endif
                    @if(session('error'))
                        <p class="cp-noscript-errors" role="alert">{{ session('error') }}</p>
                    @endif

                    <form method="POST" action="{{ route('contact.submit.localized', ['locale' => $currentLocaleSegment]) }}" class="cp-noscript-form">
                        @csrf
                        <input type="hidden" name="submission_token" value="{{ $contactSubmitToken ?? '' }}">

                        <label for="ns_first_name">{{ $contactText('First name') }}</label>
                        <input id="ns_first_name" type="text" name="first_name" value="{{ old('first_name') }}" required maxlength="60">

                        <label for="ns_last_name">{{ $contactText('Last name') }}</label>
                        <input id="ns_last_name" type="text" name="last_name" value="{{ old('last_name') }}" required maxlength="60">

                        <label for="ns_email">{{ $contactText('Email address') }}</label>
                        <input id="ns_email" type="email" name="email" value="{{ old('email') }}" required maxlength="255">

                        <label for="ns_topic">{{ $contactText('Subject') }}</label>
                        <select id="ns_topic" name="topic" required>
                            @foreach(data_get($contactPayload, 'topics', []) as $topic)
                                <option value="{{ $topic['value'] }}" @selected(old('topic') === $topic['value'])>{{ $topic['label'] }}</option>
                            @endforeach
                        </select>

                        <label for="ns_message">{{ $contactText('Message') }}</label>
                        <textarea id="ns_message" name="message" rows="5" maxlength="{{ data_get($contactPayload, 'messageMaxLength', 1000) }}">{{ old('message') }}</textarea>

                        <button type="submit" class="mk-btn mk-btn-primary">{{ $contactText('Send message') }}</button>
                    </form>

                    @if($contactEmail !== '')
                        <p class="mk-lede">
                            @php($emailParts = explode(':email', $contactText('Prefer email? Write to :email.'), 2))
                            {{ $emailParts[0] }}<a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a>{{ $emailParts[1] ?? '' }}
                            {{ $contactText('We are a UK-based team and reply within one business day.') }}
                        </p>
                    @endif
                </div>
            </section>
        </noscript>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
