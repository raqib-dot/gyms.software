@extends('layouts.app')

@section('title', 'Automation Activity')

@push('scripts')
    @vite('resources/js/reach-automations/index.jsx')
@endpush

@section('content')
    <div
        id="reach-automations-root"
        data-reach-automations-entry="resources/js/reach-automations/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="reach-automations-props">
        @json($reachAutomationsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Automation Activity</h1>
            <p class="app-page-sub">JavaScript is required to view automation activity from this page.</p>
        </div>
    </noscript>
@endsection
