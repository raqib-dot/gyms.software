@php
    $solutionKey = 'billing-and-payments';
    $solutionCopy = 'billing-and-payments-feature';
    $solutionRoute = 'features.billing-and-payments.localized';
    $solutionEntry = 'resources/js/marketing-feature-billing-and-payments/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'member' => asset('images/features/access-control/sample-member.png'),
        'hero' => asset('images/iron-paradise/payments-failed-recovery.jpg'),
        'accounts' => asset('images/iron-paradise/payments-failed-recovery.jpg'),
        'recovery' => asset('images/kiosk-pos-screenshot.png'),
        'selfservice' => asset('images/iron-paradise/pos-retail-inventory.jpg'),
        'inperson' => asset('images/kiosk-pos-screenshot.png'),
        'invoicing' => asset('images/iron-paradise/payments-failed-recovery.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
