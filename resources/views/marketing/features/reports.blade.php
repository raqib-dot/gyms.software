@php
    $solutionKey = 'reports';
    $solutionCopy = 'reports-feature';
    $solutionRoute = 'features.reports.localized';
    $solutionEntry = 'resources/js/marketing-feature-reports/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $solutionImages = [
        'hero' => asset('images/iron-paradise/dashboard-main.jpg'),
        'dashboard' => asset('images/iron-paradise/dashboard-main.jpg'),
        'revenue' => asset('images/iron-paradise/reports-attendance.jpg'),
        'membership' => asset('images/iron-paradise/reports-memberships.jpg'),
        'classes' => asset('images/iron-paradise/reports-classes.jpg'),
        'exports' => asset('images/iron-paradise/reports-attendance.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
