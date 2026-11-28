@extends('layouts.app')

@section('title', __('admin.reports.users.title'))

@push('scripts')
    @vite('resources/js/admin-user-reports/index.jsx')
@endpush

@section('content')
    <div
        id="admin-user-reports-root"
        data-admin-user-reports-entry="resources/js/admin-user-reports/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-user-reports-props">
        @json($userReportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ __('admin.reports.users.title') }}</h1>
            <p class="app-page-sub">{{ __('admin.reports.users.javascript_required') }}</p>
        </div>
    </noscript>
@endsection
