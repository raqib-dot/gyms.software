@php
    $solutionKey = 'wellness';
    $solutionCopy = 'wellness-solutions';
    $solutionRoute = 'solutions.wellness.localized';
    $solutionEntry = 'resources/js/marketing-wellness/index.jsx';
    $solutionClass = 'ws-page';
    $solutionImages = [
        'hero' => asset('images/solutions/wellness/hero-pexels-8436943.jpg'),
        'booking' => asset('images/solutions/wellness/booking-pexels-7592372.jpg'),
        'engagement' => asset('images/solutions/wellness/engagement-pexels-27176007.jpg'),
        'closing' => asset('images/solutions/wellness/closing-pexels-4056730.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
