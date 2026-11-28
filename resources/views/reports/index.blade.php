@extends('layouts.app')

@section('title', 'Reports & Analytics')

@push('scripts')
    @vite('resources/js/reports-overview/index.jsx')
@endpush

@section('content')
    <div id="reports-overview-root"></div>

    <script @cspNonce type="application/json" id="reports-overview-props">
        @json($reportsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Reports & Analytics</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
