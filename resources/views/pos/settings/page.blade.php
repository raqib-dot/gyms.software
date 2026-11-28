@extends('layouts.app')

@section('title', 'Till settings')

@push('scripts')
    @vite('resources/js/pos-settings/index.jsx')
@endpush

@section('content')
    <div id="pos-settings-root"></div>

    <script @cspNonce type="application/json" id="pos-settings-props">
        @json($posSettingsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Till settings</h1>
            <p class="app-page-sub">This page needs JavaScript. Turn it on and reload to set your tills up.</p>
        </div>
    </noscript>
@endsection
