@php
    $solutionKey = 'gyms';
    $solutionCopy = 'gym-solutions';
    $solutionRoute = 'solutions.gyms.localized';
    $solutionEntry = 'resources/js/marketing-gyms/index.jsx';
    $solutionImages = [
        'hero' => asset('images/solutions/gyms/hero-pexels-6550840.jpg'),
        'checkin' => asset('images/solutions/gyms/checkin-pexels-3757941.jpg'),
        'community' => asset('images/solutions/gyms/community-pexels-6285245.jpg'),
        'equipment' => asset('images/solutions/gyms/equipment-pexels-8611937.jpg'),
        'memberPass' => asset('images/solutions/gyms/demo-member-pass.svg'),
    ];
@endphp

@extends('marketing.solution-page')
