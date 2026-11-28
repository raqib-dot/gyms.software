@php
    $solutionKey = 'boxing';
    $solutionCopy = 'boxing-solutions';
    $solutionRoute = 'solutions.boxing.localized';
    $solutionEntry = 'resources/js/marketing-boxing/index.jsx';
    $solutionClass = 'bx-page';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'booking' => asset('images/solutions/boxing/class-booking.webp'),
        'engagement' => asset('images/solutions/boxing/member-experience.webp'),
        'closing' => asset('images/solutions/boxing/boxing-training.webp'),
    ];
@endphp

@extends('marketing.solution-page')

