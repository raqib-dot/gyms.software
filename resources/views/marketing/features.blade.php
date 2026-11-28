@php
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register');

    // The 14-day trial commitment payment, priced per currency the same way
    // checkout charges it, so this page and the pricing page never disagree.
    $trialCommitmentLabel = \App\Support\Billing\OnboardingCommitmentFee::label($pricingCurrency ?? null);
    $signupAvailability = app(\App\Services\SignupAvailabilityService::class);

    $canonicalUrl = route('features.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('features.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    // A part-translated file gets no English fallback from Laravel, so fill its gaps here.
    $copy = array_replace_recursive((array) trans('features-index', [], 'en'), (array) __('features-index'));
    $keywords = $copy['meta']['keywords'];
    $featureCategories = array_map(static function (array $category) use ($currentLocaleSegment, $contactLocalizedUrl, $copy): array {
        $category['href'] = isset($category['route'])
            ? route('features.'.$category['route'].'.localized', ['locale' => $currentLocaleSegment])
            : $contactLocalizedUrl;
        $category['linkLabel'] = isset($category['route']) ? $copy['exploreLabel'] : $copy['contactLabel'];

        return $category;
    }, $copy['categories']);

    $featuresJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $copy['meta']['schemaTitle'],
            'url' => $canonicalUrl,
            'description' => $copy['meta']['schemaDescription'],
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'mainEntity' => [
                '@type' => 'ItemList',
                'itemListElement' => array_values(array_map(static function (array $category, int $index): array {
                    return [
                        '@type' => 'ListItem',
                        'position' => $index + 1,
                        'name' => (string) ($category['title'] ?? ''),
                        'description' => (string) ($category['description'] ?? ''),
                    ];
                }, $featureCategories, array_keys($featureCategories))),
            ],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $copy['meta']['home'], 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $copy['eyebrow'], 'item' => $canonicalUrl],
            ],
        ],
    ];
    $activeNav = 'platform';
    $marketingFeaturePage = true;
    $marketingDefaultTheme = 'light';
    $featuresPayload = [
        'copy' => array_diff_key($copy, ['categories' => true, 'meta' => true]),
        'categories' => $featureCategories,
        'trialPrice' => $trialCommitmentLabel,
        'pricingUrl' => $pricingLocalizedUrl,
        'signup' => [
            'open' => $signupAvailability->isOpen(),
            'closedMessage' => $signupAvailability->closedMessage(),
            'url' => $signupUrl,
        ],
    ];
@endphp

@extends('layouts.public')

@section('seo')
    <x-seo-meta
        :title="$copy['meta']['title']"
        :description="$copy['meta']['description']"
        :keywords="$keywords"
        image="images/og/features.jpg"
        :image-alt="$copy['meta']['imageAlt']"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$featuresJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('features.localized', ['locale' => $fallbackLocaleSegment])"
    />
@endsection

@push('head')
    @viteReactRefresh
    @vite('resources/js/marketing-features-index/index.jsx')
@endpush

@section('content')
    <div id="marketing-features-index-root" hidden></div>
    <div id="marketing-features-index-fallback">
        @include('marketing.partials.features-index-fallback')
    </div>
    <script id="marketing-features-index-props" type="application/json" @cspNonce>{!! json_encode($featuresPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@endsection
