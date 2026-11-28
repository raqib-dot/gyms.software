@extends('layouts.app')

@section('title', 'Launch New Node')

@section('content')
    <div id="admin-server-launch-root"></div>

    <script @cspNonce type="application/json" id="admin-server-launch-props">
        @json($adminServerLaunchPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Launch New Node</h1>
            <p class="app-page-sub">JavaScript is required to launch nodes from this view.</p>
        </div>
    </noscript>
@endsection
