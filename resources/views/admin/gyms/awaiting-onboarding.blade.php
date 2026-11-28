@extends('layouts.app')

@section('title', 'Awaiting Onboarding')

@section('content')
    <div
        id="admin-awaiting-onboarding-root"
        data-admin-awaiting-onboarding-entry="resources/js/admin-awaiting-onboarding/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-awaiting-onboarding-props">
        @json($adminAwaitingOnboardingPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Awaiting Onboarding</h1>
            <p class="app-page-sub">JavaScript is required to review gyms awaiting onboarding.</p>
        </div>
    </noscript>
@endsection
