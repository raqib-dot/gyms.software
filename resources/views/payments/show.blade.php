@extends('layouts.app')

@section('title', 'Payment Details')

@push('scripts')
    @vite('resources/js/payment-show/index.jsx')
@endpush

@section('content')
    <div id="payment-show-root"></div>

    <script @cspNonce type="application/json" id="payment-show-props">
        @json($paymentDetailPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Payment details</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
