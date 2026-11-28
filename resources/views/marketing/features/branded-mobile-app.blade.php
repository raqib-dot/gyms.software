@php
    $solutionKey = 'branded-mobile-app';
    $solutionCopy = 'branded-mobile-app-feature';
    $solutionRoute = 'features.branded-mobile-app.localized';
    $solutionEntry = 'resources/js/marketing-feature-branded-mobile-app/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $appLocale = app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale());
    $solutionImages = [
        'member' => asset('images/features/access-control/sample-member.png'),
        'class' => asset('images/solutions/fitness/class-booking.webp'),
        'yoga' => asset('images/solutions/yoga/class-booking.jpg'),
        'kiosk' => asset('images/solutions/gyms/check-in.jpg'),
    ];
    $solutionExtraPayload = [
        'relatedUrls' => [
            'members' => route('features.member-crm.localized', ['locale' => $appLocale]),
            'classes' => route('features.class-scheduling.localized', ['locale' => $appLocale]),
            'payments' => route('features.billing-and-payments.localized', ['locale' => $appLocale]),
            'memberships' => route('features.membership-management.localized', ['locale' => $appLocale]),
            'access' => route('features.access-control.localized', ['locale' => $appLocale]),
        ],
        'samplePrices' => array_map(
            fn ($amount) => \App\Support\Billing\PlatformCurrency::format($amount, \App\Support\Billing\PlatformCurrency::normalize($pricingCurrency ?? null)),
            [49, 69, 29]
        ),
    ];
@endphp

@extends('marketing.solution-page')
