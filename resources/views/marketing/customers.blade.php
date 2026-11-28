@php
    $customerCopy = __('customers-page.text');
    $customerText = static function (string $text, array $replace = []) use ($customerCopy): string {
        $translated = is_array($customerCopy) ? ($customerCopy[$text] ?? $text) : $text;
        return strtr($translated, array_combine(array_map(static fn ($key) => ':'.$key, array_keys($replace)), array_values($replace)));
    };

    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment]);
    $featuresLocalizedUrl = route('features.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register');

    $canonicalUrl = route('customers.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('customers.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        $customerText('gym software customers'),
        $customerText('gym management software reviews'),
        $customerText('boutique studio software'),
        $customerText('multi-site gym platform'),
    ];

    $featuredStory = [
        'quote' => $customerText('Reception stops juggling a payments tab, an attendance tab and a notebook of follow-ups. When a member walks in, the team can see their status, notes and next action in seconds.'),
        'bullet' => $customerText('Member records, check-ins, billing and follow-ups now sit in the same place.'),
        'image' => asset('assets/images/hero/luxury-gym-interior-05.jpg'),
    ];

    $workflowCards = [
        [
            'icon' => 'users',
            'id' => 'independent-gym',
            'title' => $customerText('Independent gym'),
            'lead' => $customerText('For owners who still see every payment, member issue and front-desk handover.'),
            'quote' => $customerText('The daily chase for who paid, who checked in and who needs a call moves out of notebooks and into the dashboard.'),
            'bullets' => [
                ['title' => $customerText('One profile per member'), 'body' => $customerText('Check-ins, notes, billing and documents together.')],
                ['title' => $customerText('Cleaner front desk'), 'body' => $customerText('Staff can see what needs action today.')],
            ],
        ],
        [
            'icon' => 'calendar',
            'id' => 'boutique-studio',
            'title' => $customerText('Boutique studio'),
            'lead' => $customerText('For class-led gyms where bookings, credits and member experience matter.'),
            'quote' => $customerText('Bookings, waitlists, credits and no-shows sit on one screen instead of three.'),
            'bullets' => [
                ['title' => $customerText('Classes connected'), 'body' => $customerText('Bookings, capacity and attendance in one flow.')],
                ['title' => $customerText('Follow-ups faster'), 'body' => $customerText('Inactive members are easier to spot.')],
            ],
        ],
        [
            'icon' => 'buildings',
            'id' => 'multi-location-gym',
            'title' => $customerText('Multi-location gym'),
            'lead' => $customerText('For operators who need each site to run locally while head office sees the full picture.'),
            'quote' => $customerText('Site managers keep day-to-day control. Head office sees what happened at each location without waiting for an export.'),
            'bullets' => [
                ['title' => $customerText('Site visibility'), 'body' => $customerText('Compare locations without separate logins.')],
                ['title' => $customerText('Shared standards'), 'body' => $customerText('Templates, reports and access rules stay consistent.')],
            ],
        ],
        [
            'icon' => 'dumbbell',
            'id' => 'strength-conditioning',
            'title' => $customerText('Strength & conditioning'),
            'lead' => $customerText('For coaching-led facilities that track programmes, attendance and athlete progress.'),
            'quote' => $customerText('Coaches see who attended, what each athlete is booked into and what needs following up.'),
            'bullets' => [
                ['title' => $customerText('Programme flow'), 'body' => $customerText('Sessions, bookings and attendance linked together.')],
                ['title' => $customerText('Coach visibility'), 'body' => $customerText('Notes and member status stay easy to find.')],
            ],
        ],
    ];

    $customersJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $customerText('Customer stories — Gyms Software'),
            'url' => $canonicalUrl,
            'description' => $customerText('What changes when a gym moves check-ins, member records, billing, classes and follow-ups onto gyms.software.'),
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'mainEntity' => [
                '@type' => 'ItemList',
                'itemListElement' => array_values(array_map(static function (array $card, int $index): array {
                    return [
                        '@type' => 'ListItem',
                        'position' => $index + 1,
                        'name' => (string) ($card['title'] ?? ''),
                        'description' => (string) ($card['lead'] ?? ''),
                    ];
                }, $workflowCards, array_keys($workflowCards))),
            ],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $customerText('Home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $customerText('Customers'), 'item' => $canonicalUrl],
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
        :title="$customerText('Customer Stories | Gyms Software')"
        :description="$customerText('What changes when a gym moves check-ins, member records, billing, classes and follow-ups onto gyms.software.')"
        :keywords="$keywords"
        image="images/og/customers.jpg"
        :image-alt="$customerText('A gym reception desk and connected member cards illustrating gym and studio workflows')"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$customersJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('customers.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style @cspNonce>
        .mk-shell .cust-final-body,
        .mk-shell .cust-final-note { text-align: start; }
        .mk-shell .cust-hero-this-week { margin-left: 0; margin-inline-start: auto; }
        .mk-shell .cust-hero-rail { border-right: 0; border-inline-end: 1px solid rgba(255, 255, 255, 0.05); }
        .mk-shell :is(.cust-hero-metric-value, .cust-hero-metric-delta, .cust-hero-revenue-value, .cust-hero-gauge-value, .cust-hero-top-classes strong) { direction: ltr; unicode-bidi: isolate; }
    </style>
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
</head>
<body class="gs-page mk-shell antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        {{-- ─────────── HERO ─────────── --}}
        <section class="mk-section cust-hero cust-hero-v2">
            <div class="mk-container">
                <div class="cust-hero-grid">
                    <div class="cust-hero-copy">
                        <span class="mk-eyebrow">{{ $customerText('Customer stories') }}</span>
                        <h1 class="cust-hero-title">{!! strtr(e($customerText('What changes when a gym :open_1:moves onto gyms.software.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede">{{ $customerText('Check-ins, member records, billing, classes and follow-ups stop being scattered across tabs, notebooks and spreadsheets.') }}</p>
                        <div class="mk-hero-actions">
                            <a href="#featured" class="mk-btn mk-btn-primary">{{ $customerText('Read the stories') }}<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </a>
                            <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-secondary">{{ $customerText('Book a walkthrough') }}</a>
                        </div>
                    </div>

                    <div class="cust-hero-art" aria-hidden="true">
                        <div class="cust-hero-laptop">
                            <div class="cust-hero-laptop-bar">
                                <span class="cust-hero-dots"><i></i><i></i><i></i></span>
                                <span class="cust-hero-this-week">{{ $customerText('This week') }}</span>
                                <span class="cust-hero-pill">{{ $customerText('Add check-in') }}</span>
                            </div>
                            <div class="cust-hero-dashboard">
                                <aside class="cust-hero-rail">
                                    <span class="cust-rail-logo">@include('partials.icons.dumbbell')</span>
                                    <span class="is-active">@include('partials.icons.chart-line')</span>
                                    <span>@include('partials.icons.users')</span>
                                    <span>@include('partials.icons.heart-pulse')</span>
                                    <span>@include('partials.icons.credit-card')</span>
                                    <span>@include('partials.icons.calendar')</span>
                                    <span>@include('partials.icons.chart-line')</span>
                                    <span>@include('partials.icons.send')</span>
                                    <span>@include('partials.icons.settings')</span>
                                </aside>
                                <div class="cust-hero-main">
                                    <div class="cust-hero-head">
                                        <p class="cust-hero-title-sm">{{ $customerText('Dashboard') }}</p>
                                    </div>
                                    <div class="cust-hero-metrics">
                                        <div>
                                            <p class="cust-hero-metric-label">{{ $customerText('Check-ins') }}</p>
                                            <p class="cust-hero-metric-value">436</p>
                                            <p class="cust-hero-metric-delta">+18%</p>
                                            <p class="cust-hero-metric-sub">{{ $customerText('vs last week') }}</p>
                                        </div>
                                        <div>
                                            <p class="cust-hero-metric-label">{{ $customerText('Failed payments') }}</p>
                                            <p class="cust-hero-metric-value">12</p>
                                            <p class="cust-hero-metric-delta">+2</p>
                                            <p class="cust-hero-metric-sub">{{ $customerText('to review') }}</p>
                                        </div>
                                        <div>
                                            <p class="cust-hero-metric-label">{{ $customerText('New leads') }}</p>
                                            <p class="cust-hero-metric-value">38</p>
                                            <p class="cust-hero-metric-delta">+27%</p>
                                            <p class="cust-hero-metric-sub">{{ $customerText('this week') }}</p>
                                        </div>
                                        <div>
                                            <p class="cust-hero-metric-label">{{ $customerText('Classes at capacity') }}</p>
                                            <p class="cust-hero-metric-value">6</p>
                                            <p class="cust-hero-metric-delta">+1</p>
                                            <p class="cust-hero-metric-sub">{{ $customerText('today') }}</p>
                                        </div>
                                    </div>
                                    <div class="cust-hero-panels">
                                        <div class="cust-hero-revenue">
                                            <p class="cust-hero-metric-label">{{ $customerText('Revenue') }}</p>
                                            <p class="cust-hero-revenue-value">£12,430</p>
                                            <p class="cust-hero-revenue-delta">{{ $customerText('+:percent% vs last week', ['percent' => 14]) }}</p>
                                            <svg viewBox="0 0 320 90" class="cust-hero-chart" role="img" aria-label="{{ $customerText('Revenue trend') }}">
                                                <defs>
                                                    <linearGradient id="custHeroChart" x1="0" x2="0" y1="0" y2="1">
                                                        <stop offset="0%" stop-color="#006bff" stop-opacity=".45" />
                                                        <stop offset="100%" stop-color="#006bff" stop-opacity="0" />
                                                    </linearGradient>
                                                </defs>
                                                <path d="M0 72 L34 60 L68 58 L100 46 L132 50 L168 38 L200 42 L238 28 L272 22 L300 14 L320 8 L320 90 L0 90 Z" fill="url(#custHeroChart)" />
                                                <path d="M0 72 L34 60 L68 58 L100 46 L132 50 L168 38 L200 42 L238 28 L272 22 L300 14 L320 8" fill="none" stroke="#006bff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
                                            </svg>
                                        </div>
                                        <div class="cust-hero-active">
                                            <p class="cust-hero-metric-label">{{ $customerText('Active members') }}</p>
                                            <div class="cust-hero-gauge">
                                                <svg viewBox="0 0 80 80">
                                                    <circle cx="40" cy="40" r="32" stroke="rgba(96,165,250,0.16)" stroke-width="8" fill="none"/>
                                                    <circle cx="40" cy="40" r="32" stroke="#006bff" stroke-width="8" fill="none" stroke-dasharray="160" stroke-dashoffset="40" transform="rotate(-90 40 40)" stroke-linecap="round"/>
                                                </svg>
                                                <div class="cust-hero-gauge-value">
                                                    <strong>2,842</strong>
                                                    <em>+8%</em>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="cust-hero-activity">
                                        <p class="cust-hero-metric-label">{{ $customerText('Recent activity') }}</p>
                                        <ul>
                                            <li><span class="cust-hero-dot"></span><strong>{{ $customerText(':member checked in', ['member' => 'Sarah Mitchell']) }}</strong><em>{{ $customerText('2m ago') }}</em></li>
                                            <li><span class="cust-hero-dot is-warn"></span><strong>{{ $customerText('Direct debit failed - :member', ['member' => 'James Parker']) }}</strong><em>{{ $customerText('10m ago') }}</em></li>
                                            <li><span class="cust-hero-dot is-ok"></span><strong>{{ $customerText('New lead - Website enquiry') }}</strong><em>{{ $customerText('22m ago') }}</em></li>
                                        </ul>
                                        <div class="cust-hero-top-classes">
                                            <p class="cust-hero-metric-label">{{ $customerText('Top classes') }}</p>
                                            <ul>
                                                <li><span>{{ $customerText('Strength') }}</span><strong>24 / 24</strong></li>
                                                <li><span>HIIT</span><strong>20 / 20</strong></li>
                                                <li><span>{{ $customerText('Boxing') }}</span><strong>16 / 22</strong></li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </section>

        {{-- ─────────── WORKFLOW NAVIGATION ─────────── --}}
        <section class="mk-section cust-filters-section" style="padding-top:0">
            <div class="mk-container">
                <nav class="cust-filters" aria-label="{{ $customerText('Gym workflows') }}">
                    @foreach($workflowCards as $card)
                        <a class="cust-filter" href="#workflow-{{ $card['id'] }}">{{ $card['title'] }}</a>
                    @endforeach
                </nav>
            </div>
        </section>

        {{-- ─────────── FEATURED STORY ─────────── --}}
        <section class="mk-section cust-featured-section" id="featured" style="padding-top:24px">
            <div class="mk-container">
                <article class="cust-featured">
                    <div class="cust-featured-photo" role="img" aria-label="{{ $customerText('Gym interior') }}" style="background-image:url('{{ $featuredStory['image'] }}')"></div>
                    <div class="cust-featured-body">
                        <span class="mk-eyebrow">{{ $customerText('What this looks like') }}</span>
                        <p class="cust-featured-quote">
                            {{ $featuredStory['quote'] }}
                        </p>
                        <div class="cust-featured-bullet">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>{{ $featuredStory['bullet'] }}</span>
                        </div>
                    </div>
                </article>
            </div>
        </section>

        {{-- ─────────── CUSTOMER WORKFLOWS ─────────── --}}
        <section class="mk-section cust-workflows-section">
            <div class="mk-container">
                <div class="mk-section-head" style="margin-bottom:32px">
                    <span class="mk-eyebrow">{{ $customerText('Customer workflows') }}</span>
                    <h2 class="mk-h2">{!! strtr(e($customerText('How different gyms :open_1:use gyms.software.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                    <p>{{ $customerText('Different gyms switch on different modules first. The pattern is the same: fewer manual checks, cleaner member records and a front desk that can answer a question without leaving the screen.') }}</p>
                </div>

                <div class="cust-workflow-grid">
                    @foreach($workflowCards as $card)
                        <article class="cust-workflow" id="workflow-{{ $card['id'] }}">
                            <div class="cust-workflow-head">
                                <span class="mk-icon-tile">@include('partials.icons.' . $card['icon'])</span>
                                <div>
                                    <h3>{{ $card['title'] }}</h3>
                                    <p class="cust-workflow-lead">{{ $card['lead'] }}</p>
                                </div>
                            </div>
                            <p class="cust-workflow-quote">{{ $card['quote'] }}</p>
                            <ul class="cust-workflow-bullets">
                                @foreach($card['bullets'] as $b)
                                    <li>
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                        <div>
                                            <strong>{{ $b['title'] }}</strong>
                                            <span>{{ $b['body'] }}</span>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ─────────── FINAL CTA ─────────── --}}
        <section class="mk-section" id="trial">
            <div class="mk-container">
                <div class="mk-final-card cust-final-card">
                    <div class="cust-final-icon" aria-hidden="true">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="16" y1="2" x2="16" y2="6"/></svg>
                    </div>
                    <div class="cust-final-body">
                        <span class="mk-eyebrow">{{ $customerText('Switching to gyms.software') }}</span>
                        <h2 class="mk-h2">{!! strtr(e($customerText('Switch to gyms.software :open_1:without closing the front desk.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h2>
                        <p>{{ $customerText('Import members, set up payment methods, connect kiosks and keep your current process running while gyms.software is prepared for launch.') }}</p>
                    </div>
                    <div class="cust-final-actions">
                        <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-primary mk-btn-lg">{{ $customerText('Plan your switch') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </a>
                        <p class="cust-final-note">{{ $customerText('Start with a walkthrough of your current setup.') }}</p>
                    </div>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
