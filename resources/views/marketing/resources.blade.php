@php
    $resourceCopy = __('resources-page.text');
    $resourceText = static function (string $text, array $replace = []) use ($resourceCopy): string {
        $translated = is_array($resourceCopy) ? ($resourceCopy[$text] ?? $text) : $text;
        return strtr($translated, array_combine(array_map(static fn ($key) => ':'.$key, array_keys($replace)), array_values($replace)));
    };

    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment, 'currency' => 'USD']);
    $helpCenterLocalizedUrl = route('resources.help-center.localized', ['locale' => $currentLocaleSegment]);
    $blogLocalizedUrl = route('resources.blog.localized', ['locale' => $currentLocaleSegment]);
    $customersLocalizedUrl = route('customers.localized', ['locale' => $currentLocaleSegment]);
    $aboutLocalizedUrl = route('resources.about.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register', ['currency' => 'USD']);

    $canonicalUrl = route('resources.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        $resourceText('gym software help center'),
        $resourceText('gym industry blog'),
        $resourceText('UK fitness market data'),
        $resourceText('gym customer stories'),
        $resourceText('gym software pricing'),
        $resourceText('about gym software'),
    ];

    $featured = [
        'tag' => $resourceText('Live walkthrough'),
        'time' => $resourceText('30 minutes'),
        'title' => $resourceText('See how Gyms Software could work for your gym.'),
        'body' => $resourceText('Book a 30-minute online walkthrough with our team. Tell us how your gym works, and we will show you the relevant features, explain the setup process and answer your questions.'),
        'cta' => $resourceText('Book a walkthrough'),
        'href' => $contactLocalizedUrl,
    ];

    $actions = [
        [
            'slug' => 'help-center',
            'eyebrow' => $resourceText('Get answers'),
            'icon' => 'settings',
            'title' => $resourceText('Help with everyday tasks'),
            'body' => $resourceText('Find answers to common questions about getting started, billing, access control, classes and member accounts.'),
            'cta' => $resourceText('Visit the Help Center'),
            'href' => $helpCenterLocalizedUrl,
        ],
        [
            'slug' => 'blog',
            'eyebrow' => $resourceText('Industry data'),
            'icon' => 'chart-line',
            'title' => $resourceText('The Gym Owner\'s Briefing'),
            'body' => $resourceText('Read clear summaries of fitness industry reports, with practical context for membership pricing, retention and growth.'),
            'cta' => $resourceText('Read the Briefing'),
            'href' => $blogLocalizedUrl,
        ],
        [
            'slug' => 'customer-stories',
            'eyebrow' => $resourceText('See it working'),
            'icon' => 'users',
            'title' => $resourceText('Customer stories'),
            'body' => $resourceText('Explore how gyms and studios use the platform to manage memberships, payments, classes and entry.'),
            'cta' => $resourceText('Read customer stories'),
            'href' => $customersLocalizedUrl,
        ],
        [
            'slug' => 'faqs',
            'eyebrow' => $resourceText('Quick answers'),
            'icon' => 'target',
            'title' => $resourceText('Frequently asked questions'),
            'body' => $resourceText('Check how the $13.99 USD trial works, what plans include and what to expect when you get started.'),
            'cta' => $resourceText('See FAQs'),
            'href' => $pricingLocalizedUrl.'#faq',
        ],
        [
            'slug' => 'downloads',
            'eyebrow' => $resourceText('Android kiosk apps'),
            'icon' => 'settings',
            'title' => $resourceText('Kiosk app downloads'),
            'body' => $resourceText('Download the Android app for your check-in, check-out, registration, classes or point-of-sale kiosk.'),
            'cta' => $resourceText('View downloads'),
            'href' => route('resources.downloads.localized', ['locale' => $currentLocaleSegment]),
        ],
        [
            'slug' => 'about',
            'eyebrow' => $resourceText('The company'),
            'icon' => 'building',
            'title' => $resourceText('About Gyms Software'),
            'body' => $resourceText('Learn what Gyms Software does and how we approach pricing, support and day-to-day gym management.'),
            'cta' => $resourceText('About us'),
            'href' => $aboutLocalizedUrl,
        ],
        [
            'slug' => 'pricing',
            'eyebrow' => $resourceText('See the pricing'),
            'icon' => 'credit-card',
            'title' => $resourceText('Compare plans and add-ons'),
            'body' => $resourceText('Monthly plans are Basic at $68 USD, Scale at $337 USD and Pro at $567 USD. Compare features, limits and optional add-ons.'),
            'cta' => $resourceText('See pricing'),
            'href' => $pricingLocalizedUrl,
        ],
    ];

    $resourceImages = [
        asset('assets/images/trainers/personal-trainer-coaching-02.webp'),
        asset('assets/images/hero/luxury-gym-interior-03.webp'),
        asset('assets/images/classes/hiit-class-intense-02.webp'),
        asset('assets/images/equipment/premium-gym-equipment-04.webp'),
    ];

    $resourcesJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $resourceText('Gyms Software resources'),
            'url' => $canonicalUrl,
            'description' => $resourceText('Find help with Gyms Software, read fitness industry articles, explore customer stories and compare plans.'),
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
                ['@type' => 'ListItem', 'position' => 1, 'name' => $resourceText('Home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $resourceText('Resources'), 'item' => $canonicalUrl],
            ],
        ],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <x-seo-meta
        :title="$resourceText('Resources, help and industry insights | Gyms Software')"
        :description="$resourceText('Find help with Gyms Software, read fitness industry articles, explore customer stories and compare plans.')"
        :keywords="$keywords"
        image="images/og/resources.jpg"
        :image-alt="$resourceText('An open guidebook with a compass and cards representing gym resources and insights')"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$resourcesJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @include('marketing.partials.resource-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <style>
        .res-hero {
            background:
                radial-gradient(900px 500px at 0% -10%, rgba(16,185,129,0.32), transparent 60%),
                radial-gradient(900px 500px at 100% 100%, rgba(37,99,235,0.4), transparent 65%),
                linear-gradient(135deg, #020617 0%, #0b1120 60%, #0f172a 100%);
        }

        .res-tag {
            display: inline-flex;
            padding: 0.4rem 0.8rem;
            border-radius: 999px;
            font-size: 0.65rem;
            font-weight: 800;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .res-tag-dark {
            background: rgba(167, 243, 208, 0.16);
            color: #bbf7d0;
            border: 1px solid rgba(187, 247, 208, 0.3);
        }

        .res-tag-light {
            background: rgba(16, 185, 129, 0.1);
            color: #047857;
        }

        .res-tag-blue {
            background: rgba(37, 99, 235, 0.1);
            color: #1d4ed8;
        }

        .res-section-nav {
            position: sticky;
            top: 5.5rem;
            z-index: 20;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: saturate(180%) blur(12px);
            border-bottom: 1px solid rgba(15, 23, 42, 0.08);
        }

        .res-section-nav-link {
            display: inline-flex;
            align-items: center;
            padding: 0.85rem 0.25rem;
            font-size: 0.85rem;
            font-weight: 700;
            color: #475569;
            border-bottom: 2px solid transparent;
            transition: color 0.2s ease, border-color 0.2s ease;
        }

        .res-section-nav-link:hover {
            color: #1d4ed8;
            border-bottom-color: #2563eb;
        }

        .res-card {
            position: relative;
            display: flex;
            flex-direction: column;
            border: 1px solid rgba(15, 23, 42, 0.08);
            background: #ffffff;
            border-radius: 1.25rem;
            padding: 1.75rem;
            transition: border-color 0.25s ease, transform 0.25s ease, box-shadow 0.25s ease;
        }

        .res-card:hover {
            border-color: rgba(16, 185, 129, 0.4);
            transform: translateY(-4px);
            box-shadow: 0 24px 60px -32px rgba(16, 185, 129, 0.4);
        }

        .res-card-time {
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            color: #94a3b8;
            text-transform: uppercase;
        }

        .res-section {
            scroll-margin-top: 8rem;
        }
    </style>
</head>
<body class="gs-page mk-shell mk-resources antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        <section class="mk-subhero mk-section res-hero">
            <div class="mk-container">
                <div class="mk-subhero-grid" style="grid-template-columns:1fr">
                    <div>
                        <span class="mk-eyebrow">{{ $resourceText('Resources') }}</span>
                        <h1 style="max-width:880px">{!! strtr(e($resourceText('Help and insights for :open_1:running your gym.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('Find product help, understand your pricing options and read the latest articles in our resource library. If you would like a closer look at the platform, book a walkthrough or try your chosen plan for 14 days for $13.99 USD.') }}</p>
                    </div>
                </div>
            </div>
        </section>

        <!-- FEATURED -->
        <section class="mk-section" style="padding-top:16px">
            <div class="mk-container">
                <div class="re-featured">
                    <div>
                        <span class="re-featured-eyebrow">{{ $featured['tag'] }} · {{ $featured['time'] }}</span>
                        <h2>{{ $featured['title'] }}</h2>
                        <p>{{ $featured['body'] }}</p>
                        <a href="{{ $featured['href'] }}" class="mk-btn mk-btn-primary" style="margin-top:24px">{{ $featured['cta'] }}
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </a>
                    </div>
                    <div class="re-featured-img" style="background-image: url('{{ $resourceImages[0] }}')" aria-hidden="true"></div>
                </div>
            </div>
        </section>

        <!-- ACTIONS -->
        <section class="mk-section">
            <div class="mk-container">
                <div class="mk-section-head" style="text-align:start;justify-items:start;margin-bottom:32px;max-width:760px">
                    <span class="mk-eyebrow">{{ $resourceText('The resource library') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('Find the information :open_1:you need.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                </div>
                <div class="re-cat-grid">
                    @foreach($actions as $action)
                        <a href="{{ $action['href'] }}" class="re-cat">
                            <div class="mk-icon-tile">@include('partials.icons.' . $action['icon'])</div>
                            <span class="mk-eyebrow" style="margin-bottom:8px">{{ $action['eyebrow'] }}</span>
                            <h3>{{ $action['title'] }}</h3>
                            <p>{{ $action['body'] }}</p>
                            <span class="re-cat-count">{{ $action['cta'] }} →</span>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>

        <!-- FINAL CTA -->
        <section class="mk-section" id="trial">
            <div class="mk-container">
                <div class="mk-final-card">
                    <span class="mk-eyebrow">{{ $resourceText('14-day trial · $13.99 USD') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('Try Gyms Software :open_1:with your own gym.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                    <p>{{ $resourceText('Use your chosen plan with real member records, billing and check-ins. Review the included features and optional add-ons before you start. Cancel before day 14 and pay nothing more.') }}</p>
                    <x-signup-cta :href="$signupUrl" class="mk-btn mk-btn-primary mk-btn-lg">{{ $resourceText('Start your 14-day trial') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </x-signup-cta>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
