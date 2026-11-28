@php
    $homeCopy = __('home-page.text');
    $homeText = static function (string $text, array $replacements = []) use ($homeCopy): string {
        $translated = is_array($homeCopy) ? ($homeCopy[$text] ?? $text) : $text;
        $tokens = [];
        foreach ($replacements as $key => $value) {
            $tokens[':'.$key] = (string) $value;
        }

        return strtr($translated, $tokens);
    };
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register');
    $solutionsLocalizedUrl = route('solutions.localized', ['locale' => $currentLocaleSegment]);
    $featuresLocalizedUrl = route('features.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment]);
    $customersLocalizedUrl = route('customers.localized', ['locale' => $currentLocaleSegment]);
    $resourcesLocalizedUrl = route('resources.localized', ['locale' => $currentLocaleSegment]);
    $homeAlternateUrls = [];

    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $homeAlternateUrls[$localeResolver->toHreflang($seoLocale)] = route('home.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $homeKeywords = array_map($homeText, [
        'gym management software',
        'gym operating system',
        'gym billing software',
        'gym check-in system',
        'gym kiosk software',
        'gym membership management',
        'multi location gym software',
    ]);

    $homePricingPackages = collect($publicMarketingPackages ?? [])
        ->filter(static fn ($package): bool => $package instanceof \App\Models\GymPackage)
        ->filter(static function (\App\Models\GymPackage $package): bool {
            return (bool) $package->is_active
                && (bool) $package->is_public
                && strtolower(trim((string) $package->code)) !== 'trial';
        })
        ->sortBy(static function (\App\Models\GymPackage $package): string {
            return str_pad((string) ((int) ($package->display_order ?? 0)), 5, '0', STR_PAD_LEFT)
                .'-'.strtolower((string) ($package->name ?? $package->code));
        })
        ->values();

    // Prices read in the visitor's platform currency (resolved by the view composer).
    $pricingCurrency = \App\Support\Billing\PlatformCurrency::normalize($pricingCurrency ?? null);

    // Search engines show this price range, so it is read from the plans on
    // the page in the currency it is labelled with. A fixed dollar range
    // under the visitor's currency code told Google a British gym pays
    // GBP 68 for a £50 plan. A plan with no price in that currency is left
    // out rather than counted in another currency.
    $homeOfferPrices = $homePricingPackages
        ->map(static fn (\App\Models\GymPackage $package): array => $package->priceFor($pricingCurrency))
        ->filter(static fn (array $pricing): bool => $pricing['currency'] === $pricingCurrency && (float) $pricing['price'] > 0)
        ->map(static fn (array $pricing): float => (float) $pricing['price'])
        ->values();
    $formatOfferPrice = static fn (float $amount): string => abs($amount - round($amount)) < 0.005
        ? number_format($amount, 0, '.', '')
        : number_format($amount, 2, '.', '');
    $homeOffers = $homeOfferPrices->isEmpty() ? null : [
        '@type' => 'AggregateOffer',
        'priceCurrency' => $pricingCurrency,
        'lowPrice' => $formatOfferPrice((float) $homeOfferPrices->min()),
        'highPrice' => $formatOfferPrice((float) $homeOfferPrices->max()),
        'offerCount' => $homeOfferPrices->count(),
        'url' => $pricingLocalizedUrl,
    ];

    $homeJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => 'Gyms Software',
            'alternateName' => 'gyms.software',
            'url' => $homeLocalizedUrl,
            'logo' => asset('images/logo-black.png'),
            'description' => __('public-seo.home.description'),
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'sales',
                'email' => 'web@gyms.software',
                'url' => $contactLocalizedUrl,
                'availableLanguage' => array_map(
                    static fn (string $locale): string => app(\App\Services\LocaleResolver::class)->toHreflang($locale),
                    app(\App\Services\LocaleResolver::class)->supportedLocales()
                ),
            ]],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => 'Gyms Software',
            'url' => $homeLocalizedUrl,
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'SoftwareApplication',
            'name' => 'Gyms Software',
            'applicationCategory' => 'BusinessApplication',
            'operatingSystem' => 'Web',
            'url' => $homeLocalizedUrl,
            'description' => __('public-seo.home.description'),
            // No plans in the catalogue means no price range to publish.
            ...($homeOffers !== null ? ['offers' => $homeOffers] : []),
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => $homeText('Home'),
                    'item' => $homeLocalizedUrl,
                ],
            ],
        ],
    ];

    $ownerImage = asset('assets/images/trainers/personal-trainer-coaching-04.jpg');
    $homeHeroTitle = $homeText('Run a more professional gym.');
    $homeHeroHighlight = $homeText('Starting today.');

    $formatHomePriceAmount = static function (float $amount): string {
        return abs($amount - round($amount)) < 0.005
            ? number_format($amount, 0)
            : number_format($amount, 2);
    };

    $formatHomePackagePrice = static function (\App\Models\GymPackage $package) use ($pricingCurrency, $formatHomePriceAmount): array {
        $pricing = $package->priceFor($pricingCurrency);
        $symbol = \App\Support\Billing\PlatformCurrency::symbol($pricing['currency']);
        $price = $formatHomePriceAmount((float) $pricing['price']);

        return [$symbol, $price];
    };

    $formatHomePackageLimit = static function (?int $value, string $label) use ($homeText): string {
        $templates = [
            'members' => ['Unlimited members', ':count members'],
            'gyms' => ['Unlimited gyms', ':count gyms'],
            'classes' => ['Unlimited classes', ':count classes'],
        ];

        return $homeText($templates[$label][$value === null ? 0 : 1], ['count' => number_format($value ?? 0)]);
    };
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <x-seo-meta
        :title="__('public-seo.home.title')"
        :description="__('public-seo.home.description')"
        :keywords="$homeKeywords"
        image="images/og/home.jpg"
        :imageAlt="$homeText('Gyms Software — turnstile access control with photo verification, plus billing, classes, marketing and a branded member app')"
        :url="$homeLocalizedUrl"
        type="website"
        :jsonLd="$homeJsonLd"
        :alternates="$homeAlternateUrls"
        :x-default="route('home.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />

    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/js/marketing-home/index.jsx'])

    @include('marketing.partials.page-styles')
    @include('marketing.partials.home-page-styles')
</head>
<body class="gs-page mk-shell bg-black text-white antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <div id="marketing-home-root">
        @include('marketing.partials.home-fallback')
    </div>
    @include('marketing.partials.home-react-props')
</body>
</html>
