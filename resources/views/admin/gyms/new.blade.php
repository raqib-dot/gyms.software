@extends('layouts.app')

@section('title', 'New Gyms')

@section('content')
    <div
        id="admin-new-gyms-root"
        data-admin-new-gyms-entry="resources/js/admin-new-gyms/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-new-gyms-props">
        @json($adminNewGymsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">New Gyms</h1>
            <p class="app-page-sub">JavaScript is required to monitor new gyms from this view.</p>
        </div>
    </noscript>
@endsection
