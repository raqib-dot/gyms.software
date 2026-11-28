@php
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));

    $marketingPageKey = $marketingPageKey ?? 'solutions';
    $localizedRouteNames = [
        'solutions' => 'solutions.localized',
        'features' => 'features.localized',
        'customers' => 'customers.localized',
        'resources' => 'resources.localized',
    ];

    $navLinks = [
        ['label' => 'Solutions', 'url' => route('solutions.localized', ['locale' => $currentLocaleSegment])],
        ['label' => 'Features', 'url' => route('features.localized', ['locale' => $currentLocaleSegment])],
        ['label' => 'Pricing', 'url' => route('pricing.localized', ['locale' => $currentLocaleSegment])],
        ['label' => 'Customers', 'url' => route('customers.localized', ['locale' => $currentLocaleSegment])],
        ['label' => 'Resources', 'url' => route('resources.localized', ['locale' => $currentLocaleSegment])],
    ];

    $pageData = [
        'solutions' => [
            'eyebrow' => 'Solutions for gym owners',
            'title' => 'Run access control, member management, billing, marketing and the member app from one platform.',
            'description' => 'Stop paying for six tools that almost talk to each other. Gyms.software runs turnstile access control with photo verification, member CRM, classes, Stripe and GoCardless billing, email and SMS marketing, POS, reports and a branded member app — all on one monthly bill.',
            'intro' => 'Lead enquiry, sign-up, first class, billing, renewal — every step happens in the same platform.',
            'sections' => [
                ['title' => 'Front-desk work stops being duplicate work', 'body' => 'Your team stops typing the same thing twice. Members stop being asked for their details five times. The data captured at sign-up is the data the kiosk reads, the billing engine charges and the marketing tool sends from.'],
                ['title' => 'Email and SMS marketing on the same bill', 'body' => 'Email and SMS campaigns, automated win-backs, lead follow-up and a shared inbox live in the same dashboard your front desk uses. No Mailchimp tab, no Twilio bill, no per-seat marketing licence.'],
                ['title' => 'Your brand, in the member\'s pocket', 'body' => 'An iOS and Android app with your logo on it. Members book classes, pay invoices, manage their membership and check in — from your brand, not a generic third-party app.'],
            ],
            'highlights' => ['Turnstile access control + photo', 'Stripe + GoCardless billing', 'Email & SMS in the platform', 'Branded iOS + Android app'],
        ],
        'features' => [
            'eyebrow' => 'Features that pay for themselves',
            'title' => 'Every feature a modern gym needs — in one platform.',
            'description' => 'Turnstile access control, member CRM, class timetables, Stripe and GoCardless billing, email and SMS marketing, POS and reporting. Built to be used together, billed as one subscription.',
            'intro' => 'Boutique studio or 10-site chain — the same connected stack runs both.',
            'sections' => [
                ['title' => 'At the gate', 'body' => 'Turnstile sign-in by PIN, QR, fingerprint or RFID. Every entry captures a photo so owners can compare it with the one the member registered with. Shared memberships get caught the first time.'],
                ['title' => 'At the desk', 'body' => 'Stripe subscriptions and GoCardless direct debit, automatic retries on failed payments, card and contactless POS at the same hardware that signs members in.'],
                ['title' => 'On the phone', 'body' => 'Branded iOS and Android app for members — booking, payments, check-in and push notifications under your brand. Member replies land in a shared inbox your team works from.'],
            ],
            'highlights' => ['Photo-verified turnstile entry', 'Stripe + GoCardless billing', 'Branded member app', 'Email & SMS in the platform'],
        ],
        'customers' => [
            'eyebrow' => 'Who runs on Gyms Software',
            'title' => 'From owner-operated gyms to multi-site chains. Worldwide.',
            'description' => 'Independent gyms, boutique studios, PT gyms and multi-location chains all run on the same platform. The same access control, billing, classes, marketing and reporting flexes from one site to many.',
            'intro' => 'One site today. A second next quarter. When you hit five, you get group-level reporting — without switching platforms.',
            'sections' => [
                ['title' => 'Owner-operated independents', 'body' => 'One owner, one desk, 100–500 members. Replace paper sign-ins, scattered spreadsheets and manual payment checks with a turnstile, a kiosk and one daily dashboard.'],
                ['title' => 'Boutique studios and class-based gyms', 'body' => 'Packed timetables and instructor rotas. Members book from the app, the website or a kiosk in the lobby — and instructor pay is calculated from the attendance log.'],
                ['title' => 'Multi-location chains', 'body' => 'Standardise plans, kiosks and brand across every site. Central reporting, local autonomy, one bill. Group-level visibility without losing what makes each location work.'],
            ],
            'highlights' => ['Owner-operated independents', 'Boutique studios', 'Strength & PT gyms', 'Multi-location chains'],
        ],
        'resources' => [
            'eyebrow' => 'Resources for owners',
            'title' => 'Walkthrough. Trial. Pricing. Hardware. Pick one.',
            'description' => 'Every honest way to evaluate gyms.software before you commit. A live screen-share with our team, the full feature tour, the pricing breakdown, the hardware conversation, and the £9.99 14-day trial on real members.',
            'intro' => 'No long forms before you can see the product. No marketing-list signup. Pick whichever option fits where you are.',
            'sections' => [
                ['title' => 'See it live', 'body' => 'Book a 30-minute screen-share with our team. We set up a sample of your gym and walk through the modules you actually need — no slides, no recording to chase later.'],
                ['title' => 'Try it on real members', 'body' => '£9.99 for 14 days of the full platform on your chosen plan. Real members, real payments, real check-ins. Cancel before day 14 and pay nothing more.'],
                ['title' => 'Talk hardware', 'body' => 'Turnstiles, kiosk tablets, fingerprint readers and contactless payment terminals. We supply or recommend depending on your site.'],
            ],
            'highlights' => ['Live walkthrough', '£9.99 14-day trial', 'Hardware conversation', 'Pricing breakdown'],
        ],
    ];

    $page = $pageData[$marketingPageKey] ?? $pageData['solutions'];
    $localizedRouteName = $localizedRouteNames[$marketingPageKey] ?? 'solutions.localized';
    $canonicalUrl = route($localizedRouteName, ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];

    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route($localizedRouteName, [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        'gym software infrastructure',
        'gym SaaS software',
        'fitness business operating system',
        'gym management infrastructure',
        'gym automation platform',
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <x-seo-meta
        :title="$page['title'].' | Gyms Software'"
        :description="$page['description']"
        :keywords="$keywords"
        image="images/og/home.jpg"
        :url="$canonicalUrl"
        type="website"
        :alternates="$alternateUrls"
        :x-default="route($localizedRouteName, ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    <style>
        .infrastructure-hero {
            background:
                linear-gradient(90deg, rgba(2, 6, 23, 0.94) 0%, rgba(2, 6, 23, 0.82) 48%, rgba(2, 6, 23, 0.36) 100%),
                url('{{ asset('assets/images/trainers/personal-trainer-coaching-04.jpg') }}') center right / cover no-repeat;
        }

        .infra-card {
            border: 1px solid rgba(203, 213, 225, 0.9);
            background: #ffffff;
            box-shadow: 0 18px 50px rgba(15, 23, 42, 0.08);
        }

        .infra-check {
            display: inline-flex;
            width: 1.35rem;
            height: 1.35rem;
            align-items: center;
            justify-content: center;
            border-radius: 999px;
            background: #16a34a;
            color: #ffffff;
            font-size: 0.75rem;
            font-weight: 900;
        }
    </style>
    @include('marketing.partials.typography-styles')
</head>
<body class="gs-page mk-shell antialiased font-sans" data-marketing="true" data-theme="light">
    @include('marketing.partials.navigation')

    <main>
        <section class="infrastructure-hero relative flex min-h-[620px] items-center pt-28 text-white">
            <div class="mx-auto w-full max-w-[1400px] px-5 py-20 sm:px-8">
                <div class="max-w-3xl">
                    <span class="inline-flex rounded-full border border-blue-300/30 bg-blue-500/18 px-4 py-2 text-xs font-extrabold uppercase tracking-[0.14em] text-blue-200">{{ $page['eyebrow'] }}</span>
                    <h1 class="mt-6 text-5xl font-extrabold tracking-tight sm:text-6xl lg:text-7xl">{{ $page['title'] }}</h1>
                    <p class="mt-6 max-w-2xl text-lg leading-8 text-slate-200">{{ $page['description'] }}</p>
                    <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                        <a href="{{ route('register') }}" class="inline-flex min-h-14 items-center justify-center rounded-2xl bg-blue-600 px-8 text-sm font-extrabold text-white shadow-2xl shadow-blue-600/30 transition hover:-translate-y-0.5 hover:bg-blue-500">Start 14-day trial</a>
                        <a href="{{ route('contact.localized', ['locale' => $currentLocaleSegment]) }}" class="inline-flex min-h-14 items-center justify-center rounded-2xl border border-white/35 px-8 text-sm font-extrabold text-white transition hover:-translate-y-0.5 hover:border-blue-300 hover:bg-white/10">Talk to our team</a>
                    </div>
                </div>
            </div>
        </section>

        <section class="mk-section">
            <div class="mk-container grid gap-8 lg:grid-cols-[0.82fr_1.18fr] lg:items-start">
                <div>
                    <p class="mk-eyebrow">How it works</p>
                    <p class="mt-5 text-lg leading-8 text-slate-600">{{ $page['intro'] }}</p>
                </div>

                <div class="grid gap-4">
                    @foreach($page['sections'] as $sectionIndex => $section)
                        <article class="feat-pillar">
                            <span class="mk-icon-tile">{{ str_pad((string) ($sectionIndex + 1), 2, '0', STR_PAD_LEFT) }}</span>
                            <div>
                                <h3>{{ $section['title'] }}</h3>
                                <p>{{ $section['body'] }}</p>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="bg-slate-950 px-5 py-16 text-white sm:px-8 lg:py-20">
            <div class="mx-auto max-w-[1400px]">
                <div class="grid gap-8 lg:grid-cols-[0.9fr_1.1fr] lg:items-center">
                    <div>
                        <p class="text-sm font-extrabold uppercase tracking-[0.14em] text-blue-300">In every plan, from day one</p>
                        <h2 class="mt-4 text-4xl font-extrabold tracking-tight sm:text-5xl">Turnstile sign-in, billing and member management — included on every tier.</h2>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach($page['highlights'] as $highlight)
                            <div class="rounded-2xl border border-white/10 bg-white/8 p-5 text-sm font-bold text-slate-100">
                                <span class="mk-icon-tile mb-4">@include('partials.icons.settings')</span>
                                <span>{{ $highlight }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        <section class="mx-auto max-w-[1400px] px-5 py-16 sm:px-8 lg:py-20">
            <div class="overflow-hidden rounded-3xl bg-gradient-to-r from-blue-600 via-indigo-600 to-purple-600 p-1 shadow-2xl shadow-blue-600/20">
                <div class="flex flex-col gap-6 rounded-[1.35rem] bg-white/10 px-7 py-7 text-white backdrop-blur md:flex-row md:items-center md:justify-between">
                    <div>
                        <h2 class="text-3xl font-extrabold tracking-tight">Try the full platform for two weeks.</h2>
                        <p class="mt-2 max-w-2xl text-sm font-medium text-white/86">£9.99 for 14 days. The plan you choose, on real members. Cancel before day 14 and pay nothing more — no contract, no setup fee.</p>
                    </div>
                    <div class="flex flex-col gap-3 sm:flex-row">
                        <a href="{{ route('register') }}" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-white px-8 text-sm font-extrabold text-blue-700 transition hover:bg-blue-50">Start 14-day trial</a>
                        <a href="{{ route('contact.localized', ['locale' => $currentLocaleSegment]) }}" class="inline-flex min-h-12 items-center justify-center rounded-xl border border-white/45 px-8 text-sm font-extrabold text-white transition hover:bg-white/10">Talk to our team</a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <footer class="border-t border-slate-200 bg-white py-10">
        <div class="mx-auto flex max-w-[1400px] flex-col items-center justify-between gap-4 px-5 text-sm text-slate-500 sm:px-8 md:flex-row">
            <a href="{{ route('home.localized', ['locale' => $currentLocaleSegment]) }}" class="inline-flex items-center gap-3" title="Home" aria-label="Home">
                <img src="{{ asset('images/logo-black.png') }}" alt="Gyms Software" class="h-8 w-auto">
                <span>&copy; {{ now()->year }} Gyms Software. All rights reserved.</span>
            </a>
            <div class="flex flex-wrap justify-center gap-x-6 gap-y-3">
                @foreach($navLinks as $link)
                    <a href="{{ $link['url'] }}" class="hover:text-blue-600">{{ $link['label'] }}</a>
                @endforeach
            </div>
        </div>
    </footer>
</body>
</html>
