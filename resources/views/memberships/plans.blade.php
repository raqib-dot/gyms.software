@extends('layouts.app')

@section('title', 'Membership plans')

@section('content')
    <div id="plans-root" data-plans-entry="resources/js/plans/index.jsx"></div>

    <script @cspNonce type="application/json" id="plans-props">
        @json($plansPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Membership plans</h1>
            <p class="app-page-sub">JavaScript is required to manage plans from this view.</p>
        </div>
    </noscript>
@endsection
