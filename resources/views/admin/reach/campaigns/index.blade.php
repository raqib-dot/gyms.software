@extends('layouts.app')

@section('title', 'Platform Email Campaigns')

@section('content')
    <div id="admin-reach-campaigns-root"
         data-admin-reach-campaigns-entry="resources/js/admin-reach-campaigns/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-reach-campaigns-props">
        @json($reachCampaignsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <p class="text-sm text-neutral-500">
                    Email campaigns need JavaScript. Enable JavaScript and reload the page.
                </p>
            </div>
        </div>
    </noscript>
@endsection
