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
    $helpCenterLocalizedUrl = route('resources.help-center.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register', ['currency' => 'USD']);

    $canonicalUrl = route('resources.blog.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.blog.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        $resourceText('gym industry blog'),
        $resourceText('UK fitness market data'),
        $resourceText('gym member retention benchmark'),
        $resourceText('UK gym membership prices'),
        $resourceText('gym owner insights'),
        $resourceText('fitness industry statistics 2026'),
    ];

    $articles = [
        [
            'slug' => 'uk-fitness-market-2026',
            'route' => 'resources.blog.uk-fitness-market-2026.localized',
            'tag' => $resourceText('Market report'),
            'title' => $resourceText('UK fitness market 2026: 12.2 million members, 679 million visits'),
            'teaser' => $resourceText('A guide to the growth in UK club membership, visits and income during 2025, as reported by ukactive in 2026.'),
            'readTime' => $resourceText('4 min read'),
            'image' => asset('assets/images/hero/luxury-gym-interior-04.webp'),
        ],
        [
            'slug' => 'member-retention-benchmark-2026',
            'route' => 'resources.blog.member-retention-benchmark-2026.localized',
            'tag' => $resourceText('Retention'),
            'title' => $resourceText('Gym member retention: what the 66.4% benchmark means'),
            'teaser' => $resourceText('Understand what the HFA’s retention figure measures and how to review your own membership, attendance and follow-up.'),
            'readTime' => $resourceText('4 min read'),
            'image' => asset('assets/images/lifestyle/fitness-lifestyle-community-02.webp'),
        ],
        [
            'slug' => 'uk-gym-membership-prices-2026',
            'route' => 'resources.blog.uk-gym-membership-prices-2026.localized',
            'tag' => $resourceText('Pricing'),
            'title' => $resourceText('UK gym membership prices: what the 2025 data shows'),
            'teaser' => $resourceText('Compare the £48.45 private-sector average with other operator types, and learn how to use published prices alongside your own costs and local market.'),
            'readTime' => $resourceText('4 min read'),
            'image' => asset('assets/images/equipment/premium-gym-equipment-02.webp'),
        ],
    ];

    $featuredArticle = $articles[0];
    $featuredArticleUrl = route($featuredArticle['route'], ['locale' => $currentLocaleSegment]);

    $blogJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'Blog',
            'name' => $resourceText('The Gym Owner\'s Briefing — Gyms Software Blog'),
            'url' => $canonicalUrl,
            'description' => $resourceText('Articles for gym owners on market growth, member retention and membership pricing, with links to the reports behind the figures.'),
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'mainEntity' => [
                '@type' => 'ItemList',
                'itemListElement' => array_values(array_map(static function (array $article, int $index) use ($currentLocaleSegment): array {
                    return [
                        '@type' => 'ListItem',
                        'position' => $index + 1,
                        'name' => (string) $article['title'],
                        'url' => route($article['route'], ['locale' => $currentLocaleSegment]),
                    ];
                }, $articles, array_keys($articles))),
            ],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $resourceText('Home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $resourceText('Resources'), 'item' => $resourcesLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $resourceText('Blog'), 'item' => $canonicalUrl],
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
        :title="$resourceText('The Gym Owner\'s Briefing — Blog | Gyms Software')"
        :description="$resourceText('Read clear guides to fitness industry reports, member retention and UK membership prices, with practical context for running your gym.')"
        :keywords="$keywords"
        image="images/og/blog.jpg"
        :image-alt="$resourceText('Editorial article cards, a blue chart and a pen representing the Gym Owner’s Briefing')"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$blogJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.blog.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @include('marketing.partials.resource-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <style>
        .bl-hero {
            background: transparent;
        }

        .bl-tag {
            display: inline-flex;
            padding: 0.35rem 0.75rem;
            border-radius: 999px;
            font-size: 0.65rem;
            font-weight: 800;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }

        .bl-tag-dark {
            background: rgba(167, 243, 208, 0.16);
            color: var(--resource-good);
            border: 1px solid rgba(187, 247, 208, 0.3);
        }

        .bl-tag-light {
            background: rgba(16, 185, 129, 0.1);
            color: var(--resource-good);
        }

        .bl-featured {
            position: relative;
            display: grid;
            grid-template-columns: 1fr;
            border-radius: 1.5rem;
            overflow: hidden;
            min-height: 420px;
            background: var(--gs-surface-strong);
            border: 1px solid var(--gs-border);
            transition: transform 0.25s ease, box-shadow 0.25s ease;
        }

        .bl-featured:hover {
            transform: translateY(-4px);
            box-shadow: 0 32px 70px -36px rgba(2, 6, 23, 0.55);
        }

        @media (min-width: 900px) {
            .bl-featured {
                grid-template-columns: 1.15fr 1fr;
            }
        }

        .bl-featured-photo {
            background-size: cover;
            background-position: center;
            min-height: 240px;
        }

        .bl-featured-body {
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 1rem;
            padding: 2.5rem 2.25rem;
            background:
                radial-gradient(600px 320px at 100% 0%, rgba(37,99,235,0.35), transparent 65%),
                linear-gradient(135deg, var(--gs-bg-soft), var(--gs-surface-strong));
        }

        .bl-featured-body h2 {
            color: var(--gs-text);
            font-size: clamp(1.5rem, 2.6vw, 2.1rem);
            font-weight: 800;
            letter-spacing: -0.02em;
            line-height: 1.2;
        }

        .bl-featured-body p {
            color: var(--gs-muted);
            font-size: 0.98rem;
            line-height: 1.65;
        }

        .bl-meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.6rem;
        }

        .bl-meta-item {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--gs-muted);
        }

        .bl-verified {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.68rem;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--resource-good);
            background: rgba(16, 185, 129, 0.1);
            border: 1px solid rgba(16, 185, 129, 0.28);
            padding: 0.35rem 0.7rem;
            border-radius: 999px;
        }

        .bl-verified svg {
            flex-shrink: 0;
        }

        .bl-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1.5rem;
        }

        @media (min-width: 900px) {
            .bl-grid {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        .bl-card {
            display: flex;
            flex-direction: column;
            border: 1px solid var(--gs-border);
            background: var(--gs-surface-strong);
            border-radius: 1.25rem;
            overflow: hidden;
            transition: border-color 0.25s ease, transform 0.25s ease, box-shadow 0.25s ease;
        }

        .bl-card:hover {
            border-color: rgba(16, 185, 129, 0.4);
            transform: translateY(-4px);
            box-shadow: 0 24px 60px -32px rgba(16, 185, 129, 0.4);
        }

        .bl-card-photo {
            height: 170px;
            background-size: cover;
            background-position: center;
        }

        .bl-card-body {
            display: flex;
            flex-direction: column;
            gap: 0.8rem;
            padding: 1.5rem 1.5rem 1.6rem;
            flex: 1;
        }

        .bl-card-body h3 {
            font-size: 1.12rem;
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.01em;
            line-height: 1.35;
        }

        .bl-card-body p {
            font-size: 0.9rem;
            line-height: 1.6;
            color: var(--gs-muted);
            flex: 1;
        }

        .bl-card-foot {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.6rem;
        }

        .bl-read {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.85rem;
            font-weight: 800;
            color: var(--gs-accent-2);
        }

        .bl-card:hover .bl-read {
            text-decoration: underline;
        }

        .bl-note {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1.5rem;
            border: 1px solid var(--gs-border);
            border-left: 4px solid #10b981;
            background: var(--gs-bg-soft);
            border-radius: 1.25rem;
            padding: 2rem;
        }

        @media (min-width: 900px) {
            .bl-note {
                grid-template-columns: 1.2fr 1fr;
                align-items: center;
            }
        }

        .bl-note h2 {
            font-size: 1.3rem;
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.01em;
            margin-bottom: 0.6rem;
        }

        .bl-note p {
            font-size: 0.94rem;
            line-height: 1.7;
            color: var(--gs-muted);
        }

        .bl-note ul {
            display: flex;
            flex-direction: column;
            gap: 0.7rem;
        }

        .bl-note li {
            display: flex;
            align-items: flex-start;
            gap: 0.6rem;
            font-size: 0.9rem;
            line-height: 1.55;
            color: var(--gs-muted);
        }

        .bl-note li svg {
            flex-shrink: 0;
            margin-top: 0.15rem;
            color: var(--resource-good);
        }
    </style>
</head>
<body class="gs-page mk-shell mk-resources antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        {{-- ─────────── SUB-HERO ─────────── --}}
        <section class="mk-subhero mk-section bl-hero">
            <div class="mk-container">
                <div class="mk-subhero-grid" style="grid-template-columns:1fr">
                    <div>
                        <span class="mk-eyebrow">{{ $resourceText('Blog') }}</span>
                        <h1 style="max-width:880px">{!! strtr(e($resourceText('The Gym Owner\'s Briefing: :open_1:insights for running your gym.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('Read clear explanations of fitness industry reports and what they mean for day-to-day decisions. Each article links to its sources and explains the period covered by the data.') }}</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- ─────────── FEATURED ARTICLE ─────────── --}}
        <section class="mk-section" style="padding-top:16px">
            <div class="mk-container">
                <a href="{{ $featuredArticleUrl }}" class="bl-featured" aria-label="{{ $featuredArticle['title'] }}">
                    <div class="bl-featured-photo" role="img" aria-label="{{ $resourceText('Modern gym interior') }}" style="background-image:url('{{ $featuredArticle['image'] }}')"></div>
                    <div class="bl-featured-body">
                        <div class="bl-meta">
                            <span class="bl-tag bl-tag-dark">{{ $featuredArticle['tag'] }}</span>
                            <span class="bl-meta-item">{{ $resourceText('Sep 2026') }}</span>
                            <span class="bl-meta-item">{{ $featuredArticle['readTime'] }}</span>
                        </div>
                        <h2>{{ $featuredArticle['title'] }}</h2>
                        <p>{{ $featuredArticle['teaser'] }}</p>
                        <span class="bl-verified" style="align-self:flex-start">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>{{ $resourceText('Sources included') }}</span>
                        <span class="bl-read" style="color:var(--resource-good)">{{ $resourceText('Read the article') }}<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </span>
                    </div>
                </a>
            </div>
        </section>

        {{-- ─────────── ARTICLE GRID ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="mk-section-head" style="text-align:start;justify-items:start;margin-bottom:32px;max-width:760px">
                    <span class="mk-eyebrow">{{ $resourceText('Latest articles') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('Explore the reports :open_1:behind the headlines.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                </div>
                <div class="bl-grid">
                    @foreach($articles as $article)
                        <a href="{{ route($article['route'], ['locale' => $currentLocaleSegment]) }}" class="bl-card">
                            <div class="bl-card-photo" role="img" aria-label="{{ $resourceText(':category article image', ['category' => $article['tag']]) }}" style="background-image:url('{{ $article['image'] }}')"></div>
                            <div class="bl-card-body">
                                <div class="bl-meta">
                                    <span class="bl-tag bl-tag-light">{{ $article['tag'] }}</span>
                                    <span class="bl-meta-item">{{ $article['readTime'] }}</span>
                                </div>
                                <h3>{{ $article['title'] }}</h3>
                                <p>{{ $article['teaser'] }}</p>
                                <div class="bl-card-foot">
                                    <span class="bl-verified">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>{{ $resourceText('Sources included') }}</span>
                                    <span class="bl-read">{{ $resourceText('Read') }}<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                                    </span>
                                </div>
                            </div>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ─────────── HOW WE WRITE ─────────── --}}
        <section class="mk-section" style="padding-top:0">
            <div class="mk-container">
                <div class="bl-note">
                    <div>
                        <span class="mk-eyebrow">{{ $resourceText('How we write') }}</span>
                        <h2>{{ $resourceText('Understand where the numbers come from.') }}</h2>
                        <p>{{ $resourceText('Industry reports are useful when you understand what they measure. Our articles identify the publisher and reporting period, explain important definitions and separate the findings from our practical suggestions.') }}</p>
                        <p>{{ $resourceText('Gyms Software prices are quoted in USD. UK and European industry figures keep the GBP or EUR currency used by their source.') }}</p>
                    </div>
                    <ul>
                        <li>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>{!! strtr(e($resourceText('Check the :open_1:year the data covers:close_1:, which may differ from the year a report was published.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</span>
                        </li>
                        <li>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>{!! strtr(e($resourceText('Look at the :open_1:sample and definitions:close_1: before comparing an industry average with your own gym.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</span>
                        </li>
                        <li>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>{!! strtr(e($resourceText('Use the :open_1:source links:close_1: to read the original findings and understand the limits of each comparison.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</span>
                        </li>
                    </ul>
                </div>
            </div>
        </section>

        {{-- ─────────── FINAL CTA ─────────── --}}
        <section class="mk-section" id="trial">
            <div class="mk-container">
                <div class="mk-final-card">
                    <span class="mk-eyebrow">{{ $resourceText('14-day trial · $13.99 USD') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('Put your own gym’s data :open_1:to work.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                    <p>{{ $resourceText('Explore tools for member records, payments and reporting, with plans from $68 USD/month. Try your chosen plan for 14 days for $13.99 USD. Cancel before day 14 and pay nothing more.') }}</p>
                    <x-signup-cta :href="$signupUrl" class="mk-btn mk-btn-primary mk-btn-lg">{{ $resourceText('Start your 14-day trial') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </x-signup-cta>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
