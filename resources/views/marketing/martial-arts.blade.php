@php
    $solutionKey = 'martial-arts';
    $solutionCopy = 'martial-arts-solutions';
    $solutionRoute = 'solutions.martial-arts.localized';
    $solutionEntry = 'resources/js/marketing-martial-arts/index.jsx';
    $solutionClass = 'bx-page ma-page';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'booking' => asset('images/solutions/martial-arts/class-booking.webp'),
        'engagement' => asset('images/solutions/martial-arts/student-experience.webp'),
        'closing' => asset('images/solutions/martial-arts/martial-arts-training.webp'),
    ];
@endphp

@extends('marketing.solution-page')
