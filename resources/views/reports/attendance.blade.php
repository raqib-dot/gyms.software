@extends('layouts.app')

@section('title', 'Attendance Report')

@push('scripts')
    @vite('resources/js/attendance-report/index.jsx')
@endpush

@section('content')
    <div id="attendance-report-root"></div>

    <script @cspNonce type="application/json" id="attendance-report-props">
        @json($attendancePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Attendance Report</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
