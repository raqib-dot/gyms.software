@extends('layouts.app')

@section('title', 'Membership Details')

@push('scripts')
    @vite('resources/js/membership-show/index.jsx')
@endpush

@section('content')
    <div id="membership-show-root"></div>

    <script @cspNonce type="application/json" id="membership-show-props">
        @json($membershipShowPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Membership details</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
