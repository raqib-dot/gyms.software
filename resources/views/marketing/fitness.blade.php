@php
    $solutionKey = 'fitness';
    $solutionCopy = 'fitness-solutions';
    $solutionRoute = 'solutions.fitness.localized';
    $solutionEntry = 'resources/js/marketing-fitness/index.jsx';
    $solutionClass = 'fs-page';
    $solutionImages = [
        'booking' => asset('images/solutions/fitness/class-booking.webp'),
        'engagement' => asset('images/solutions/fitness/member-experience.webp'),
        'closing' => asset('images/solutions/fitness/group-training.webp'),
    ];
@endphp

@extends('marketing.solution-page')
