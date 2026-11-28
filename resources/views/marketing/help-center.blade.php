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

    $canonicalUrl = route('resources.help-center.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.help-center.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        $resourceText('gym software help center'),
        $resourceText('gym software support'),
        $resourceText('gym direct debit billing help'),
        $resourceText('gym access control setup'),
        $resourceText('gym member app help'),
        $resourceText('gym software GDPR'),
    ];

    $helpCategories = [
        [
            'id' => 'getting-started',
            'icon' => 'send',
            'title' => $resourceText('Getting started'),
            'intro' => $resourceText('Understand the $13.99 USD trial, choose a plan and prepare your gym for launch.'),
            'faqs' => [
                [
                    'q' => $resourceText('How does the 14-day trial work?'),
                    'a' => $resourceText('The trial costs $13.99 USD and gives you 14 days to try your chosen plan. Cancel before day 14 and you pay nothing more. If you continue, your selected plan, billing period and optional add-ons determine the subscription price.'),
                    'link' => ['label' => $resourceText('Compare plans'), 'href' => $pricingLocalizedUrl],
                ],
                [
                    'q' => $resourceText('What does my plan cost after the trial?'),
                    'a' => $resourceText('The monthly subscription is $68 USD for Basic, $337 USD for Scale or $567 USD for Pro. Optional add-ons cost extra. Check the pricing page for included features, plan limits and annual billing options.'),
                    'link' => ['label' => $resourceText('See live USD pricing'), 'href' => $pricingLocalizedUrl],
                ],
                [
                    'q' => $resourceText('Is there a setup fee?'),
                    'a' => $resourceText('Standard onboarding has no setup fee. Larger data migrations or custom infrastructure may need a separate quote, which our team will discuss with you.'),
                ],
                [
                    'q' => $resourceText('How long does it take to set up my first gym?'),
                    'a' => $resourceText('Setup time depends on your member data, payment provider and hardware. Start by adding your gym details and membership plans, connecting payments and inviting staff. Our team can help you plan data migration and device setup.'),
                ],
                [
                    'q' => $resourceText('Can I import members from my current system?'),
                    'a' => $resourceText('Member records can be imported from a CSV file. Before importing, check the required fields and clean up duplicate or outdated records. Payment details and Direct Debit authorisations need a separate migration process, so agree the steps with our team and your payment provider before switching.'),
                ],
                [
                    'q' => $resourceText('Do I have to switch everything on day one?'),
                    'a' => $resourceText('You can introduce the platform in stages. For example, prepare member records first, test your payment setup, then configure classes and access control. Agree a changeover date so staff know which system to use.'),
                ],
            ],
        ],
        [
            'id' => 'billing-direct-debit',
            'icon' => 'credit-card',
            'title' => $resourceText('Billing & Direct Debit'),
            'intro' => $resourceText('Understand recurring payments, failed collections and membership changes.'),
            'faqs' => [
                [
                    'q' => $resourceText('Why use Direct Debit for recurring membership fees?'),
                    'a' => $resourceText('Direct Debit collects payments from a member’s bank account after they authorise it. It avoids interruptions caused by expired or replaced cards, which can help with recurring fees. Collections can still fail, so staff should review payment notifications and follow up when needed.'),
                ],
                [
                    'q' => $resourceText('What is involuntary churn and how do I reduce it?'),
                    'a' => $resourceText('Involuntary churn means losing a member because a payment failed, even though they did not choose to cancel. To reduce it, review failed payments, contact affected members and use the retry options available through your payment provider.'),
                ],
                [
                    'q' => $resourceText('What happens when a payment fails?'),
                    'a' => $resourceText('When the payment provider reports a failure, review the payment status and reason on the member’s record. You can then contact the member and arrange a retry where supported. Apply any access restrictions according to your gym’s membership policy.'),
                ],
                [
                    'q' => $resourceText('Can I freeze or cancel a member\'s billing?'),
                    'a' => $resourceText('You can manage membership freezes and cancellations from the member’s record. Check the effective date, upcoming collections and access status before confirming the change. The result depends on your membership rules and billing setup.'),
                ],
            ],
        ],
        [
            'id' => 'access-control-hardware',
            'icon' => 'fingerprint',
            'title' => $resourceText('Access control & hardware'),
            'intro' => $resourceText('Choose compatible devices and understand how members enter your gym.'),
            'faqs' => [
                [
                    'q' => $resourceText('Which hardware works with Gyms Software?'),
                    'a' => $resourceText('Gyms Software supports compatible turnstiles, fingerprint readers, contactless readers and kiosk devices. Share the make and model of your existing equipment with our team so we can check compatibility and recommend a suitable setup.'),
                    'link' => ['label' => $resourceText('Talk to us about hardware'), 'href' => $contactLocalizedUrl],
                ],
                [
                    'q' => $resourceText('What happens if the internet goes down?'),
                    'a' => $resourceText('Offline access depends on the reader, controller and configuration installed at your gym. During setup, confirm which devices can keep admitting members without a connection and how they record and synchronise check-ins afterwards.'),
                ],
                [
                    'q' => $resourceText('Can members check in without staff at the desk?'),
                    'a' => $resourceText('With a compatible setup, members can check in using a kiosk, PIN, QR code, fingerprint scanner or contactless reader. The options available depend on your plan, add-ons and installed hardware.'),
                ],
                [
                    'q' => $resourceText('Can I restrict access by membership type or time of day?'),
                    'a' => $resourceText('Access permissions can be linked to membership rules. For example, an off-peak membership can have different entry times from a full-access membership. Confirm that your chosen hardware supports the rules you need and test them before launch.'),
                ],
            ],
        ],
        [
            'id' => 'member-app',
            'icon' => 'globe',
            'title' => $resourceText('Member app'),
            'intro' => $resourceText('Branding, member access and payment details. The branded app is an optional add-on; check current availability on the pricing page.'),
            'faqs' => [
                [
                    'q' => $resourceText('Is the member app branded to my gym?'),
                    'a' => $resourceText('The branded member app uses your gym’s name, logo and colours. It is offered as an optional add-on for every plan. Check the pricing page for its current price and availability before including it in your launch plans.'),
                    'link' => ['label' => $resourceText('Check app pricing and availability'), 'href' => $pricingLocalizedUrl],
                ],
                [
                    'q' => $resourceText('What can members do in the app?'),
                    'a' => $resourceText('The member app brings together membership details, supported payment options, class bookings and check-in features. What each member can use depends on your plan, app availability and the services enabled at your gym.'),
                ],
                [
                    'q' => $resourceText('Can members update their own payment details?'),
                    'a' => $resourceText('Members can update payment details using the account options provided by your gym and payment provider. Card updates and Direct Debit changes follow different steps. If a member cannot find the option they need, your front desk can help them arrange the update.'),
                ],
            ],
        ],
        [
            'id' => 'classes-bookings',
            'icon' => 'calendar',
            'title' => $resourceText('Classes & bookings'),
            'intro' => $resourceText('Manage timetables, class capacity and bookings. Class and trainer limits vary by plan; Basic does not include classes.'),
            'faqs' => [
                [
                    'q' => $resourceText('How do members book a class?'),
                    'a' => $resourceText('Members book through the booking options enabled at your gym, such as the member app or a class kiosk. They choose a session from the timetable, subject to available spaces and their membership permissions. Staff can review the booking list from the dashboard.'),
                ],
                [
                    'q' => $resourceText('What happens when a class is full?'),
                    'a' => $resourceText('If you have enabled a waiting list, members can join it when the class reaches capacity. Places are managed according to your waiting-list settings when a space becomes available.'),
                ],
                [
                    'q' => $resourceText('Can I set booking and cancellation rules?'),
                    'a' => $resourceText('Use the class settings to define the booking and cancellation options available to your members. Check which rules your plan supports, and explain your policy clearly before applying restrictions or charges.'),
                ],
                [
                    'q' => $resourceText('Do instructors see their class lists?'),
                    'a' => $resourceText('Instructors with the appropriate permissions can view their sessions and booking lists. Use staff roles to control which other member information they can access.'),
                ],
            ],
        ],
        [
            'id' => 'data-security',
            'icon' => 'lock',
            'title' => $resourceText('Data & security'),
            'intro' => $resourceText('Understand data access, exports, backups and account closure.'),
            'faqs' => [
                [
                    'q' => $resourceText('How is access to member data controlled?'),
                    'a' => $resourceText('Staff roles and permissions control access to member information. Give each person the access they need for their job and review it when their responsibilities change. Our privacy policy explains how we handle personal data.'),
                ],
                [
                    'q' => $resourceText('Can I export my data?'),
                    'a' => $resourceText('You can export member records and supported reports from the dashboard. Check that your exports include the information and date range you need. If you are preparing to move systems, arrange your exports before closing the account.'),
                ],
                [
                    'q' => $resourceText('Is my data backed up?'),
                    'a' => $resourceText('The platform uses automated backups. Contact support if you need to discuss a restore or confirm the backup arrangements for your account. Backups and exports serve different purposes, so save the exports you need before a planned migration.'),
                ],
                [
                    'q' => $resourceText('What happens to member data if I cancel?'),
                    'a' => $resourceText('Export the records you need before closing your account. Contact support to confirm the closure process, including how long data is retained and how deletion requests are handled under the applicable policy.'),
                ],
            ],
        ],
    ];

    $allFaqs = [];
    foreach ($helpCategories as $category) {
        foreach ($category['faqs'] as $faq) {
            $allFaqs[] = $faq;
        }
    }

    $helpJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $resourceText('Help Center — Gyms Software'),
            'url' => $canonicalUrl,
            'description' => $resourceText('Answers on getting started, Direct Debit billing, access control hardware, the member app, classes and bookings, and data security for the Gyms Software platform.'),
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
                ['@type' => 'ListItem', 'position' => 3, 'name' => $resourceText('Help Center'), 'item' => $canonicalUrl],
            ],
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_values(array_map(static function (array $faq): array {
                return [
                    '@type' => 'Question',
                    'name' => (string) $faq['q'],
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => (string) $faq['a'],
                    ],
                ];
            }, $allFaqs)),
        ],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <x-seo-meta
        :title="$resourceText('Help Center | Gyms Software')"
        :description="$resourceText('Answers on getting started, Direct Debit billing, access control hardware, the member app, classes and bookings, and data security for the Gyms Software platform.')"
        :keywords="$keywords"
        image="images/og/help-center.jpg"
        :image-alt="$resourceText('An open help handbook with a question bubble and checkmark')"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$helpJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('resources.help-center.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @include('marketing.partials.page-styles')
    @include('marketing.partials.resource-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <style>
        .hc-hero {
            background: transparent;
        }

        .hc-search-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 0.6rem;
            margin-top: 2rem;
        }

        .hc-search-nav a {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.65rem 1.1rem;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--gs-text);
            background: rgba(255, 255, 255, 0.07);
            border: 1px solid var(--gs-border);
            transition: background 0.2s ease, border-color 0.2s ease, color 0.2s ease;
        }

        .hc-search-nav a:hover {
            background: rgba(16, 185, 129, 0.18);
            border-color: rgba(110, 231, 183, 0.45);
            color: var(--gs-text);
        }

        .hc-search-nav svg {
            flex-shrink: 0;
            opacity: 0.75;
        }

        .hc-category {
            scroll-margin-top: 8rem;
        }

        .hc-card {
            border: 1px solid var(--gs-border);
            background: var(--gs-surface-strong);
            border-radius: 1.25rem;
            padding: 1.75rem;
        }

        .hc-card-head {
            display: flex;
            align-items: flex-start;
            gap: 1rem;
            margin-bottom: 0.35rem;
        }

        .hc-card-head h2 {
            font-size: 1.35rem;
            font-weight: 800;
            color: var(--gs-text);
            letter-spacing: -0.01em;
            margin-bottom: 0.25rem;
        }

        .hc-card-head p {
            font-size: 0.92rem;
            color: var(--gs-muted);
        }

        .hc-faq {
            margin-top: 1.25rem;
            display: flex;
            flex-direction: column;
            gap: 0.65rem;
        }

        .hc-faq details {
            border: 1px solid var(--gs-border);
            border-radius: 0.85rem;
            background: var(--gs-bg-soft);
            overflow: hidden;
            transition: border-color 0.2s ease, background 0.2s ease;
        }

        .hc-faq details[open] {
            border-color: rgba(16, 185, 129, 0.4);
            background: var(--gs-surface-strong);
        }

        .hc-faq summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 0.95rem 1.15rem;
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--gs-text);
            cursor: pointer;
            list-style: none;
            user-select: none;
        }

        .hc-faq summary::-webkit-details-marker {
            display: none;
        }

        .hc-faq summary::after {
            content: "";
            flex-shrink: 0;
            width: 0.55rem;
            height: 0.55rem;
            border-right: 2px solid var(--gs-muted);
            border-bottom: 2px solid var(--gs-muted);
            transform: rotate(45deg);
            transition: transform 0.2s ease;
            margin-right: 0.15rem;
        }

        .hc-faq details[open] summary::after {
            transform: rotate(-135deg);
        }

        .hc-faq-body {
            padding: 0 1.15rem 1.05rem;
            font-size: 0.92rem;
            line-height: 1.65;
            color: var(--gs-muted);
        }

        .hc-faq-body a {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            margin-top: 0.55rem;
            font-weight: 700;
            color: var(--gs-accent-2);
        }

        .hc-faq-body a:hover {
            text-decoration: underline;
        }

        .hc-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1.5rem;
        }

        @media (min-width: 1024px) {
            .hc-grid {
                grid-template-columns: 1fr 1fr;
            }
        }

        .hc-cta-band {
            background:
                radial-gradient(700px 340px at 10% 0%, rgba(16,185,129,0.28), transparent 60%),
                radial-gradient(700px 340px at 90% 100%, rgba(37,99,235,0.35), transparent 65%),
                linear-gradient(135deg, var(--gs-bg-soft), var(--gs-surface-strong));
            border-radius: 1.5rem;
            padding: 2.75rem 2rem;
            text-align: center;
        }

        .hc-cta-band h2 {
            color: var(--gs-text);
            font-size: clamp(1.6rem, 3vw, 2.2rem);
            font-weight: 800;
            letter-spacing: -0.02em;
            margin-bottom: 0.75rem;
        }

        .hc-cta-band p {
            color: var(--gs-muted);
            max-width: 560px;
            margin: 0 auto 1.75rem;
        }

        .hc-cta-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 0.85rem;
        }

        .hc-cta-secondary {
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

        .hc-cta-secondary:hover {
            background: rgba(255, 255, 255, 0.08);
            border-color: var(--gs-border);
        }
    </style>
</head>
<body class="gs-page mk-shell mk-resources antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')

    <main class="mk-page">
        {{-- ─────────── SUB-HERO ─────────── --}}
        <section class="mk-subhero mk-section hc-hero">
            <div class="mk-container">
                <div class="mk-subhero-grid" style="grid-template-columns:1fr">
                    <div>
                        <span class="mk-eyebrow">{{ $resourceText('Help Center') }}</span>
                        <h1 style="max-width:880px">{!! strtr(e($resourceText('Answers to your questions :open_1:about Gyms Software.:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                        <p class="mk-lede" style="max-width:660px">{{ $resourceText('Find help with setup, subscriptions, payments, access control and member services. Choose a topic below or contact our team for help with your account.') }}</p>

                        <nav class="hc-search-nav" aria-label="{{ $resourceText('Help categories') }}">
                            @foreach($helpCategories as $category)
                                <a href="#{{ $category['id'] }}">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                                    {{ $category['title'] }}
                                </a>
                            @endforeach
                        </nav>
                    </div>
                </div>
            </div>
        </section>

        {{-- ─────────── CATEGORY GRID ─────────── --}}
        <section class="mk-section" style="padding-top:32px">
            <div class="mk-container">
                <div class="hc-grid">
                    @foreach($helpCategories as $category)
                        <article class="hc-card hc-category" id="{{ $category['id'] }}">
                            <div class="hc-card-head">
                                <div class="mk-icon-tile">@include('partials.icons.' . $category['icon'])</div>
                                <div>
                                    <h2>{{ $category['title'] }}</h2>
                                    <p>{{ $category['intro'] }}</p>
                                </div>
                            </div>

                            <div class="hc-faq">
                                @foreach($category['faqs'] as $faq)
                                    <details>
                                        <summary>{{ $faq['q'] }}</summary>
                                        <div class="hc-faq-body">
                                            {{ $faq['a'] }}
                                            @if(!empty($faq['link']))
                                                <br>
                                                <a href="{{ $faq['link']['href'] }}">{{ $faq['link']['label'] }}
                                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                                                </a>
                                            @endif
                                        </div>
                                    </details>
                                @endforeach
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ─────────── STILL STUCK CTA ─────────── --}}
        <section class="mk-section">
            <div class="mk-container">
                <div class="hc-cta-band">
                    <span class="mk-eyebrow" style="color:var(--resource-good)">{{ $resourceText('Need more help?') }}</span>
                    <h2>{{ $resourceText('Get help with your gym’s setup.') }}</h2>
                    <p>{{ $resourceText('Tell us what you are trying to do and where you need help. Our team can explain the next steps or arrange an online walkthrough.') }}</p>
                    <div class="hc-cta-actions">
                        <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-primary mk-btn-lg">{{ $resourceText('Contact support') }}<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </a>
                        <a href="{{ $contactLocalizedUrl }}" class="hc-cta-secondary">{{ $resourceText('Book a walkthrough') }}</a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    @include('marketing.partials.footer')
</body>
</html>
