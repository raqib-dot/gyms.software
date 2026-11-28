@php
    $shellCopy = __('marketing-shell.text');
    $shellText = static fn (string $text): string => is_array($shellCopy) ? ($shellCopy[$text] ?? $text) : $text;
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register');
    $activeNav = 'solutions';
    $marketingDefaultTheme = 'light';

    $canonicalUrl = route('solutions.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('solutions.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    $keywords = [
        'gym management software',
        'fitness studio software',
        'yoga studio software',
        'pilates studio software',
        'boxing gym software',
        'martial arts school software',
        'personal trainer software',
        'multi-location gym software',
    ];

    // Card order follows the design: Gym, Fitness Studio, Yoga, Pilates,
    // PT Studio, Cycling, Boxing Studio, Martial Arts, Wellness.
    $solutionsCatalog = [
        [
            'id' => 'gym',
            'title' => 'Gym',
            'tagline' => 'Memberships, access control and direct debits — everything you need to run a modern gym.',
            'route' => 'solutions.gyms.localized',
            'image' => 'gym.jpg',
            'imageAlt' => 'Members training with battle ropes in a modern gym',
        ],
        [
            'id' => 'fitness-studio',
            'title' => 'Fitness Studio',
            'tagline' => 'Classes, credits and packages for studios of all sizes.',
            'route' => 'solutions.fitness.localized',
            'image' => 'fitness-studio.jpg',
            'imageAlt' => 'Fitness studio class training together',
        ],
        [
            'id' => 'yoga',
            'title' => 'Yoga',
            'tagline' => 'Class passes, drop-ins and bookings designed for yoga studios and wellness spaces.',
            'route' => 'solutions.yoga.localized',
            'image' => 'yoga.jpg',
            'imageAlt' => 'Yoga practitioner meditating in a calm studio',
        ],
        [
            'id' => 'pilates',
            'title' => 'Pilates',
            'tagline' => 'Classes, waitlists and packages to grow your Pilates community.',
            'route' => 'solutions.pilates.localized',
            'image' => 'pilates.jpg',
            'imageAlt' => 'Pilates member training on a reformer',
        ],
        [
            'id' => 'pt-studio',
            'title' => 'PT Studio',
            'tagline' => 'Clients, trainers and PT sessions — built for personal training businesses.',
            'route' => 'solutions.personal-training.localized',
            'image' => 'personal-training.jpg',
            'imageAlt' => 'Personal trainer coaching a client',
        ],
        [
            'id' => 'cycling',
            'title' => 'Cycling',
            'tagline' => 'Ride bookings, capacity management and waitlists for indoor cycling studios.',
            'route' => 'solutions.cycling.localized',
            'image' => 'cycling.jpg',
            'imageAlt' => 'Riders in an indoor cycling studio class',
        ],
        [
            'id' => 'boxing-studio',
            'title' => 'Boxing Studio',
            'tagline' => 'Classes, memberships and PT sessions for boxing and combat sports.',
            'route' => 'solutions.boxing.localized',
            'image' => 'boxing/boxing-training.webp',
            'imageAlt' => 'Boxer training on a heavy bag in a boxing gym',
        ],
        [
            'id' => 'martial-arts',
            'title' => 'Martial Arts',
            'tagline' => 'Students, attendance and memberships for martial arts schools.',
            'route' => 'solutions.martial-arts.localized',
            'image' => 'martial-arts.jpg',
            'imageAlt' => 'Martial arts students sparring in gi',
        ],
        [
            'id' => 'wellness',
            'title' => 'Wellness',
            'tagline' => 'Appointments, packages and memberships for wellness businesses.',
            'route' => 'solutions.wellness.localized',
            'image' => 'wellness.jpg',
            'imageAlt' => 'Client relaxing during a wellness treatment',
        ],
    ];

    // Kept for the no-JS fallback partial and the JSON-LD audience list.
    $personas = [
        [
            'icon' => 'dumbbell',
            'title' => 'Independent gyms',
            'pitch' => 'Run your whole day from one dashboard. Less admin, more time on the floor.',
            'bullets' => ['Front desk & check-ins', 'Memberships & billing', 'Classes & scheduling', 'Marketing & retention'],
            'image' => asset('assets/images/trainers/personal-trainer-coaching-01.jpg'),
            'image_alt' => 'Gym staff helping a member at the front desk',
            'cta_url' => route('solutions.gyms.localized', ['locale' => $currentLocaleSegment]),
        ],
        [
            'icon' => 'users',
            'title' => 'Boutique studios',
            'pitch' => 'Members book classes from the app, the website or a lobby kiosk. Waitlists, credits and no-show fees handle themselves.',
            'bullets' => ['Timetables & class bookings', 'Member portal & self-service', 'Waitlists & capacity control', 'Automated communications'],
            'image' => asset('assets/images/classes/hiit-class-intense-03.jpg'),
            'image_alt' => 'Studio class with members training together',
            'cta_url' => route('solutions.fitness.localized', ['locale' => $currentLocaleSegment]),
        ],
        [
            'icon' => 'buildings',
            'title' => 'Multi-location',
            'pitch' => 'Compare sites side by side, push pricing or class templates to every location and let a member use any of your sites on one membership.',
            'bullets' => ['Centralised reporting', 'Role-based access', 'Per-site operations', 'Group billing & memberships'],
            'image' => asset('assets/images/lifestyle/fitness-lifestyle-community-04.jpg'),
            'image_alt' => 'Multi-location gym manager reviewing reports across sites',
            'cta_url' => $contactLocalizedUrl,
        ],
        [
            'icon' => 'target',
            'title' => 'Strength & conditioning',
            'pitch' => 'Coaches see who attended, log what each athlete lifted and pull a member up by name without opening five tabs.',
            'bullets' => ['Program delivery', 'Attendance & progress', 'Coach notes & testing', 'Athlete management'],
            'image' => asset('assets/images/trainers/personal-trainer-coaching-05.jpg'),
            'image_alt' => 'Athlete performing a heavy barbell lift in a strength gym',
            'cta_url' => $contactLocalizedUrl,
        ],
    ];

    $benefits = [
        ['icon' => 'settings', 'title' => 'Stop typing the same thing twice', 'body' => 'One profile per member used by check-in, billing and classes.'],
        ['icon' => 'chart-line', 'title' => 'Catch members before they cancel', 'body' => 'Failed-payment alerts and inactivity flags surface on the dashboard.'],
        ['icon' => 'credit-card', 'title' => 'Get paid on time', 'body' => 'Direct debit, cards and failed payment recovery.'],
        ['icon' => 'target', 'title' => 'Member data, properly handled', 'body' => 'Encrypted at rest, daily backups, EU and UK hosting.'],
        ['icon' => 'send', 'title' => 'Work everywhere', 'body' => 'Web, iPad and mobile — manage the gym from the floor or the office.'],
        ['icon' => 'users', 'title' => 'Grow without re-platforming', 'body' => 'Add sites, kiosks and staff seats without moving your data.'],
    ];

    $demoChecklist = [
        'Live platform demo',
        'Setup walkthrough for your team',
        'Billing & migration plan',
        'Questions answered',
    ];

    // Translate display copy only; route names, asset paths and IDs stay stable.
    $keywords = array_map($shellText, $keywords);
    $solutionsCatalog = array_map(static fn (array $solution): array => [
        ...$solution,
        'title' => $shellText($solution['title']),
        'tagline' => $shellText($solution['tagline']),
        'imageAlt' => $shellText($solution['imageAlt']),
    ], $solutionsCatalog);
    $personas = array_map(static fn (array $persona): array => [
        ...$persona,
        'id' => \Illuminate\Support\Str::slug($persona['title']),
        'title' => $shellText($persona['title']),
        'pitch' => $shellText($persona['pitch']),
        'bullets' => array_map($shellText, $persona['bullets']),
        'image_alt' => $shellText($persona['image_alt']),
    ], $personas);
    $benefits = array_map(static fn (array $benefit): array => [
        ...$benefit,
        'title' => $shellText($benefit['title']),
        'body' => $shellText($benefit['body']),
    ], $benefits);
    $demoChecklist = array_map($shellText, $demoChecklist);

    // Real customer gyms with uploaded logos. Filters to active gyms only.
    // TODO: when an explicit opt-in setting exists on gyms (e.g. settings->marketing_featured),
    // tighten this query to only include consented customers.
    try {
        $marketingGymLogos = \App\Models\Gym::query()
            ->where('is_active', true)
            ->whereNotNull('logo_path')
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'uuid', 'slug', 'name', 'logo_path']);
    } catch (\Throwable) {
        $marketingGymLogos = collect();
    }

    $solutionsJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $shellText('Software solutions for every fitness business'),
            'url' => $canonicalUrl,
            'description' => $shellText('Tailored gyms.software solutions for gyms, fitness studios, yoga, Pilates, PT studios, cycling, boxing, martial arts and wellness businesses.'),
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => 'Gyms Software',
                'url' => $homeLocalizedUrl,
            ],
            'about' => array_values(array_map(static fn (array $solution): array => [
                '@type' => 'Audience',
                'audienceType' => (string) ($solution['title'] ?? ''),
                'description' => (string) ($solution['tagline'] ?? ''),
            ], $solutionsCatalog)),
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $shellText('Home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $shellText('Solutions'), 'item' => $canonicalUrl],
            ],
        ],
    ];

    $signupAvailability = app(\App\Services\SignupAvailabilityService::class);
    $solutionsPayload = [
        'contactUrl' => $contactLocalizedUrl,
        'signup' => [
            'open' => $signupAvailability->isOpen(),
            'closedMessage' => $signupAvailability->closedMessage(),
            'url' => $signupUrl,
        ],
        'solutions' => array_map(static fn (array $solution): array => [
            'id' => $solution['id'],
            'title' => $solution['title'],
            'tagline' => $solution['tagline'],
            'url' => route($solution['route'], ['locale' => $currentLocaleSegment]),
            'image' => asset('images/solutions/'.$solution['image']),
            'imageAlt' => $solution['imageAlt'],
        ], $solutionsCatalog),
    ];
