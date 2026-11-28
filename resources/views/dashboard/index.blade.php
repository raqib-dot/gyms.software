@extends('layouts.app')

@section('title', 'Dashboard')

@php
    $dashboardGym = app()->bound('current_gym_model')
        ? app('current_gym_model')
        : auth()->user()?->gym;
    $noCurrentPlan = $dashboardGym?->isNoCurrentPlan() ?? true;
@endphp

@section('content')
@if($noCurrentPlan)
<div class="space-y-8">
    <div class="rounded-2xl border border-amber-300 bg-amber-50 px-6 py-5 dark:border-amber-500/50 dark:bg-amber-500/10">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div>
                <p class="text-sm font-semibold uppercase tracking-wide text-amber-700 dark:text-amber-300">Action Required</p>
                <h2 class="mt-1 text-xl font-bold text-amber-900 dark:text-amber-100">No active paid plan</h2>
                <p class="mt-1 text-sm text-amber-800/90 dark:text-amber-200/90">Please select a plan in Billing to continue. Feature pages are disabled until an active paid plan is set.</p>
            </div>
            @can('manage-settings-hub')
            <a href="{{ route('settings.billing') }}"
               class="inline-flex items-center justify-center gap-2 rounded-xl bg-amber-600 px-5 py-3 text-sm font-semibold text-white transition hover:bg-amber-700 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 dark:focus:ring-offset-gray-900">
                <span>Go to Billing</span>
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                </svg>
            </a>
            @else
            {{-- Coach and front desk cannot open Billing, so do not send them to a 403. --}}
            <p class="text-sm font-semibold text-amber-900 dark:text-amber-100">Ask the gym owner to choose a plan in Billing.</p>
            @endcan
        </div>
    </div>
</div>
@else
<div id="modern-dashboard-root" class="app-page"></div>

<script @cspNonce id="modern-dashboard-data" type="application/json">
{!! json_encode($ownerDashboardPayload ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}
</script>
@endif
@endsection
