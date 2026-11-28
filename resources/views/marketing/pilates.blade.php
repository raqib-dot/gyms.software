@php
    $solutionKey = 'pilates';
    $solutionCopy = 'pilates-solutions';
    $solutionRoute = 'solutions.pilates.localized';
    $solutionEntry = 'resources/js/marketing-pilates/index.jsx';
    $solutionClass = 'pl-page';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'booking' => asset('images/solutions/pilates/class-booking.webp'),
        'engagement' => asset('images/solutions/pilates/client-experience.webp'),
        'closing' => asset('images/solutions/pilates/reformer-stretch.webp'),
    ];
@endphp

@extends('marketing.solution-page')
