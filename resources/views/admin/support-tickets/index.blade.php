@extends('layouts.app')

@section('title', 'Support Centre')

@section('content')
    <div
        id="admin-support-centre-root"
        data-admin-support-centre-entry="resources/js/admin-support-centre/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-support-centre-props">
        @json($adminSupportCentrePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Support Centre</h1>
            <p class="app-page-sub">JavaScript is required to view the React support centre.</p>
        </div>
    </noscript>
@endsection
