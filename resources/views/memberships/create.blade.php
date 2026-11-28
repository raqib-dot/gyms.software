@extends('layouts.app')

@section('title', 'Create Membership')

@push('scripts')
    @vite('resources/js/memberships-create/index.jsx')
@endpush

@section('content')
    <div id="membership-create-root"></div>

    <script @cspNonce type="application/json" id="membership-create-props">
        @json($membershipCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Create Membership</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
