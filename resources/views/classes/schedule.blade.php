@extends('layouts.app')

@section('title', 'Class Schedule')

@section('content')
    <div id="class-schedule-root" data-schedule-entry="resources/js/class-schedule/index.jsx"></div>

    <script @cspNonce type="application/json" id="class-schedule-props">
        @json($schedulePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Class Schedule</h1>
            <p class="app-page-sub">JavaScript is required to read the timetable from this view.</p>
        </div>
    </noscript>
@endsection
