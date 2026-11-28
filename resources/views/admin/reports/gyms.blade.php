@extends('layouts.app')

@section('title', __('admin.reports.gyms.title'))

@push('scripts')
    @vite('resources/js/admin-gym-reports/index.jsx')
@endpush

@section('content')
    <div
        id="admin-gym-reports-root"
        data-admin-gym-reports-entry="resources/js/admin-gym-reports/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-gym-reports-props">
        @json($gymReportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ __('admin.reports.gyms.title') }}</h1>
            <p class="app-page-sub">{{ __('admin.reports.gyms.javascript_required') }}</p>
        </div>
    </noscript>
@endsection
