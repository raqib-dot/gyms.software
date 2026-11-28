@extends('layouts.app')

@section('title', 'Staff')

@section('content')
    <div id="staff-root" data-staff-entry="resources/js/staff/index.jsx"></div>

    <script @cspNonce type="application/json" id="staff-props">
        @json($staffPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Staff</h1>
            <p class="app-page-sub">JavaScript is required to manage staff from this page.</p>
        </div>
    </noscript>
@endsection
