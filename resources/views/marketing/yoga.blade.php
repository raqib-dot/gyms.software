@php
    $solutionKey = 'yoga';
    $solutionCopy = 'yoga-solutions';
    $solutionRoute = 'solutions.yoga.localized';
    $solutionEntry = 'resources/js/marketing-yoga/index.jsx';
    $solutionClass = 'ys-page';
    $solutionImages = [
        'hero' => asset('images/solutions/yoga/hero-pexels-8436626.jpg'),
        'booking' => asset('images/solutions/yoga/booking-pexels-7900310.jpg'),
        'community' => asset('images/solutions/yoga/community-pexels-8436470.jpg'),
        'mats' => asset('images/solutions/yoga/mats-pexels-8437013.jpg'),
        'closing' => asset('images/solutions/yoga/closing-pexels-8436409.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
