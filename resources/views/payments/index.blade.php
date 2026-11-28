@extends('layouts.app')

@section('title', 'Payments')

@section('content')
    <div id="payments-root" data-payments-entry="resources/js/payments/index.jsx"></div>

    <script @cspNonce type="application/json" id="payments-props">
        @json($paymentsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Payments</h1>
            <p class="app-page-sub">JavaScript is required to view the payments ledger.</p>
        </div>
    </noscript>
@endsection
