@extends('layouts.app')

@section('title', 'Downloads')

@section('content')
    <div id="kiosk-app-downloads-root"></div>

    <script @cspNonce type="application/json" id="kiosk-app-downloads-props">
        @json($downloadsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ __('owner_ui.kiosk_app.title') }}</h1>
            <p class="app-page-sub">{{ __('owner_ui.kiosk_app.javascript_required') }}</p>
        </div>
    </noscript>
@endsection
