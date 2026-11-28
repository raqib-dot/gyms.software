@php
    $solutionKey = 'personal-training';
    $solutionCopy = 'personal-training-solutions';
    $solutionRoute = 'solutions.personal-training.localized';
    $solutionEntry = 'resources/js/marketing-personal-training/index.jsx';
    $solutionClass = 'pt-page';
    $solutionImages = [
        'hero' => asset('images/solutions/personal-training/hero-pexels-6740311.jpg'),
        'booking' => asset('images/solutions/personal-training/booking-pexels-39219660.jpg'),
        'engagement' => asset('images/solutions/personal-training/engagement-pexels-6582566.jpg'),
        'closing' => asset('images/solutions/personal-training/closing-pexels-6455926.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
