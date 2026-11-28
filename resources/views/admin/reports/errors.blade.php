@extends('layouts.app')

@section('title', 'Error Reports')

@push('scripts')
    @vite('resources/js/admin-error-reports/index.jsx')
@endpush

@section('content')
    <div
        id="admin-error-reports-root"
        data-admin-error-reports-entry="resources/js/admin-error-reports/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-error-reports-props">
        @json($errorReportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Error Reports</h1>
            <p class="app-page-sub">JavaScript is required to view this page.</p>
        </div>
    </noscript>
@endsection
