@php
    $solutionKey = 'membership-management';
    $solutionCopy = 'membership-management-feature';
    $solutionRoute = 'features.membership-management.localized';
    $solutionEntry = 'resources/js/marketing-feature-membership-management/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $solutionImages = [];
    $solutionExtraPayload = [
        'trialPrice' => \App\Support\Billing\OnboardingCommitmentFee::label($pricingCurrency ?? null),
    ];
@endphp

@extends('marketing.solution-page')
