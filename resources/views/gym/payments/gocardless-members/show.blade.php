@extends('layouts.app')

@section('title', 'GoCardless Member')

@push('scripts')
    @vite('resources/js/gocardless-member-show/index.jsx')
@endpush

@section('content')
    <div id="gocardless-member-show-root"></div>

    <script @cspNonce type="application/json" id="gocardless-member-show-props">
        @json($gocardlessMemberPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">GoCardless member</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
