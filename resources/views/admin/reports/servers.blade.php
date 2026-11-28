@extends('layouts.app')

@section('title', 'Server Reports')

@push('scripts')
    @vite('resources/js/admin-server-reports/index.jsx')
@endpush

@section('content')
    <div
        id="admin-server-reports-root"
        data-admin-server-reports-entry="resources/js/admin-server-reports/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-server-reports-props">
        @json($serverReportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Server Reports</h1>
            <p class="app-page-sub">JavaScript is required to view this page.</p>
        </div>
    </noscript>
@endsection
