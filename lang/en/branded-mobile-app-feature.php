<?php

return [
    'title' => 'Branded Gym Member App | Gyms Software',
    'description' => 'Give members an app with your gym branding to book classes, manage payments and view visits. Offer web access with optional branded iOS and Android apps.',
    'featuresLabel' => 'Explore the member app',
    'hero' => [
        'eyebrow' => 'Mobile app',
        'title' => 'Your gym on their phone.',
        'highlight' => 'Web, iOS & Android.',
        'body' => 'Members can manage their account, bookings, payments and visits from their phone. Start with your branded web app, then add downloadable iOS and Android apps for a monthly fee.',
        'cta' => 'Start 14-day trial',
        'notes' => ['Instant mobile web app', 'Optional iOS & Android apps', 'Members manage their own account'],
        'imageAlt' => 'Illustrative member dashboard and mobile class booking screens',
    ],
    'features' => [
        ['icon' => 'user', 'title' => 'Member account', 'body' => 'Manage personal details', 'target' => 'app'],
        ['icon' => 'bookmark', 'title' => 'Class booking', 'body' => 'Browse and book classes', 'target' => 'booking'],
        ['icon' => 'card', 'title' => 'Payments', 'body' => 'View bills and make payments', 'target' => 'billing'],
        ['icon' => 'history', 'title' => 'Visit history', 'body' => 'Keep track of gym visits', 'target' => 'visits'],
        ['icon' => 'globe', 'title' => 'Your gym website', 'body' => 'Let new members join online', 'target' => 'website'],
        ['icon' => 'scan', 'title' => 'Gym check-in', 'body' => 'Show a digital membership card', 'target' => 'kiosk'],
    ],
    'sections' => [
        [
            'id' => 'app', 'eyebrow' => 'Member account',
            'title' => 'Everything members need in one account.',
            'body' => 'Give members a simple place to manage their membership, personal details, bookings and payments, all from their phone.',
            'bullets' => ['View and update personal information', 'Check membership status and renewal dates', 'Access bookings, payments and visit history', 'Contact your gym and find support'],
            'link' => 'Explore member accounts', 'anchor' => 'feat-members',
        ],
        [
            'id' => 'booking', 'eyebrow' => 'Class booking',
            'title' => 'Let members book their own classes.',
            'body' => 'Members can browse your timetable, book a place and manage their bookings wherever they are.',
            'bullets' => ['See the timetable and available spaces', 'Book or cancel within your gym’s rules', 'Join a waiting list when a class is full', 'Check remaining class allowances'],
            'link' => 'Explore class booking', 'anchor' => 'feat-classes',
        ],
        [
            'id' => 'billing', 'eyebrow' => 'Payments',
            'title' => 'Make payments easier to manage.',
            'body' => 'Members can view bills, pay overdue amounts and update their payment details from their phone. Your team spends less time on routine payment questions.',
            'bullets' => ['View bills and payment history', 'Pay an outstanding balance online', 'Save and update payment cards', 'Set up Direct Debit and manage renewals'],
            'link' => 'Explore payments', 'anchor' => 'feat-billing',
        ],
        [
            'id' => 'visits', 'eyebrow' => 'Gym tools',
            'title' => 'Help members follow their gym routine.',
            'body' => 'Give members a clear view of their recent visits and upcoming classes, so they can keep their next gym session in mind.',
            'bullets' => ['See recent visits in an activity calendar', 'Follow consecutive days of attendance', 'View check-in details and visit length', 'Keep upcoming class bookings close at hand'],
            'link' => 'Explore visit history', 'anchor' => 'feat-members',
        ],
        [
            'id' => 'website', 'eyebrow' => 'Join online',
            'title' => 'Give new members a place to join.',
            'body' => 'Make it easy to choose a membership and sign up from a phone. Your gym website brings plans, joining details and payment options together.',
            'bullets' => ['Browse your membership options', 'Complete the joining form online', 'Accept your gym’s waiver', 'Choose from your enabled payment methods'],
            'link' => 'Explore membership plans', 'anchor' => 'feat-members',
        ],
        [
            'id' => 'kiosk', 'eyebrow' => 'Front desk',
            'title' => 'Use your branding at the front desk.',
            'body' => 'Give members a familiar check-in experience with your gym name and logo. Their digital membership card is ready to scan when they arrive.',
            'bullets' => ['Member QR codes for easy check-in', 'A kiosk screen with your gym branding', 'Connected to your existing member records', 'The same gym identity online and at the door'],
            'link' => 'Explore cloud access control', 'anchor' => 'feat-access',
        ],
    ],
    'apps' => [
        'eyebrow' => 'Native apps add-on',
        'title' => 'Want your own app in the App Store and Google Play?',
        'body' => 'Add fully branded iOS and Android apps for a monthly fee. Give members a downloadable app with your gym’s name, logo and colours.',
        'link' => 'Ask about native apps',
        'badge' => 'Available as a monthly add-on',
        'options' => [
            ['icon' => 'globe', 'title' => 'Mobile web app', 'bullets' => ['Open from your gym’s web address', 'No app download needed', 'Use on a phone, tablet or computer', 'A simple way to get started']],
            ['icon' => 'phone', 'title' => 'Native iOS & Android apps', 'bullets' => ['Your own app on the App Store', 'Your own app on Google Play', 'Your gym’s name, logo and colours', 'A downloadable member experience']],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'An app that fits your gym',
        'title' => 'Choose the app experience that fits your business.',
        'body' => 'Start with the mobile web app or add iOS and Android apps for more ways to connect.',
        'items' => [
            ['icon' => 'globe', 'title' => 'Easy to get started', 'body' => 'Members open your web app and sign in.'],
            ['icon' => 'phone', 'title' => 'More ways to connect', 'body' => 'Choose web, iOS and Android options.'],
            ['icon' => 'star', 'title' => 'Your own brand', 'body' => 'Keep your gym’s identity on every screen.'],
            ['icon' => 'chart', 'title' => 'Stay connected', 'body' => 'Keep bookings and gym details close at hand.'],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Getting started', 'title' => 'Bring your member experience together.',
        'items' => [],
    ],
    'closing' => [
        'title' => 'Give members a simpler way', 'highlight' => 'to stay connected.',
        'body' => 'Your branded web app, with optional iOS and Android apps. The gym tools members need, in their pocket.',
        'signature' => 'Your gym. Your brand. Their phone.',
    ],
];
