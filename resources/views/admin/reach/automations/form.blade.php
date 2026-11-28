@extends('layouts.app')

@section('title', ($reachAutomationsPayload['mode'] ?? 'create') === 'edit' ? 'Edit Automation' : 'New Automation')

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
            <h1 class="app-page-title">Automations</h1>
            <p class="app-page-sub">JavaScript is required to manage automation workflows from this view.</p>
        </div>
    </noscript>
@endsection
