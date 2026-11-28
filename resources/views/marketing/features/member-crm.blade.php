@php
    $solutionKey = 'member-crm';
    $solutionCopy = 'member-crm-feature';
    $solutionRoute = 'features.member-crm.localized';
    $solutionEntry = 'resources/js/marketing-feature-member-crm/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $crmLocale = app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale());
    $solutionImages = [
        'member' => asset('images/features/access-control/sample-member.png'),
    ];
    $solutionExtraPayload = [
        'relatedUrls' => [
            'memberships' => route('features.membership-management.localized', ['locale' => $crmLocale]),
            'reports' => route('features.reports.localized', ['locale' => $crmLocale]),
            'mobile' => route('features.branded-mobile-app.localized', ['locale' => $crmLocale]),
            'access' => route('features.access-control.localized', ['locale' => $crmLocale]),
        ],
        'sampleMonthlyPrice' => \App\Support\Billing\PlatformCurrency::format(
            49,
            \App\Support\Billing\PlatformCurrency::normalize($pricingCurrency ?? null)
        ),
    ];
    $solutionSectionUrls = [
        'profile' => $solutionExtraPayload['relatedUrls']['memberships'],
        'attendance' => $solutionExtraPayload['relatedUrls']['reports'],
        'churn' => $solutionExtraPayload['relatedUrls']['reports'],
        'communication' => route('contact.localized', ['locale' => $crmLocale]),
        'data' => $solutionExtraPayload['relatedUrls']['mobile'],
    ];
@endphp

@extends('marketing.solution-page')
