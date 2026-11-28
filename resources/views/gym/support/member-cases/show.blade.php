@extends('layouts.app')

@section('title', 'Member Support Case')

@push('scripts')
    @vite('resources/js/member-support-show/index.jsx')
@endpush

@section('content')
    <div id="member-support-show-root"></div>

    <script @cspNonce type="application/json" id="member-support-show-props">
        @json($memberSupportCasePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Member Support Case</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
