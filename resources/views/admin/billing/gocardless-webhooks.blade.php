@extends('layouts.app')

@section('title', 'GoCardless Webhook Diagnostics')

@section('content')
    <div id="admin-gocardless-webhooks-root" data-admin-gocardless-webhooks-entry="resources/js/admin-gocardless-webhooks/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-gocardless-webhooks-props">
        @json($webhooksPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">GoCardless Webhook Diagnostics</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to view webhook deliveries.
                </p>
            </div>
        </div>
    </noscript>
@endsection