@endphp

@extends('layouts.public')

@section('title', $shellText('Solutions for Every Fitness Business | Gyms Software'))

@section('seo')
    <x-seo-meta
        :title="$shellText('Solutions for Every Fitness Business | Gyms Software')"
        :description="$shellText('Tailored gyms.software solutions for gyms, fitness studios, yoga, Pilates, PT studios, cycling, boxing, martial arts and wellness businesses.')"
        :keywords="$keywords"
        image="images/og/solutions.jpg"
        :imageAlt="$shellText('Gyms Software solutions for gyms, studios and multi-site operators')"
        :url="$canonicalUrl"
        type="website"
        :jsonLd="$solutionsJsonLd"
        :alternates="$alternateUrls"
        :x-default="route('solutions.localized', ['locale' => $fallbackLocaleSegment])"
    />
@endsection

@push('head')
    <link href="https://fonts.bunny.net/css?family=caveat:500,600" rel="stylesheet" />
    @viteReactRefresh
    @vite('resources/js/marketing-solutions-index/index.jsx')
@endpush

@section('content')
    <div id="marketing-solutions-root" hidden></div>
    <div id="marketing-solutions-fallback" class="mk-page">
        @include('marketing.partials.solutions-fallback')
    </div>
    <script id="marketing-solutions-props" type="application/json" @cspNonce>{!! json_encode($solutionsPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@endsection
