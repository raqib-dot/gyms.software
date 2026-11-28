@extends('layouts.app')

@section('title', 'Membership Report')

@push('scripts')
    @vite('resources/js/membership-report/index.jsx')
@endpush

@section('content')
    <div id="membership-report-root"></div>

    <script @cspNonce type="application/json" id="membership-report-props">
        @json($membershipPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Membership Report</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
