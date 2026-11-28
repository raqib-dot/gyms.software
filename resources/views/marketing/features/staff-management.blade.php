@php
    $solutionKey = 'staff-management';
    $solutionCopy = 'staff-management-feature';
    $solutionRoute = 'features.staff-management.localized';
    $solutionEntry = 'resources/js/marketing-feature-staff-management/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'team' => asset('images/features/staff-management/staff-team.jpg'),
        'hero' => asset('images/iron-paradise/classes-trainer-roster.jpg'),
        'matrix' => asset('images/iron-paradise/dashboard-main.jpg'),
        'roster' => asset('images/iron-paradise/classes-trainer-roster.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
