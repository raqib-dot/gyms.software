@extends('layouts.app')

@section('title', 'Member Support')

@push('scripts')
    @vite('resources/js/member-support/index.jsx')
@endpush

@section('content')
    <div id="member-support-root"></div>

    <script @cspNonce type="application/json" id="member-support-props">
        @json($memberSupportPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Member Support</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
