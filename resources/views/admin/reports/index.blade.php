@extends('layouts.app')

@section('title', 'System Reports')

@push('scripts')
    @vite('resources/js/admin-system-reports/index.jsx')
@endpush

@section('content')
    <div
        id="admin-system-reports-root"
        data-admin-system-reports-entry="resources/js/admin-system-reports/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-system-reports-props">
        @json($systemReportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">System Reports</h1>
            <p class="app-page-sub">JavaScript is required to view this page.</p>
        </div>
    </noscript>
@endsection
