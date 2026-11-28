@extends('layouts.app')

@section('title', 'GoCardless Members')

@push('scripts')
    @vite('resources/js/gocardless-members/index.jsx')
@endpush

@section('content')
    <div id="gocardless-members-root"></div>

    <script @cspNonce type="application/json" id="gocardless-members-props">
        @json($gocardlessMembersPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">GoCardless members</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
