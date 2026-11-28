@php
    $resourceCopy = __('resources-page.text');
    $resourceText = static function (string $text, array $replace = []) use ($resourceCopy): string {
        $translated = is_array($resourceCopy) ? ($resourceCopy[$text] ?? $text) : $text;
        return strtr($translated, array_combine(array_map(static fn ($key) => ':'.$key, array_keys($replace)), array_values($replace)));
    };

    $activeNav = 'resources';

    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment, 'currency' => 'USD']);
    $featuresLocalizedUrl = route('features.localized', ['locale' => $currentLocaleSegment]);
    $resourcesLocalizedUrl = route('resources.localized', ['locale' => $currentLocaleSegment]);
    $blogLocalizedUrl = route('resources.blog.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register', ['currency' => 'USD']);

    $billingFeatureUrl = route('features.billing-and-payments.localized', ['locale' => $currentLocaleSegment]);
    $reportsFeatureUrl = route('features.reports.localized', ['locale' => $currentLocaleSegment]);
    $memberCrmFeatureUrl = route('features.member-crm.localized', ['locale' => $currentLocaleSegment]);

    $canonicalUrl = route('resources.blog.uk-gym-membership-prices-2026.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.blog.uk-gym-membership-prices-2026.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $prevArticle = [
        'tag' => $resourceText('Retention'),
        'title' => $resourceText('Gym member retention: what the 66.4% benchmark means'),
        'href' => route('resources.blog.member-retention-benchmark-2026.localized', ['locale' => $currentLocaleSegment]),
    ];

    $coverImage = asset('assets/images/equipment/premium-gym-equipment-02.webp');

    $keywords = [
        $resourceText('average UK gym membership cost 2025'),
        $resourceText('UK gym membership prices'),
        $resourceText('Leisure DB state of the UK fitness industry report 2025'),
        $resourceText('low-cost gym prices UK'),
        $resourceText('gym direct debit vs card payments'),
        $resourceText('involuntary churn gym memberships'),
    ];

    $articleJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $resourceText('UK gym membership prices: what the 2025 data shows'),
            'description' => $resourceText('A guide to UK membership pricing in Leisure DB’s 2025 report, including the £48.45 private-sector average and differences by operator type.'),
            'datePublished' => '2026-09-14',
            'dateModified' => '2026-09-15',
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'author' => [
                '@type' => 'Organization',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'publisher' => [
                '@type' => 'Organization',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'image' => $coverImage,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $canonicalUrl,
            ],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $resourceText('Home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $resourceText('Resources'), 'item' => $resourcesLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $resourceText('Blog'), 'item' => $blogLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 4, 'name' => $resourceText('UK gym membership prices'), 'item' => $canonicalUrl],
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
        :title="$resourceText('UK gym membership prices: what the 2025 data shows | Gyms Software')"
        :description="$resourceText('Understand the £48.45 average UK private-sector membership fee in Leisure DB’s 2025 report and how to compare it with your own gym’s prices.')"
        :keywords="$keywords"
        image="images/og/blog-membership-prices.jpg"
        :image-alt="$resourceText('Membership cards, a price tag and comparison bars for UK gym membership prices')"
        :url="$canonicalUrl"
        type="article"
        :jsonLd="$articleJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.blog.uk-gym-membership-prices-2026.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @include('marketing.partials.resource-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <style>
        .ap-hero {
            background: transparent;
        }

        .ap-tag {
            display: inline-flex;
            padding: 0.35rem 0.75rem;
            border-radius: 999px;
            font-size: 0.65rem;
            font-weight: 800;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            background: rgba(167, 243, 208, 0.16);
            color: var(--resource-good);
            border: 1px solid rgba(187, 247, 208, 0.3);
        }

        .ap-meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.6rem;
            margin-top: 1.5rem;
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--gs-muted);
        }

        .ap-cover {
            border-radius: 1.5rem;
            overflow: hidden;
            height: 320px;
            background-size: cover;
            background-position: center;
            border: 1px solid var(--gs-border);
        }

        @media (min-width: 900px) {
            .ap-cover {
                height: 420px;
            }
        }

        .article-prose {
            max-width: 720px;
            margin: 0 auto;
            font-size: 1.02rem;
            line-height: 1.8;
            color: var(--gs-muted);
        }

        .article-prose h2 {
            font-size: 1.55rem;
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.015em;
            line-height: 1.3;
            margin: 3rem 0 1rem;
        }

        .article-prose h2:first-child {
            margin-top: 0;
        }

        .article-prose p {
            margin: 0 0 1.25rem;
        }

        .article-prose strong {
            color: var(--gs-text);
        }

        .article-prose a {
            color: var(--gs-accent-2);
            font-weight: 700;
        }

        .article-prose a:hover {
            text-decoration: underline;
        }

        .ap-stats {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1rem;
            margin: 2rem 0;
        }

        @media (min-width: 720px) {
            .ap-stats {
                grid-template-columns: 1fr 1fr;
            }
        }

        .ap-stat {
            border: 1px solid var(--gs-border);
            border-top: 3px solid #10b981;
            background: var(--gs-bg-soft);
            border-radius: 1rem;
            padding: 1.4rem 1.5rem;
        }

        .ap-stat-value {
            font-size: 2rem;
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.02em;
            line-height: 1.1;
        }

        .ap-stat-label {
            font-size: 0.92rem;
            font-weight: 700;
            color: var(--gs-muted);
            margin-top: 0.35rem;
        }

        .ap-stat-source {
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--gs-muted);
            margin-top: 0.6rem;
        }

        .ap-callout {
            border-left: 4px solid #2563eb;
            background: var(--gs-bg-soft);
            border-radius: 0 1rem 1rem 0;
            padding: 1.25rem 1.5rem;
            margin: 1.75rem 0;
            font-size: 0.95rem;
            line-height: 1.7;
            color: var(--gs-accent-2);
        }

        .ap-product {
            border: 1px solid rgba(16, 185, 129, 0.35);
            background: linear-gradient(135deg, rgba(16,185,129,0.07), rgba(37,99,235,0.06));
            border-radius: 1.25rem;
            padding: 1.75rem;
            margin: 2rem 0;
        }

        .ap-product h3 {
            font-size: 1.1rem;
            font-weight: 800;
            color: var(--gs-text);
            margin-bottom: 0.6rem;
        }

        .ap-product p {
            font-size: 0.94rem;
            margin-bottom: 0.9rem;
        }

        .ap-product-links {
            display: flex;
            flex-wrap: wrap;
            gap: 0.6rem;
        }

        .ap-product-links a {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.55rem 1rem;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--resource-good);
            background: rgba(16, 185, 129, 0.12);
            border: 1px solid rgba(16, 185, 129, 0.3);
            transition: background 0.2s ease;
        }

        .ap-product-links a:hover {
            background: rgba(16, 185, 129, 0.2);
            text-decoration: none;
        }

        .ap-sources {
            border-top: 1px solid var(--gs-border);
            margin-top: 3rem;
            padding-top: 1.75rem;
        }

        .ap-sources h2 {
            font-size: 1.15rem;
            margin: 0 0 1rem;
        }

        .ap-sources ul {
            display: flex;
            flex-direction: column;
            gap: 0.85rem;
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .ap-sources li {
            font-size: 0.88rem;
            line-height: 1.6;
            color: var(--gs-muted);
            padding-left: 1.1rem;
            position: relative;
        }

        .ap-sources li::before {
            content: "";
            position: absolute;
            left: 0;
            top: 0.55rem;
            width: 0.4rem;
            height: 0.4rem;
            border-radius: 999px;
            background: #10b981;
        }

        .ap-sources a {
            overflow-wrap: anywhere;
        }

        .ap-prevnext {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1rem;
            max-width: 720px;
            margin: 3rem auto 0;
        }

        @media (min-width: 720px) {
            .ap-prevnext {
                grid-template-columns: 1fr 1fr;
            }
        }

        .ap-prevnext a {
            display: flex;
            flex-direction: column;
            gap: 0.4rem;
            border: 1px solid var(--gs-border);
            background: var(--gs-surface-strong);
            border-radius: 1rem;
            padding: 1.25rem 1.4rem;
            transition: border-color 0.2s ease, transform 0.2s ease;
        }

        .ap-prevnext a:hover {
            border-color: rgba(16, 185, 129, 0.45);
            transform: translateY(-2px);
        }

        .ap-prevnext-label {
            font-size: 0.68rem;
            font-weight: 800;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: var(--gs-muted);
        }

        .ap-prevnext-title {
            font-size: 0.98rem;
            font-weight: 800;
            color: var(--gs-text);
            line-height: 1.4;
        }

        .ap-cta-band {
            background:
                radial-gradient(700px 340px at 10% 0%, rgba(16,185,129,0.28), transparent 60%),
                radial-gradient(700px 340px at 90% 100%, rgba(37,99,235,0.35), transparent 65%),
                linear-gradient(135deg, var(--gs-bg-soft), var(--gs-surface-strong));
            border-radius: 1.5rem;
            padding: 2.75rem 2rem;
            text-align: center;
        }

        .ap-cta-band h2 {
            color: var(--gs-text);
            font-size: clamp(1.6rem, 3vw, 2.2rem);
            font-weight: 800;
            letter-spacing: -0.02em;
            margin-bottom: 0.75rem;
        }

        .ap-cta-band p {
            color: var(--gs-muted);
            max-width: 560px;
            margin: 0 auto 1.75rem;
        }

        .ap-cta-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 0.85rem;
        }

        .ap-cta-secondary {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.85rem 1.5rem;
            border-radius: 999px;
            font-weight: 700;
            font-size: 0.95rem;
            color: var(--gs-text);
            border: 1px solid var(--gs-border);
            transition: background 0.2s ease, border-color 0.2s ease;
        }

        .ap-cta-secondary:hover {
            background: rgba(255, 255, 255, 0.08);
            border-color: var(--gs-border);
        }
    </style>
