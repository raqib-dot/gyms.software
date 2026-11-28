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

    $memberCrmFeatureUrl = route('features.member-crm.localized', ['locale' => $currentLocaleSegment]);
    $reportsFeatureUrl = route('features.reports.localized', ['locale' => $currentLocaleSegment]);
    $memberAppFeatureUrl = route('features.branded-mobile-app.localized', ['locale' => $currentLocaleSegment]);

    $canonicalUrl = route('resources.blog.member-retention-benchmark-2026.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.blog.member-retention-benchmark-2026.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $prevArticle = [
        'tag' => $resourceText('Market report'),
        'title' => $resourceText('UK fitness market 2026: 12.2 million members, 679 million visits'),
        'href' => route('resources.blog.uk-fitness-market-2026.localized', ['locale' => $currentLocaleSegment]),
    ];
    $nextArticle = [
        'tag' => $resourceText('Pricing'),
        'title' => $resourceText('UK gym membership prices: what the 2025 data shows'),
        'href' => route('resources.blog.uk-gym-membership-prices-2026.localized', ['locale' => $currentLocaleSegment]),
    ];

    $coverImage = asset('assets/images/lifestyle/fitness-lifestyle-community-02.webp');

    $keywords = [
        $resourceText('gym member retention rate 2026'),
        $resourceText('HFA benchmarking report 2025'),
        $resourceText('gym retention benchmark 66.4%'),
        $resourceText('gym member churn statistics'),
        $resourceText('fitness industry benchmarking'),
        $resourceText('gym member engagement'),
    ];

    $articleJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $resourceText('Gym member retention: what the 66.4% benchmark means'),
            'description' => $resourceText('Understand the HFA’s 66.4% annual retention benchmark for 2024 and learn how to review member retention, attendance and revenue at your gym.'),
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
                ['@type' => 'ListItem', 'position' => 4, 'name' => $resourceText('Understanding member retention'), 'item' => $canonicalUrl],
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
        :title="$resourceText('Gym member retention: what the 66.4% benchmark means | Gyms Software')"
        :description="$resourceText('What the HFA’s 66.4% member retention benchmark means, how to compare it with your gym and how attendance records can support member follow-up.')"
        :keywords="$keywords"
        image="images/og/blog-member-retention.jpg"
        :image-alt="$resourceText('Member silhouettes connected by a circular arrow with attendance and heart icons')"
        :url="$canonicalUrl"
        type="article"
        :jsonLd="$articleJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.blog.member-retention-benchmark-2026.localized', ['locale' => $fallbackLocaleSegment])"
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
                        <span class="ap-tag">{{ $resourceText('Retention') }}</span>
                        <h1 style="max-width:880px;margin-top:1.25rem">{!! strtr(e($resourceText('Gym member retention: :open_1:what the 66.4% benchmark means.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('The HFA’s 2025 report gives gym owners a reference point for annual member retention. Learn what the figure measures, how to compare it with your own results and where to focus your follow-up.') }}</p>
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
                <div class="ap-cover" role="img" aria-label="{{ $resourceText('Members training together in a gym community') }}" style="background-image:url('{{ $coverImage }}')"></div>
            </div>
        </section>

        {{-- ─────────── ARTICLE BODY ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="article-prose">

                    <h2>{{ $resourceText('What the 66.4% figure measures') }}</h2>
                    <p>{!! strtr(e($resourceText('The :open_1:Health & Fitness Association (HFA):close_1: published its :open_2:2025 Fitness Industry Benchmarking Report:close_2: on 30 September 2025. It covers 2024 performance and draws on data from :open_3:175 companies representing more than 17,000 facilities in 27 countries:close_3:.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>', ':open_3:' => '<strong>', ':close_3:' => '</strong>']) !!}</p>
                    <p>{!! strtr(e($resourceText('Respondents reported :open_1:average annual member retention of 66.4%:close_1:. Retention describes the share of members who stay over a given period. It is a useful reference point, but it does not predict the result for every gym.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</p>
                    <div class="ap-stats">
                        <div class="ap-stat">
                            <p class="ap-stat-value">66.4%</p>
                            <p class="ap-stat-label">{{ $resourceText('Average annual member retention reported by respondents') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('HFA · 2024 performance') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">175</p>
                            <p class="ap-stat-label">{{ $resourceText('Companies contributing to the report') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('HFA · September 2025 report') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">+9.9%</p>
                            <p class="ap-stat-label">{{ $resourceText('Median revenue growth reported by respondents') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('HFA · 2024 performance') }}</p>
                        </div>
                        <div class="ap-stat">
                            <p class="ap-stat-value">23.6%</p>
                            <p class="ap-stat-label">{{ $resourceText('Median EBITDA margin reported by respondents') }}</p>
                            <p class="ap-stat-source">{{ $resourceText('HFA · 2024 performance') }}</p>
                        </div>
                    </div>
                    <h2>{{ $resourceText('Compare like with like') }}</h2>
                    <p>{{ $resourceText('Before comparing your gym with a published benchmark, check the reporting period, sample and calculation. Membership type, contract length and the mix of facilities can all affect the comparison. An international average is a starting point for questions, rather than a target every gym should adopt.') }}</p>
                    <p>{{ $resourceText('For a simple measure of your own retention, follow a group of members who were active at the start of a period and check how many remain at the end. Use the same definition each time. Track new sign-ups separately so growth does not hide losses among existing members.') }}</p>
                    <div class="ap-callout">{!! strtr(e($resourceText(':open_1:An example, not a forecast.:close_1: If 300 members were active at the start of a year and 240 of those same members remained at the end, that group’s annual retention would be 80%. Members who joined during the year would not be included in that starting group.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</div>
                    <h2>{{ $resourceText('Read retention alongside revenue') }}</h2>
                    <p>{!! strtr(e($resourceText('The HFA report also records :open_1:median revenue growth of 9.9%:close_1: and a :open_2:median EBITDA margin of 23.6%:close_2:. EBITDA is earnings before interest, tax, depreciation and amortisation, a measure used to compare operating performance.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<strong>', ':close_2:' => '</strong>']) !!}</p>
                    <p>{{ $resourceText('Revenue growth and retention answer different questions. Revenue can increase through new members, pricing changes or extra services, even when existing members leave. Review both measures to understand what is driving your results.') }}</p>
                    <h2>{{ $resourceText('Use attendance to start useful conversations') }}</h2>
                    <p>{{ $resourceText('A change in attendance can be a reason to check in with a member. It is not proof that they plan to cancel: holidays, illness or a change in routine may explain it. Ask whether they need help finding a suitable class, using equipment or returning to regular visits.') }}</p>
                    <p>{{ $resourceText('Keep cancellation reasons and feedback alongside attendance records. Over time, this can help you identify recurring problems and assess whether changes to your service are helping.') }}</p>
                    <h2>{{ $resourceText('Choose a manageable review routine') }}</h2>
                    <p>{{ $resourceText('Set a regular time to review attendance changes, failed payments and cancellation feedback. Give follow-up tasks to a named member of staff and record the outcome. Consistent follow-up is easier to assess than occasional campaigns with no record of what happened.') }}</p>
                    <div class="ap-product">
                        <h3>{{ $resourceText('Bring member information together') }}</h3>
                        <p>{{ $resourceText('Gyms Software keeps member records, check-ins and payment history together so your team can review activity and follow up. Plans start at $68 USD/month. Features and limits vary by plan; the branded member app is an optional add-on.') }}</p>
                        <div class="ap-product-links">
                            <a href="{{ $memberCrmFeatureUrl }}">{{ $resourceText('Member CRM') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $reportsFeatureUrl }}">{{ $resourceText('Owner reports') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $memberAppFeatureUrl }}">{{ $resourceText('Branded member app') }}<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                        </div>
                    </div>
                    <div class="ap-sources">
                        <h2>{{ $resourceText('Sources and reporting period') }}</h2>
                        <ul>
                            <li>{!! strtr(e($resourceText(':open_1:Health & Fitness Association:close_1: — 2025 Fitness Industry Benchmarking Report. Retention and financial figures describe 2024 performance.:open_2: :open_3:View the HFA benchmarking report:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://www.healthandfitness.org/2025-fitness-industry-benchmarking-report/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                            <li>{!! strtr(e($resourceText(':open_1:Health & Fitness Association:close_1: — Report announcement, published 30 September 2025. Describes the sample and key findings.:open_2: :open_3:Read the HFA report announcement:close_3:')), [':open_1:' => '<strong>', ':close_1:' => '</strong>', ':open_2:' => '<br>', ':open_3:' => '<a href="https://www.healthandfitness.org/health-fitness-association-releases-2025-fitness-industry-benchmarking-report/" rel="noopener" target="_blank">', ':close_3:' => '</a>']) !!}</li>
                        </ul>
                    </div>
                </div>

                {{-- ─────────── PREV / NEXT ─────────── --}}
                <nav class="ap-prevnext" aria-label="{{ $resourceText('More articles') }}">
                    <a href="{{ $prevArticle['href'] }}">
                        <span class="ap-prevnext-label">{{ $resourceText('← Previous · :category', ['category' => $prevArticle['tag']]) }}</span>
                        <span class="ap-prevnext-title">{{ $prevArticle['title'] }}</span>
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
                    <h2>{{ $resourceText('Make member follow-up part of your routine.') }}</h2>
                    <p>{{ $resourceText('Explore member records and reporting with plans from $68 USD/month. Try your chosen plan for 14 days for $13.99 USD. Cancel before day 14 and pay nothing more.') }}</p>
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
