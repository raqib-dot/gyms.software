@extends('layouts.app')

@section('title', 'Platform Billing')

@section('content')
    <div id="admin-platform-billing-root"
         data-admin-platform-billing-entry="resources/js/admin-platform-billing/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-platform-billing-props">
        @json($platformBillingPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <p class="text-sm text-neutral-500">
                    Platform billing needs JavaScript. Enable JavaScript and reload the page.
                </p>
            </div>
        </div>
    </noscript>
@endsection
