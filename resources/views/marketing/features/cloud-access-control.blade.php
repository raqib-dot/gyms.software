@php
    $solutionKey = 'access-control';
    $solutionCopy = 'access-control-feature';
    $solutionRoute = 'features.access-control.localized';
    $solutionEntry = 'resources/js/marketing-feature-access-control/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'entry' => asset('images/solutions/gyms/check-in.jpg'),
        'member' => asset('images/features/access-control/sample-member.png'),
    ];
    $solutionExtraPayload = [
        'trialPrice' => \App\Support\Billing\OnboardingCommitmentFee::label($pricingCurrency ?? null),
        'solutionsUrl' => route('solutions.localized', ['locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale())]),
        'relatedUrls' => [
            'memberships' => route('features.membership-management.localized', ['locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale())]),
            'multiLocation' => route('features.multi-location.localized', ['locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale())]),
            'gyms' => route('solutions.gyms.localized', ['locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale())]),
        ],
    ];
@endphp

@extends('marketing.solution-page')
