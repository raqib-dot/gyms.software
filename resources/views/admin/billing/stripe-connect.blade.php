@extends('layouts.app')

@section('title', 'Stripe Partner Overview')

@section('content')
    <div id="admin-stripe-connect-root" data-admin-stripe-connect-entry="resources/js/admin-stripe-connect/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-stripe-connect-props">
        @json($stripeConnectPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Stripe Partner Overview</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to manage the Stripe Connect partner integration.
                </p>
            </div>
        </div>
    </noscript>
@endsection
