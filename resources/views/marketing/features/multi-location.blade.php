@php
    $solutionKey = 'multi-location';
    $solutionCopy = 'multi-location-feature';
    $solutionRoute = 'features.multi-location.localized';
    $solutionEntry = 'resources/js/marketing-feature-multi-location/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'locations' => asset('images/features/multi-location/locations.jpg'),
        'member' => asset('images/features/multi-location/member.jpg'),
        'accessScene' => asset('images/solutions/gyms/check-in.jpg'),
        'hero' => asset('images/iron-paradise/kiosk-signin.jpg'),
        'linked' => asset('images/iron-paradise/kiosk-signin.jpg'),
        'access' => asset('images/kiosk-checkin-screenshot.png'),
        'branding' => asset('images/website-templates/strength-preview.jpg'),
        'infrastructure' => asset('images/kiosk-checkin-screenshot.png'),
        'guardrails' => asset('images/iron-paradise/kiosk-signin.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
