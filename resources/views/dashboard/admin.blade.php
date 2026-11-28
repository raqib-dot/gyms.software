@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    <div
        id="admin-dashboard-root"
        data-admin-dashboard-entry="resources/js/admin-dashboard/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-dashboard-props">
        @json($adminDashboardPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Super Admin Dashboard</h1>
            <p class="app-page-sub">JavaScript is required to view this dashboard.</p>
        </div>
    </noscript>
@endsection
