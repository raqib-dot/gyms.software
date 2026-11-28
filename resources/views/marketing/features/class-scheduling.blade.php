@php
    $solutionKey = 'class-scheduling';
    $solutionCopy = 'class-scheduling-feature';
    $solutionRoute = 'features.class-scheduling.localized';
    $solutionEntry = 'resources/js/marketing-feature-class-scheduling/index.jsx';
    $solutionClass = 'mf-page';
    $solutionActiveNav = 'features';
    $marketingNavigationDemo = true;
    $solutionImages = [
        'class' => asset('assets/images/classes/hiit-class-intense-01.webp'),
        'hero' => asset('images/iron-paradise/classes-weekly-schedule.jpg'),
        'schedule' => asset('images/iron-paradise/classes-weekly-schedule.jpg'),
        'roster' => asset('images/iron-paradise/classes-trainer-roster.jpg'),
        'reports' => asset('images/iron-paradise/reports-classes.jpg'),
    ];
@endphp

@extends('marketing.solution-page')
