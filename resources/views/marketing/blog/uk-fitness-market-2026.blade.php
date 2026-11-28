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

    $reportsFeatureUrl = route('features.reports.localized', ['locale' => $currentLocaleSegment]);
    $accessControlFeatureUrl = route('features.access-control.localized', ['locale' => $currentLocaleSegment]);
    $memberCrmFeatureUrl = route('features.member-crm.localized', ['locale' => $currentLocaleSegment]);

    $canonicalUrl = route('resources.blog.uk-fitness-market-2026.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.blog.uk-fitness-market-2026.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $nextArticle = [
        'tag' => $resourceText('Retention'),
        'title' => $resourceText('Gym member retention: what the 66.4% benchmark means'),
        'href' => route('resources.blog.member-retention-benchmark-2026.localized', ['locale' => $currentLocaleSegment]),
    ];

    $coverImage = asset('assets/images/hero/luxury-gym-interior-04.webp');

    $keywords = [
        $resourceText('UK fitness market 2026'),
        $resourceText('ukactive market report 2026'),
        $resourceText('UK gym members 12.2 million'),
        $resourceText('gym visits 679 million'),
        $resourceText('European fitness market report 2026'),
        $resourceText('UK gym industry statistics'),
    ];

    $articleJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $resourceText('UK fitness market 2026: 12.2 million members, 679 million visits'),
            'description' => $resourceText('A guide to ukactive’s 2026 report on UK club membership, visits and income in 2025, with practical context for gym owners.'),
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
                ['@type' => 'ListItem', 'position' => 4, 'name' => $resourceText('UK fitness market 2026'), 'item' => $canonicalUrl],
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
        :title="$resourceText('UK fitness market 2026: 12.2 million members, 679 million visits | Gyms Software')"
        :description="$resourceText('Understand ukactive’s 2026 report: 12.2 million UK club members, 679 million visits and £5.7bn in membership income during 2025.')"
        :keywords="$keywords"
        image="images/og/blog-uk-fitness-market.jpg"
        :image-alt="$resourceText('A United Kingdom silhouette, report and symbolic bar chart for the fitness market')"
        :url="$canonicalUrl"
        type="article"
        :jsonLd="$articleJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.blog.uk-fitness-market-2026.localized', ['locale' => $fallbackLocaleSegment])"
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
                        <span class="ap-tag">{{ $resourceText('Market report') }}</span>
                        <h1 style="max-width:880px;margin-top:1.25rem">{!! strtr(e($resourceText('UK fitness market 2026: :open_1:12.2 million members, 679 million visits.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('ukactive’s 2026 report describes growth in UK club membership, visits and income during 2025. Here is what the figures show and how to use them alongside your own gym’s records.') }}</p>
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
                <div class="ap-cover" role="img" aria-label="{{ $resourceText('A modern UK health and fitness club floor') }}" style="background-image:url('{{ $coverImage }}')"></div>
            </div>
        </section>

        {{-- ─────────── ARTICLE BODY ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="article-prose">

                    <h2>{{ $resourceText('More people joined health and fitness clubs in 2025') }}</h2>
                    <p>{!! strtr(e($resourceText('ukactive’s :open_1:UK Health & Fitness Market Report 2026:close_1:, published on 9 April 2026, reports :open_2:12.2 million members:close_2: at UK health and fitness clubs in 2025. That represents :open_3:18% of people aged 16 and over:close_3:, up from 14.6% in 2022.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>', ':open_3:' => '<strong>', ':close_3:' => '</strong>']) !!}</p>
                    <p>{{ $resourceText('The report shows growth in membership, visits and income. These national figures provide useful context, but demand at an individual gym will also depend on its location, facilities and members.') }}</p>
                    <div class="ap-stats">
                        <div class="ap-stat">
                            <p class="ap-stat-value">12.2M</p>
                            <p class="ap-stat-label">{{ $resourceText('UK health and fitness club members in 2025') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('ukactive · April 2026 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">679M</p>
                            <p class="ap-stat-label">{{ $resourceText('Club visits in 2025, up 10% year on year') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('ukactive · April 2026 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">£5.7bn</p>
                            <p class="ap-stat-label">{{ $resourceText('Membership income in 2025, up 14%') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('ukactive · April 2026 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">5,842</p>
                            <p class="ap-stat-label">{{ $resourceText('Health and fitness clubs, up 4.2%') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('ukactive · April 2026 report') }}</p>
                        </div>
                    </div>
                    <h2>{{ $resourceText('Visits and membership income increased') }}</h2>
                    <p>{!! strtr(e($resourceText('UK clubs recorded :open_1:679 million visits in 2025:close_1:, a 10% increase on the previous year. Membership income rose from :open_2:£5.0 billion to £5.7 billion:close_2:. This is income from memberships, rather than the sector’s total income.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>']) !!}</p>
                    <p>{{ $resourceText('For gym owners, the practical questions are local: are peak sessions getting busier, are members visiting regularly, and can staff manage demand at reception and in classes? Your own attendance and booking records will help answer them.') }}</p>
                    <h2>{{ $resourceText('Fitness clubs also contribute to wellbeing') }}</h2>
                    <p>{!! strtr(e($resourceText('The report estimates that the sector generated :open_1:£7.5 billion in social value:close_1:, including benefits associated with improved wellbeing and health. Social value is an estimate of wider benefits to society; it is not revenue received by gyms.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</p>
                    <h2>{{ $resourceText('The European market grew too') }}</h2>
                    <p>{!! strtr(e($resourceText('The :open_1:European Health & Fitness Market Report 2026:close_1:, from EuropeActive and Deloitte, reports :open_2:75.5 million members:close_2: across Europe in 2025, up 5.8%. Revenue reached :open_3:€39.1 billion:close_3:, an increase of 9.1%.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>', ':open_3:' => '<strong>', ':close_3:' => '</strong>']) !!}</p>
                    <div class="ap-callout">{!! strtr(e($resourceText(':open_1:Compare figures from the same report.:close_1: Publishers can use different definitions and reporting periods. For example, ukactive’s 2026 report and Leisure DB’s 2025 report give different UK club counts. Keep the source and year attached to each number when making comparisons.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</div>
                    <h2>{{ $resourceText('Use the findings to review your own operations') }}</h2>
                    <p>{{ $resourceText('Compare your membership, attendance and revenue trends over the same period. Review busy times, look for repeated booking or entry problems, and ask new members about their first few weeks. Market growth is useful context for planning; your own records show where your gym needs attention.') }}</p>
                    <div class="ap-product">
                        <h3>{{ $resourceText('Keep track of your gym’s activity') }}</h3>
                        <p>{{ $resourceText('Gyms Software brings member records, payments, access control and reporting together. Plans start at $68 USD/month. Features and limits vary by plan, and the branded member app is an optional add-on.') }}</p>
                        <div class="ap-product-links">
                            <a href="{{ $reportsFeatureUrl }}">{{ $resourceText('Owner reports') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $accessControlFeatureUrl }}">{{ $resourceText('Access control') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $memberCrmFeatureUrl }}">{{ $resourceText('Member CRM') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                        </div>
                    </div>
                    <div class="ap-sources">
                        <h2>{{ $resourceText('Sources and reporting periods') }}</h2>
                        <ul>
                            <li>{!! strtr(e($resourceText(':open_1:ukactive:close_1: — UK Health & Fitness Market Report 2026, published 9 April 2026. Figures cover 2025.:open_2: :open_3:Read ukactive’s 2026 report announcement:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://ukactive.com/news/uk-health-and-fitness-market-report-2026-reveals-visits-to-health-and-fitness-clubs-up-10-and-18-of-the-population-now-members/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:EuropeActive & Deloitte:close_1: — European Health & Fitness Market Report 2026. European membership and revenue figures cover 2025.:open_2: :open_3:Read the European report summary (PDF):close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://www.deloitte.com/content/dam/assets-zone2/de/de/docs/industries/consumer/2026/Auszug-European_Health_and_Fitness_Market_Report_2026.pdf" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                        </ul>
                    </div>
                </div>

                {{-- ─────────── PREV / NEXT ─────────── --}}
                <nav class="ap-prevnext" aria-label="{{ $resourceText('More articles') }}">
                    <a href="{{ $blogLocalizedUrl }}">
                        <span class="ap-prevnext-label">{{ $resourceText('← Back to the blog') }}</span>
                        <span class="ap-prevnext-title">{{ $resourceText('The Gym Owner\'s Briefing — all articles') }}</span>
                    </a>
                    <a href="{{ $nextArticle['href'] }}">
                        <span class="ap-prevnext-label">{{ $resourceText('Next · :category →', ['category' => $nextArticle['tag']]) }}</span>
                        <span class="ap-prevnext-title">{{ $nextArticle['title'] }}</span>
                    </a>
                </nav>
            </div>
        </section>

        {{-- ─────────── FINAL CTA ─────────── --}}
        <section class="mk-section" id="trial" style="padding-top:0">
            <div class="mk-container">
                <div class="ap-cta-band">
                    <span class="mk-eyebrow" style="color:var(--resource-good)">{{ $resourceText('14-day trial · $13.99 USD') }}</span>
                    <h2>{{ $resourceText('See how Gyms Software supports your daily work.') }}</h2>
                    <p>{{ $resourceText('Compare plans from $68 USD/month, or try your chosen plan for 14 days for $13.99 USD. Cancel before day 14 and pay nothing more.') }}</p>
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
