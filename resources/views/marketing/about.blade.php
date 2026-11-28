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
    $signupUrl = route('register', ['currency' => 'USD']);

    $canonicalUrl = route('resources.about.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.about.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        $resourceText('about gym software'),
        $resourceText('uk gym management platform'),
        $resourceText('gym software company'),
        $resourceText('gym software uk'),
        $resourceText('direct debit gym billing platform'),
    ];

    $moduleCards = [
        [
            'icon' => 'users',
            'title' => $resourceText('Memberships & member records'),
            'body' => $resourceText('Keep each member’s contact details, membership, attendance, notes and payment history together so authorised staff can find the information they need.'),
        ],
        [
            'icon' => 'credit-card',
            'title' => $resourceText('Billing & payments'),
            'body' => $resourceText('Manage recurring membership payments and review collection results. Staff can use payment history to follow up on overdue or failed payments.'),
        ],
        [
            'icon' => 'fingerprint',
            'title' => $resourceText('Access control'),
            'body' => $resourceText('Connect compatible readers, turnstiles and kiosks to your membership rules. Entry methods and offline operation depend on your plan and installed hardware.'),
        ],
        [
            'icon' => 'calendar',
            'title' => $resourceText('Classes & bookings'),
            'body' => $resourceText('Organise timetables, class capacity and bookings in one place. Class and trainer limits depend on your selected plan.'),
        ],
        [
            'icon' => 'globe',
            'title' => $resourceText('Branded member app'),
            'body' => $resourceText('Offer a member experience with your gym’s name, logo and colours. The branded app is an optional add-on; see the pricing page for availability.'),
        ],
        [
            'icon' => 'buildings',
            'title' => $resourceText('Locations, staff & reports'),
            'body' => $resourceText('Manage staff permissions and review attendance, memberships and revenue. Compare location and reporting options to find the right fit for your business.'),
        ],
    ];

    $marketStats = [
        [
            'value' => '12.2M',
            'label' => $resourceText('UK health and fitness club members in 2025'),
            'source' => $resourceText('ukactive, Apr 2026'),
        ],
        [
            'value' => '679M',
            'label' => $resourceText('UK gym visits in 2025, +10% year on year'),
            'source' => $resourceText('ukactive, Apr 2026'),
        ],
        [
            'value' => '75.5M',
            'label' => $resourceText('Members across Europe'),
            'source' => $resourceText('EuropeActive/Deloitte, Apr 2026'),
        ],
        [
            'value' => '66.4%',
            'label' => $resourceText('Average annual retention reported by HFA respondents'),
            'source' => $resourceText('HFA 2025 report · 2024 data'),
        ],
    ];

    $principles = [
        [
            'icon' => 'credit-card',
            'title' => $resourceText('Clear pricing'),
            'body' => $resourceText('Plans start at $68 USD/month. Our pricing page lists the features, limits and optional add-ons. Standard onboarding has no setup fee; larger migrations and custom infrastructure are quoted separately.'),
            'link' => ['label' => $resourceText('See pricing'), 'href' => $pricingLocalizedUrl],
        ],
        [
            'icon' => 'lock',
            'title' => $resourceText('Flexible billing'),
            'body' => $resourceText('Compare monthly and available annual billing options, and choose the arrangement that suits your gym. Check your selected plan’s billing and cancellation terms before subscribing.'),
        ],
        [
            'icon' => 'settings',
            'title' => $resourceText('Compatible hardware'),
            'body' => $resourceText('We can help you check existing equipment or choose compatible devices. Share your entrance layout, hardware models and requirements before ordering.'),
        ],
        [
            'icon' => 'send',
            'title' => $resourceText('Access to your records'),
            'body' => $resourceText('Export member records and supported reports from the dashboard. If you plan to change systems, our team can help you understand the export and account-closure process.'),
        ],
    ];

    $aboutJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'AboutPage',
            'name' => $resourceText('About — Gyms Software'),
            'url' => $canonicalUrl,
            'description' => $resourceText('Gyms Software helps gym owners and staff manage member records, payments, access control, classes and reporting in one platform.'),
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
                ['@type' => 'ListItem', 'position' => 2, 'name' => $resourceText('Resources'), 'item' => $resourcesLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $resourceText('About'), 'item' => $canonicalUrl],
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
        :title="$resourceText('About | Gyms Software')"
        :description="$resourceText('Gyms Software helps gym owners and staff manage member records, payments, access control, classes and reporting in one platform.')"
        :keywords="$keywords"
        image="images/og/about.jpg"
        :image-alt="$resourceText('A gym building surrounded by connected membership, class, billing and access icons')"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$aboutJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.about.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @include('marketing.partials.resource-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <style>
        .ab-hero {
            background: transparent;
        }

        .ab-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1.5rem;
        }

        @media (min-width: 768px) {
            .ab-grid {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (min-width: 1100px) {
            .ab-grid-3 {
                grid-template-columns: repeat(3, 1fr);
            }

            .ab-grid-4 {
                grid-template-columns: repeat(4, 1fr);
            }
        }

        .ab-card {
            display: flex;
            flex-direction: column;
            gap: 0.85rem;
            border: 1px solid var(--gs-border);
            background: var(--gs-surface-strong);
            border-radius: 1.25rem;
            padding: 1.75rem;
            transition: border-color 0.25s ease, transform 0.25s ease, box-shadow 0.25s ease;
        }

        .ab-card:hover {
            border-color: rgba(16, 185, 129, 0.4);
            transform: translateY(-4px);
            box-shadow: 0 24px 60px -32px rgba(16, 185, 129, 0.4);
        }

        .ab-card h3 {
            font-size: 1.1rem;
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.01em;
        }

        .ab-card p {
            font-size: 0.92rem;
            line-height: 1.65;
            color: var(--gs-muted);
        }

        .ab-card a {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            margin-top: auto;
            font-size: 0.9rem;
            font-weight: 700;
            color: var(--gs-accent-2);
        }

        .ab-card a:hover {
            text-decoration: underline;
        }

        .ab-stats-strip {
            background:
                radial-gradient(800px 400px at 10% 0%, rgba(16,185,129,0.25), transparent 60%),
                radial-gradient(800px 400px at 90% 100%, rgba(37,99,235,0.32), transparent 65%),
                linear-gradient(135deg, var(--gs-bg-soft), var(--gs-surface-strong));
            border-radius: 1.5rem;
            padding: 2.75rem 2rem;
        }

        .ab-stats-strip .mk-eyebrow {
            color: var(--resource-good);
        }

        .ab-stats-strip h2 {
            color: var(--gs-text);
            font-size: clamp(1.6rem, 3vw, 2.2rem);
            font-weight: 800;
            letter-spacing: -0.02em;
            margin-bottom: 0.6rem;
        }

        .ab-stats-strip > p {
            color: var(--gs-muted);
            max-width: 640px;
            margin-bottom: 2rem;
        }

        .ab-stat {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid var(--gs-border);
            border-radius: 1rem;
            padding: 1.4rem 1.35rem;
        }

        .ab-stat-value {
            font-size: clamp(1.9rem, 3.4vw, 2.5rem);
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.02em;
            line-height: 1.1;
            margin-bottom: 0.45rem;
        }

        .ab-stat-label {
            font-size: 0.88rem;
            line-height: 1.5;
            color: var(--gs-muted);
            margin-bottom: 0.55rem;
        }

        .ab-stat-source {
            display: inline-block;
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--gs-muted);
        }

        .ab-stats-smallprint {
            margin-top: 1.5rem;
            font-size: 0.78rem;
            line-height: 1.6;
            color: var(--gs-muted);
        }
    </style>
</head>
<body class="gs-page mk-shell mk-resources antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        {{-- ─────────── SUB-HERO ─────────── --}}
        <section class="mk-subhero mk-section ab-hero">
            <div class="mk-container">
                <div class="mk-subhero-grid" style="grid-template-columns:1fr">
                    <div>
                        <span class="mk-eyebrow">{{ $resourceText('About') }}</span>
                        <h1 style="max-width:880px">{!! strtr(e($resourceText('Gym software built for :open_1:everyday operations.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('Gyms Software helps owners and staff manage memberships, payments, entry and classes. Our aim is to make everyday tasks easier to organise, with the information your team needs in one place.') }}</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- ─────────── WHAT WE BUILD ─────────── --}}
        <section class="mk-section" style="padding-top:32px">
            <div class="mk-container">
                <div class="mk-section-head" style="text-align:start;justify-items:start;margin-bottom:32px;max-width:760px">
                    <span class="mk-eyebrow">{{ $resourceText('What we build') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('Manage your gym :open_1:in one place.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                    <p>{{ $resourceText('Connect member records with the tasks your team handles each day. Features, capacity and optional services vary by plan.') }}</p>
                </div>

                <div class="ab-grid ab-grid-3">
                    @foreach($moduleCards as $card)
                        <article class="ab-card">
                            <div class="mk-icon-tile">@include('partials.icons.' . $card['icon'])</div>
                            <h3>{{ $card['title'] }}</h3>
                            <p>{{ $card['body'] }}</p>
                        </article>
                    @endforeach
                </div>

                <p style="margin-top:28px">
                    <a href="{{ $featuresLocalizedUrl }}" class="mk-btn mk-btn-secondary">{{ $resourceText('Browse every feature') }}<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    </a>
                </p>
            </div>
        </section>

        {{-- ─────────── MARKET WE SERVE ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="ab-stats-strip">
                    <span class="mk-eyebrow">{{ $resourceText('The market we serve') }}</span>
                    <h2>{{ $resourceText('Understanding the gyms we serve.') }}</h2>
                    <p>{{ $resourceText('Independent gyms, studios and groups need reliable ways to manage growing member communities. These published UK, European and international figures provide context for the industry.') }}</p>

                    <div class="ab-grid ab-grid-4">
                        @foreach($marketStats as $stat)
                            <div class="ab-stat">
                                <p class="ab-stat-value">{{ $stat['value'] }}</p>
                                <p class="ab-stat-label">{{ $stat['label'] }}</p>
                                <span class="ab-stat-source">{{ $stat['source'] }}</span>
                            </div>
                        @endforeach
                    </div>

                    <p class="ab-stats-smallprint">{{ $resourceText('Sources: ukactive UK Health & Fitness Market Report 2026 (April 2026); EuropeActive/Deloitte European Health & Fitness Market Report 2026 (April 2026); HFA 2025 Fitness Industry Benchmarking Report (September 2025; 2024 data).') }}</p>
                </div>
            </div>
        </section>

        {{-- ─────────── HOW WE DO BUSINESS ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="mk-section-head" style="text-align:start;justify-items:start;margin-bottom:32px;max-width:760px">
                    <span class="mk-eyebrow">{{ $resourceText('How we do business') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('Know what to expect :open_1:before you start.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                    <p>{{ $resourceText('Review pricing, billing options, hardware compatibility and data access before choosing a plan. Our team can help you work through the details.') }}</p>
                </div>

                <div class="ab-grid ab-grid-4">
                    @foreach($principles as $principle)
                        <article class="ab-card">
                            <div class="mk-icon-tile">@include('partials.icons.' . $principle['icon'])</div>
                            <h3>{{ $principle['title'] }}</h3>
                            <p>{{ $principle['body'] }}</p>
                            @if(!empty($principle['link']))
                                <a href="{{ $principle['link']['href'] }}">{{ $principle['link']['label'] }}
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                                </a>
                            @endif
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ─────────── FINAL CTA ─────────── --}}
        <section class="mk-section" id="trial">
            <div class="mk-container">
                <div class="mk-final-card">
                    <span class="mk-eyebrow">{{ $resourceText('Take a closer look') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($resourceText('See how it works :open_1:for your gym.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                    <p>{{ $resourceText('Book a walkthrough with our team or try your chosen plan for 14 days for $13.99 USD. Use the trial to assess the features you need. Cancel before day 14 and pay nothing more.') }}</p>
                    <div class="mk-hero-actions" style="justify-content:center">
                        <x-signup-cta :href="$signupUrl" class="mk-btn mk-btn-primary mk-btn-lg">{{ $resourceText('Start your 14-day trial') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </x-signup-cta>
                        <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-secondary mk-btn-lg">{{ $resourceText('Talk to our team') }}</a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
