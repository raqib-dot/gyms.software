@extends('layouts.app')

@section('title', 'Revenue Reports')

@push('scripts')
    @vite('resources/js/admin-revenue-reports/index.jsx')
@endpush

@section('content')
    <div
        id="admin-revenue-reports-root"
        data-admin-revenue-reports-entry="resources/js/admin-revenue-reports/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-revenue-reports-props">
        @json($revenueReportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Revenue Reports</h1>
            <p class="app-page-sub">JavaScript is required to view this page.</p>
        </div>
    </noscript>
@endsection
