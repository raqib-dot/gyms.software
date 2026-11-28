@extends('layouts.app')

@section('title', ($scheduleShowPayload['session']['name'] ?? 'Session').' — Session')

@push('scripts')
    @vite('resources/js/schedule-show/index.jsx')
@endpush

@section('content')
    <div id="schedule-show-root"></div>

    <script @cspNonce type="application/json" id="schedule-show-props">
        @json($scheduleShowPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Session details</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
