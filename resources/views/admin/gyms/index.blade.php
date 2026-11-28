@extends('layouts.app')

@section('title', 'All Gyms')

@section('content')
    <div
        id="admin-gyms-root"
        data-admin-gyms-entry="resources/js/admin-gyms/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-gyms-props">
        @json($adminGymsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">All Gyms</h1>
            <p class="app-page-sub">JavaScript is required to manage gyms from this view.</p>
        </div>
    </noscript>
@endsection
