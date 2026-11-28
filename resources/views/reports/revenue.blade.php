@extends('layouts.app')

@section('title', 'Revenue Report')

@push('scripts')
    @vite('resources/js/revenue-report/index.jsx')
@endpush

@section('content')
    <div id="revenue-report-root"></div>

    <script @cspNonce type="application/json" id="revenue-report-props">
        @json($revenuePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Revenue Report</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