</head>
<body class="gs-page mk-shell mk-resources antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        {{-- ─────────── ARTICLE SUB-HERO ─────────── --}}
        <section class="mk-subhero mk-section ap-hero">
            <div class="mk-container">
                <div class="mk-subhero-grid" style="grid-template-columns:1fr">
                    <div>
                        <span class="ap-tag">{{ $resourceText('Pricing') }}</span>
                        <h1 style="max-width:880px;margin-top:1.25rem">{!! strtr(e($resourceText('UK gym membership prices: :open_1:what the 2025 data shows.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('Leisure DB’s 2025 report compares membership fees across different types of UK gyms. Here is how to read the averages and use them when reviewing your own offer.') }}</p>
                        <div class="ap-meta">
                            <span>{{ $resourceText('Sep 2026') }}</span>
                            <span aria-hidden="true">·</span>
                            <span>{{ $resourceText('4 min read') }}</span>
                            <span aria-hidden="true">·</span>
                            <span>{{ $resourceText('Updated 15 Sep 2026') }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- ─────────── COVER ─────────── --}}
        <section class="mk-section" style="padding-top:24px;padding-bottom:0">
            <div class="mk-container">
                <div class="ap-cover" role="img" aria-label="{{ $resourceText('Premium gym equipment on a fitness club floor') }}" style="background-image:url('{{ $coverImage }}')"></div>
            </div>
        </section>

        {{-- ─────────── ARTICLE BODY ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="article-prose">

                    <h2>{{ $resourceText('A useful reference point for membership pricing') }}</h2>
                    <p>{!! strtr(e($resourceText('Leisure DB’s :open_1:State of the UK Fitness Industry Report 2025:close_1: reports an :open_2:average private-sector membership fee of £48.45 per month:close_2:. The data covers the year ending 31 March 2025 and uses the report’s definitions of peak, non-contract or rolling membership prices.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>']) !!}</p>
                    <p>{!! strtr(e($resourceText('These are :open_1:2025 benchmarks:close_1:, not a survey of prices being charged in 2026. Use them as context alongside current local prices, your costs and what your membership includes.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</p>
                    <div class="ap-callout">{{ $resourceText('The UK membership fees in this article are quoted in GBP, as published by the source. Gyms Software subscription and trial prices are quoted separately in USD.') }}</div>
                    <div class="ap-stats">
                        <div class="ap-stat">
                            <p class="ap-stat-value">£48.45</p>
                            <p class="ap-stat-label">{{ $resourceText('Average private-sector monthly membership fee') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('Leisure DB · 2025 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">£25.78</p>
                            <p class="ap-stat-label">{{ $resourceText('Average low-cost monthly membership fee') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('Leisure DB · 2025 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">£76.26</p>
                            <p class="ap-stat-label">{{ $resourceText('Average private-sector monthly fee in London') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('Leisure DB · 2025 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">£43.12</p>
                            <p class="ap-stat-label">{{ $resourceText('Average monthly fee at independent private clubs') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('Leisure DB · 2025 report') }}</p>
                        </div>
                    </div>
                    <h2>{{ $resourceText('Prices vary by operator and location') }}</h2>
                    <p>{!! strtr(e($resourceText('Independent private clubs averaged :open_1:£43.12 per month:close_1:, compared with :open_2:£53.51 at multi-site private clubs:close_2:. The low-cost category averaged :open_3:£25.78:close_3:. An average describes a group; it is not the lowest price in that group or a recommended price for your gym.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>', ':open_3:' => '<strong>', ':close_3:' => '</strong>']) !!}</p>
                    <p>{!! strtr(e($resourceText('The report also shows a private-sector average of :open_1:£76.26 in London:close_1: and a national public-sector average of :open_2:£33.16:close_2:. These cover different markets and services. Compare facilities, access hours, classes, joining fees and contract terms before treating another gym’s headline price as a direct comparison.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>']) !!}</p>
                    <h2>{{ $resourceText('Separate market growth from your own pricing decision') }}</h2>
                    <p>{!! strtr(e($resourceText('Leisure DB reports :open_1:7,202 UK gyms and 11.3 million members:close_1:, with estimated market value of :open_2:£6.5 billion:close_2:. Its market-value calculation is based on membership fees and member numbers, and excludes secondary spending.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>']) !!}</p>
                    <p>{{ $resourceText('Growth across the industry does not show that every gym can raise prices without losing members. Review your costs, demand, local alternatives and member feedback before deciding whether to change your fees.') }}</p>
                    <h2>{{ $resourceText('Track what you collect as well as what you charge') }}</h2>
                    <p>{{ $resourceText('Recurring payments can fail because of insufficient funds, expired cards or other payment issues. A failed collection is not necessarily a cancellation, but it needs follow-up. Review the reason, contact the member where appropriate and use the retry options supported by your payment provider.') }}</p>
                    <p>{{ $resourceText('Direct Debit can avoid failures caused by expired or replaced cards. GoCardless discusses this in its guidance for subscription businesses. That guidance comes from a payment provider and should not be treated as a guarantee of collection success at your gym.') }}</p>
                    <div class="ap-callout">{!! strtr(e($resourceText(':open_1:A simple example.:close_1: If 12 of 300 monthly collections fail, the initial failure rate is 4%. Track how many are recovered afterwards as well. The initial failure rate alone does not tell you how much revenue is ultimately lost.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</div>
                    <h2>{{ $resourceText('Build a clear membership offer') }}</h2>
                    <p>{{ $resourceText('Make it easy for prospective members to understand the monthly fee, any joining charge, the cancellation terms and what is included. Compare that offer with genuinely similar gyms, then review both retention and collected revenue after any price change.') }}</p>
                    <div class="ap-product">
                        <h3>{{ $resourceText('Keep billing and member records connected') }}</h3>
                        <p>{{ $resourceText('Gyms Software helps your team review membership payments, payment history and revenue reports. Plans start at $68 USD/month, with features and limits shown in the pricing comparison.') }}</p>
                        <div class="ap-product-links">
                            <a href="{{ $billingFeatureUrl }}">{{ $resourceText('Billing & payments') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $memberCrmFeatureUrl }}">{{ $resourceText('Member CRM') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $reportsFeatureUrl }}">{{ $resourceText('Owner reports') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                        </div>
                    </div>
                    <div class="ap-sources">
                        <h2>{{ $resourceText('Sources and definitions') }}</h2>
                        <ul>
                            <li>{!! strtr(e($resourceText(':open_1:Leisure DB:close_1: — State of the UK Fitness Industry Report 2025. Market totals and membership fees, covering the year ending 31 March 2025.:open_2: :open_3:Read the report’s market summary:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://online.flippingbook.com/view/408285620/42-43/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:Leisure DB:close_1: — Private- and public-sector average membership fees.:open_2: :open_3:See average membership fees:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://online.flippingbook.com/view/408285620/46-47/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:Leisure DB:close_1: — Definitions used for membership prices and estimated market value.:open_2: :open_3:Read the pricing definitions:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://online.flippingbook.com/view/408285620/56-57/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:Leisure DB:close_1: — Private-sector membership prices by region, including London.:open_2: :open_3:Compare regional membership fees:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://online.flippingbook.com/view/408285620/70-71/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:Leisure DB:close_1: — Average fees at independent and multi-site private clubs.:open_2: :open_3:See prices by operator type:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://online.flippingbook.com/view/408285620/86-87/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:Leisure DB:close_1: — Low-cost gym membership prices.:open_2: :open_3:See low-cost membership fees:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://online.flippingbook.com/view/408285620/94-95/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:GoCardless:close_1: — Payment-provider guidance on recurring card payments and Direct Debit.:open_2: :open_3:Read the recurring payments guide:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://gocardless.com/guides/posts/why-direct-debit-is-better-than-cards-for-your-subscription-business" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                        </ul>
                    </div>
                </div>

                {{-- ─────────── PREV / NEXT ─────────── --}}
                <nav class="ap-prevnext" aria-label="{{ $resourceText('More articles') }}">
                    <a href="{{ $prevArticle['href'] }}">
                        <span class="ap-prevnext-label">{{ $resourceText('← Previous · :category', ['category' => $prevArticle['tag']]) }}</span>
                        <span class="ap-prevnext-title">{{ $prevArticle['title'] }}</span>
                    </a>
                    <a href="{{ $blogLocalizedUrl }}">
                        <span class="ap-prevnext-label">{{ $resourceText('Back to the blog →') }}</span>
                        <span class="ap-prevnext-title">{{ $resourceText('The Gym Owner\'s Briefing — all articles') }}</span>
                    </a>
                </nav>
            </div>
        </section>

        {{-- ─────────── FINAL CTA ─────────── --}}
        <section class="mk-section" id="trial" style="padding-top:0">
            <div class="mk-container">
                <div class="ap-cta-band">
                    <span class="mk-eyebrow" style="color:var(--resource-good)">{{ $resourceText('14-day trial · $13.99 USD') }}</span>
                    <h2>{{ $resourceText('Make membership billing easier to manage.') }}</h2>
                    <p>{{ $resourceText('Compare plans from $68 USD/month and explore the billing tools your gym needs. Try your chosen plan for 14 days for $13.99 USD. Cancel before day 14 and pay nothing more.') }}</p>
                    <div class="ap-cta-actions">
                        <x-signup-cta :href="$signupUrl" class="mk-btn mk-btn-primary mk-btn-lg">{{ $resourceText('Start your 14-day trial') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </x-signup-cta>
                        <a href="{{ $pricingLocalizedUrl }}" class="ap-cta-secondary">{{ $resourceText('See pricing') }}</a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
