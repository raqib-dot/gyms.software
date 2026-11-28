@extends('layouts.app')

@section('title', __('dashboard.activity.title'))

@push('scripts')
    @vite('resources/js/dashboard-activity/index.jsx')
@endpush

@section('content')
    <div
        id="dashboard-activity-root"
        data-dashboard-activity-entry="resources/js/dashboard-activity/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="dashboard-activity-props">
        @json($activityPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ __('dashboard.activity.title') }}</h1>
            <p class="app-page-sub">{{ __('dashboard.activity.javascript_required') }}</p>
        </div>
    </noscript>
@endsection
