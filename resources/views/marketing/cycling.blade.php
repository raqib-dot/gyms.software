@php
    $solutionKey = 'cycling';
    $solutionCopy = 'cycling-solutions';
    $solutionRoute = 'solutions.cycling.localized';
    $solutionEntry = 'resources/js/marketing-cycling/index.jsx';
    $solutionClass = 'cs-page';
    $solutionImages = [
        'hero' => asset('images/solutions/cycling/hero-pexels-12905809.jpg'),
        'booking' => asset('images/solutions/cycling/booking-pexels-7031717.jpg'),
        'engagement' => asset('images/solutions/cycling/engagement-pexels-7689285.jpg'),
        'closing' => asset('images/solutions/cycling/closing-pexels-11870841.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
