<?php

namespace App\Support\Marketing;

final class HeaderNavigation
{
    public static function menus(string $locale): array
    {
        $footer = collect(FooterNavigation::groups($locale))->keyBy('title');
        $details = [
            'Memberships Management' => ['users', 'Plans, renewals and members'],
            'Custom Branded Mobile App' => ['phone', 'Your brand on iOS and Android'],
            'Class Scheduling & Booking' => ['calendar', 'Timetables and member bookings'],
            'Member CRM' => ['users', 'Member profiles and leads'],
            'Staff Management' => ['users', 'Your team in one place'],
            'Access Control' => ['shield', 'Secure entry and check-ins'],
            'Billing & Payments' => ['card', 'Payments and direct debit'],
            'Reports' => ['chart', 'Performance at a glance'],
            'Multi Location' => ['building', 'One view across your gyms'],
            'Gym' => ['weights', 'Memberships, access and Direct Debits'],
            'Fitness Studio' => ['grid', 'Classes, credits and packages'],
            'Yoga' => ['sun', 'Class passes, drop-ins and bookings'],
            'Pilates' => ['activity', 'Classes, waitlists and packages'],
            'PT Studio' => ['users', 'Clients, trainers and PT sessions'],
            'Boxing Studio' => ['weights', 'Classes, memberships and PT sessions'],
            'Cycling' => ['activity', 'Ride bookings, capacity and waitlists'],
            'Martial Arts' => ['shield', 'Students, attendance and memberships'],
            'Wellness' => ['heart', 'Appointments, packages and memberships'],
            'Help Center' => ['book', 'Answers and support'],
            'Blog' => ['article', 'Ideas for running your gym'],
            'Customer Stories' => ['users', 'Meet the gyms using our platform'],
            'FAQs' => ['help', 'Your questions, answered'],
            'Downloads' => ['download', 'Android apps for your kiosks'],
            'About' => ['building', 'Get to know Gyms Software'],
            'Pricing' => ['card', 'Find your plan'],
            'Contact' => ['mail', 'Talk to our team'],
            'Privacy Policy' => ['shield', 'How we handle your data'],
            'Terms' => ['article', 'Our terms of service'],
        ];

        // The card beside each menu. A menu that sets ctaLabel points the card's
        // button at its own overview page instead of the demo/dashboard button.
        $menus = [];
        foreach ([
            'solutions' => ['Solutions', ['Solutions'], 'solutions.localized', 'Explore all solutions', [
                'eyebrow' => 'Every facility type',
                'headingTop' => 'Built for',
                'headingAccent' => 'your facility.',
                'body' => 'Gyms, studios, yoga, pilates, PT, boxing, cycling and martial arts.',
                'icons' => ['weights', 'grid', 'heart'],
                'ctaLabel' => 'View all solutions',
            ]],
            'platform' => ['Platform', ['Features'], 'features.localized', 'Explore the platform', [
                'eyebrow' => 'Every platform feature',
                'headingTop' => 'The whole gym,',
                'headingAccent' => 'one platform.',
                'body' => 'Memberships, CRM, access control, billing, classes, staff and reports.',
                'icons' => ['users', 'calendar', 'card'],
                'ctaLabel' => 'View all features',
            ]],
            'resources' => ['Resources', ['Resources', 'Company'], 'resources.localized', 'Explore all resources', [
                'eyebrow' => 'Information hub',
                'headingTop' => 'Get started,',
                'headingAccent' => 'take control.',
                'body' => 'Pricing, FAQs, customer stories and a live walkthrough of the platform.',
                'icons' => ['book', 'users', 'card'],
                'ctaLabel' => 'View all resources',
            ]],
        ] as $key => [$title, $groups, $route, $overviewLabel, $feature]) {
            $menus[$key] = [
                'title' => $title,
                'overviewLabel' => $overviewLabel,
                'overviewUrl' => route($route, ['locale' => $locale]),
                'feature' => $feature,
                'groups' => array_map(static function (string $group) use ($footer, $details): array {
                    return [
                        'title' => $group,
                        'links' => array_map(static function (array $link) use ($details): array {
                            [$icon, $description] = $details[$link['label']] ?? ['grid', ''];

                            return [...$link, 'icon' => $icon, 'description' => $description];
                        }, $footer[$group]['links']),
                    ];
                }, $groups),
            ];
        }

        return $menus;
    }
}
