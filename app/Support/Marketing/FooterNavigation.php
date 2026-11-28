<?php

namespace App\Support\Marketing;

final class FooterNavigation
{
    /** @return array<int, array{title: string, links: array<int, array{label: string, href: string}>}> */
    public static function groups(string $locale): array
    {
        $pricing = route('pricing.localized', ['locale' => $locale]);

        $groups = [
            'Features' => [
                ['Memberships Management', route('features.membership-management.localized', ['locale' => $locale])],
                ['Custom Branded Mobile App', route('features.branded-mobile-app.localized', ['locale' => $locale])],
                ['Class Scheduling & Booking', route('features.class-scheduling.localized', ['locale' => $locale])],
                ['Member CRM', route('features.member-crm.localized', ['locale' => $locale])],
                ['Staff Management', route('features.staff-management.localized', ['locale' => $locale])],
                ['Access Control', route('features.access-control.localized', ['locale' => $locale])],
                ['Billing & Payments', route('features.billing-and-payments.localized', ['locale' => $locale])],
                ['Reports', route('features.reports.localized', ['locale' => $locale])],
                ['Multi Location', route('features.multi-location.localized', ['locale' => $locale])],
            ],
            'Solutions' => [
                ['Gym', route('solutions.gyms.localized', ['locale' => $locale])],
                ['Fitness Studio', route('solutions.fitness.localized', ['locale' => $locale])],
                ['Yoga', route('solutions.yoga.localized', ['locale' => $locale])],
                ['Pilates', route('solutions.pilates.localized', ['locale' => $locale])],
                ['PT Studio', route('solutions.personal-training.localized', ['locale' => $locale])],
                ['Boxing Studio', route('solutions.boxing.localized', ['locale' => $locale])],
                ['Cycling', route('solutions.cycling.localized', ['locale' => $locale])],
                ['Martial Arts', route('solutions.martial-arts.localized', ['locale' => $locale])],
                ['Wellness', route('solutions.wellness.localized', ['locale' => $locale])],
            ],
            'Resources' => [
                ['Help Center', route('resources.help-center.localized', ['locale' => $locale])],
                ['Blog', route('resources.blog.localized', ['locale' => $locale])],
                ['Customer Stories', route('customers.localized', ['locale' => $locale])],
                ['FAQs', $pricing.'#faq'],
                ['Downloads', route('resources.downloads.localized', ['locale' => $locale])],
            ],
            'Company' => [
                ['About', route('resources.about.localized', ['locale' => $locale])],
                ['Pricing', $pricing],
                ['Contact', route('contact.localized', ['locale' => $locale])],
                ['Privacy Policy', route('privacy.localized', ['locale' => $locale])],
                ['Terms', route('terms.localized', ['locale' => $locale])],
            ],
        ];

        $navigation = [];
        foreach ($groups as $title => $links) {
            $navigation[] = [
                'title' => $title,
                'links' => array_map(static fn (array $link): array => [
                    'label' => $link[0],
                    'href' => $link[1],
                ], $links),
            ];
        }

        return $navigation;
    }
}
