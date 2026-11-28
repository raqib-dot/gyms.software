@extends('layouts.app')

@section('title', 'Support Center')

@push('scripts')
    @vite('resources/js/support-tickets/index.jsx')
@endpush

@section('content')
    <div id="support-tickets-root"></div>

    <script @cspNonce type="application/json" id="support-tickets-props">
        @json($ticketsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Support Center</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
