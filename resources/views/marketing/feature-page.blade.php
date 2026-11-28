@php
    // Shared layout for the per-feature marketing detail pages.
    // A child view defines $featurePage in an @php block, then
    // @extends('marketing.feature-page'). Contract:
    //
    // $featurePage = [
    //     'slug'         => 'access-control',              // required — route + anchor id
    //     'seo' => [                                       // required
    //         'title'       => '...',                      // <title> via x-seo-meta
    //         'description' => '...',
    //         'keywords'    => ['...'],                    // optional
    //         'image'       => 'images/og-banner.jpg',     // optional
    //         'imageAlt'    => '...',                      // optional
    //     ],
    //     'hero' => [                                      // required
    //         'eyebrow'   => '...',
    //         'title'     => '...',                        // plain text before the highlight
    //         'highlight' => '...',                        // rendered inside .mk-gradient span
    //         'lede'      => '...',
    //     ],
    //     'stats' => [                                     // required, 3-5 items
    //         ['value' => '4', 'label' => 'sign-in methods'],
    //     ],
    //     'sections' => [                                  // required — alternating capability blocks
    //         [
    //             'eyebrow'  => '...',
    //             'title'    => '...',
    //             'body'     => '...',
    //             'bullets'  => ['...'],                   // optional checklist
    //             'image'    => 'images/iron-paradise/kiosk-signin.jpg', // optional, passed to asset()
    //             'imageAlt' => '...',                     // optional
    //         ],
    //     ],
    //     'workflow' => [                                  // optional numbered-steps strip
    //         'eyebrow' => '...', 'title' => '...',        // optional heading
    //         'steps'   => [ ['time' => 'Step 1', 'title' => '...', 'body' => '...'] ],
    //     ],
    //     'integrations' => [                              // optional pill chips row
    //         'label' => '...', 'items' => ['Stripe', '...'],
    //     ],
    //     'faqs' => [ ['q' => '...', 'a' => '...'] ],      // optional — emits FAQPage JSON-LD
    //     'finalCta' => [                                  // optional — defaults below
    //         'eyebrow' => '...', 'title' => '...', 'highlight' => '...', 'body' => '...',
    //     ],
    // ];

    $page = $featurePage ?? [];
    $slug = (string) ($page['slug'] ?? '');
    $seo = $page['seo'] ?? [];
    $hero = $page['hero'] ?? [];
    $stats = $page['stats'] ?? [];
    $sections = $page['sections'] ?? [];
    $workflow = $page['workflow'] ?? null;
    $integrations = $page['integrations'] ?? null;
    $faqs = $page['faqs'] ?? [];
    $finalCta = $page['finalCta'] ?? [];

    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment]);
    $featuresLocalizedUrl = route('features.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register');

    // The 14-day trial commitment payment, priced per currency the same way
    // checkout charges it, so this page and the pricing page never disagree.
    $trialCommitmentLabel = \App\Support\Billing\OnboardingCommitmentFee::label($pricingCurrency ?? null);

    $canonicalUrl = route('features.' . $slug . '.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('features.' . $slug . '.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $pageTitle = (string) ($seo['title'] ?? ($hero['title'] ?? 'Feature'));

    // Central map of every feature detail page. Drives the "related features"
    // grid on all nine pages — the current page is excluded automatically.
    $featurePages = [
        'membership-management' => [
            'icon' => 'dumbbell',
            'title' => 'Membership management',
            'teaser' => 'Plans, freezes, renewals and proration — the membership lifecycle in one place.',
        ],
        'branded-mobile-app' => [
            'icon' => 'globe',
            'title' => 'Branded mobile app',
            'teaser' => 'Your name and logo on iOS and Android. Members book, pay and check in.',
        ],
        'class-scheduling' => [
            'icon' => 'calendar',
            'title' => 'Class scheduling',
            'teaser' => 'Recurring timetables, waitlists, credits and instructor rotas.',
        ],
        'member-crm' => [
            'icon' => 'users',
            'title' => 'Member CRM',
            'teaser' => 'One profile per member: enquiry, agreement, payments and attendance.',
        ],
        'staff-management' => [
            'icon' => 'building',
            'title' => 'Staff management',
            'teaser' => 'Roles, permissions, rotas and payroll-ready instructor hours.',
        ],
        'access-control' => [
            'icon' => 'lock',
            'title' => 'Access control',
            'teaser' => 'PIN, QR, fingerprint and RFID entry with photo verification at the door.',
        ],
        'billing-and-payments' => [
            'icon' => 'credit-card',
            'title' => 'Billing & payments',
            'teaser' => 'Stripe and GoCardless subscriptions with automatic failed-payment retries.',
        ],
        'reports' => [
            'icon' => 'chart-line',
            'title' => 'Reports',
            'teaser' => 'MRR, churn, class fill and payment recovery — in 10 minutes between sessions.',
        ],
        'multi-location' => [
            'icon' => 'buildings',
            'title' => 'Multi-location',
            'teaser' => 'Linked gyms, shared members and one dashboard across every site.',
        ],
    ];

    $relatedFeaturePages = array_filter(
        $featurePages,
        static fn (string $key): bool => $key !== $slug,
        ARRAY_FILTER_USE_KEY
    );

    $breadcrumbJsonLd = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $homeLocalizedUrl],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Features', 'item' => $featuresLocalizedUrl],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $pageTitle, 'item' => $canonicalUrl],
        ],
    ];

    $featureJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $pageTitle,
            'url' => $canonicalUrl,
            'description' => (string) ($seo['description'] ?? ''),
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Gym Software',
                'url' => $homeLocalizedUrl,
            ],
        ],
        $breadcrumbJsonLd,
    ];

    if (count($faqs) > 0) {
        $featureJsonLd[] = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_values(array_map(static function (array $faq): array {
                return [
                    '@type' => 'Question',
                    'name' => (string) ($faq['q'] ?? ''),
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => (string) ($faq['a'] ?? ''),
                    ],
                ];
            }, $faqs)),
        ];
    }

    $activeNav = 'features';
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <x-seo-meta
        :title="$pageTitle"
        :description="$seo['description'] ?? ''"
        :keywords="$seo['keywords'] ?? []"
        :image="$seo['image'] ?? 'images/og-banner.jpg'"
        :imageAlt="$seo['imageAlt'] ?? $pageTitle"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$featureJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('features.' . $slug . '.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

</head>
<body class="gs-page mk-shell antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        {{-- ─────────── HERO ─────────── --}}
        <section class="mk-section fp-hero">
            <div class="mk-container">
                <nav class="fp-breadcrumbs" aria-label="Breadcrumb">
                    <a href="{{ $homeLocalizedUrl }}">Home</a>
                    <span aria-hidden="true">/</span>
                    <a href="{{ $featuresLocalizedUrl }}">Features</a>
                    <span aria-hidden="true">/</span>
                    <span>{{ $pageTitle }}</span>
                </nav>
                <div class="fp-hero-copy">
                    <span class="mk-eyebrow">{{ $hero['eyebrow'] ?? 'Feature' }}</span>
                    <h1 class="fp-hero-title">{{ $hero['title'] ?? '' }} <span class="mk-gradient">{{ $hero['highlight'] ?? '' }}</span></h1>
                    <p class="mk-lede">{{ $hero['lede'] ?? '' }}</p>
                    <div class="mk-hero-actions">
                        <a href="{{ $signupUrl }}" class="mk-btn mk-btn-primary">Start 14-day trial
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </a>
                        <a href="{{ $pricingLocalizedUrl }}" class="mk-btn mk-btn-secondary">See pricing</a>
                    </div>
                </div>
            </div>
        </section>

        {{-- ─────────── FAST FACTS STRIP ─────────── --}}
        @if(count($stats) > 0)
            <section class="mk-section fp-stats-section" aria-label="Fast facts">
                <div class="mk-container">
                    <div class="fp-stats-grid">
                        @foreach($stats as $stat)
                            <div class="fp-stat">
                                <span class="fp-stat-value">{{ $stat['value'] ?? '' }}</span>
                                <span class="fp-stat-label">{{ $stat['label'] ?? '' }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- ─────────── CAPABILITY SECTIONS ─────────── --}}
        @foreach($sections as $i => $section)
            <section class="mk-section fp-capability" id="fp-{{ $slug }}-{{ $i + 1 }}">
                <div class="mk-container">
                    <div class="fp-capability-grid{{ !empty($section['image']) && $i % 2 === 1 ? ' fp-capability-grid-flip' : '' }}">
                        <div class="fp-capability-copy">
                            <span class="mk-eyebrow">{{ $section['eyebrow'] ?? '' }}</span>
                            <h2 class="mk-h2 fp-capability-title">{{ $section['title'] ?? '' }}</h2>
                            <p class="fp-capability-body">{{ $section['body'] ?? '' }}</p>
                            @if(!empty($section['bullets']))
                                <ul class="fp-checklist">
                                    @foreach($section['bullets'] as $bullet)
                                        <li>
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                            <span>{{ $bullet }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                        @if(!empty($section['image']))
                            <figure class="fp-capability-media">
                                <img src="{{ asset($section['image']) }}" alt="{{ $section['imageAlt'] ?? ($section['title'] ?? '') }}" loading="lazy">
                            </figure>
                        @endif
                    </div>
                </div>
            </section>
        @endforeach

        {{-- ─────────── WORKFLOW STRIP ─────────── --}}
        @if(!empty($workflow['steps']))
            <section class="mk-section fp-workflow-section">
                <div class="mk-container">
                    @if(!empty($workflow['title']))
                        <div class="mk-section-head">
                            @if(!empty($workflow['eyebrow']))
                                <span class="mk-eyebrow">{{ $workflow['eyebrow'] }}</span>
                            @endif
                            <h2 class="mk-h2">{{ $workflow['title'] }}</h2>
                        </div>
                    @endif
                    <ol class="fp-workflow-grid">
                        @foreach($workflow['steps'] as $stepIndex => $step)
                            <li class="fp-workflow-step">
                                <span class="fp-workflow-number">{{ $stepIndex + 1 }}</span>
                                @if(!empty($step['time']))
                                    <span class="fp-workflow-time">{{ $step['time'] }}</span>
                                @endif
                                <h3>{{ $step['title'] ?? '' }}</h3>
                                <p>{{ $step['body'] ?? '' }}</p>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </section>
        @endif

        {{-- ─────────── INTEGRATIONS CHIPS ─────────── --}}
        @if(!empty($integrations['items']))
            <section class="mk-section fp-integrations-section">
                <div class="mk-container">
                    <div class="fp-integrations">
                        @if(!empty($integrations['label']))
                            <span class="fp-integrations-label">{{ $integrations['label'] }}</span>
                        @endif
                        <div class="fp-integrations-chips">
                            @foreach($integrations['items'] as $item)
                                <span class="fp-chip">{{ $item }}</span>
                            @endforeach
                        </div>
                    </div>
                </div>
            </section>
        @endif

        {{-- ─────────── FAQ ─────────── --}}
        @if(count($faqs) > 0)
            <section class="mk-section fp-faq-section" id="fp-{{ $slug }}-faq">
                <div class="mk-container">
                    <div class="mk-section-head">
                        <span class="mk-eyebrow">FAQ</span>
                        <h2 class="mk-h2">Common questions</h2>
                    </div>
                    <div class="fp-faq-list">
                        @foreach($faqs as $faq)
                            <details class="fp-faq">
                                <summary>{{ $faq['q'] ?? '' }}</summary>
                                <p>{{ $faq['a'] ?? '' }}</p>
                            </details>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- ─────────── RELATED FEATURES ─────────── --}}
        <section class="mk-section fp-related-section">
            <div class="mk-container">
                <div class="mk-section-head">
                    <span class="mk-eyebrow">Keep exploring</span>
                    <h2 class="mk-h2">The rest of the platform</h2>
                </div>
                <div class="fp-related-grid">
                    @foreach($relatedFeaturePages as $relatedSlug => $related)
                        <a href="{{ route('features.' . $relatedSlug . '.localized', ['locale' => $currentLocaleSegment]) }}" class="fp-related-card">
                            <span class="mk-icon-tile">@include('partials.icons.' . $related['icon'])</span>
                            <span class="fp-related-title">{{ $related['title'] }}</span>
                            <span class="fp-related-teaser">{{ $related['teaser'] }}</span>
                            <span class="fp-related-arrow" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </span>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ─────────── FINAL CTA ─────────── --}}
        <section class="mk-section" id="trial">
            <div class="mk-container">
                <div class="mk-final-card feat-final-card">
                    <svg class="feat-final-rings" viewBox="0 0 800 400" aria-hidden="true" preserveAspectRatio="xMidYMid slice">
                        <defs>
                            <radialGradient id="fpRingGlow" cx="50%" cy="50%" r="50%">
                                <stop offset="0%" stop-color="#60a5fa" stop-opacity="0.18"/>
                                <stop offset="100%" stop-color="#60a5fa" stop-opacity="0"/>
                            </radialGradient>
                        </defs>
                        <g stroke="rgba(96,165,250,0.18)" fill="none" stroke-width="1">
                            <ellipse cx="120" cy="240" rx="200" ry="60" transform="rotate(-18 120 240)"/>
                            <ellipse cx="140" cy="260" rx="160" ry="46" transform="rotate(-18 140 260)"/>
                            <ellipse cx="160" cy="280" rx="120" ry="34" transform="rotate(-18 160 280)"/>
                        </g>
                        <g stroke="rgba(96,165,250,0.16)" fill="none" stroke-width="1">
                            <ellipse cx="680" cy="160" rx="180" ry="56" transform="rotate(20 680 160)"/>
                            <ellipse cx="700" cy="140" rx="140" ry="42" transform="rotate(20 700 140)"/>
                            <ellipse cx="720" cy="120" rx="100" ry="30" transform="rotate(20 720 120)"/>
                        </g>
                        <g fill="#65a9ff" opacity="0.6">
                            <path d="M 120 110 l 4 -10 l 4 10 l 10 4 l -10 4 l -4 10 l -4 -10 l -10 -4 z"/>
                            <path d="M 660 320 l 3 -8 l 3 8 l 8 3 l -8 3 l -3 8 l -3 -8 l -8 -3 z"/>
                            <path d="M 200 320 l 3 -7 l 3 7 l 7 3 l -7 3 l -3 7 l -3 -7 l -7 -3 z"/>
                        </g>
                    </svg>
                    <div class="feat-final-content">
                        <span class="mk-eyebrow">{{ $finalCta['eyebrow'] ?? 'Every module included' }}</span>
                        <h2 class="mk-h2">{{ $finalCta['title'] ?? 'Try this feature' }} <span class="mk-gradient">{{ $finalCta['highlight'] ?? 'for ' . $trialCommitmentLabel . '.' }}</span></h2>
                        <p>{{ $finalCta['body'] ?? $trialCommitmentLabel . ' for 14 days. Use every feature on this page, test the full workflow, and cancel the subscription if you no longer need it.' }}</p>
                        <a href="{{ $signupUrl }}" class="mk-btn mk-btn-primary mk-btn-lg">Start 14-day trial
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
