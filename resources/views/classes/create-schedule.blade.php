@extends('layouts.app')

@section('title', 'Schedule a Class')

@push('scripts')
    @vite('resources/js/classes-schedule-create/index.jsx')
@endpush

@section('content')
    <div id="schedule-create-root"></div>

    <script @cspNonce type="application/json" id="schedule-create-props">
        @json($scheduleCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Schedule a Class</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
