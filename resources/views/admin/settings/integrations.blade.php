@extends('layouts.app')

@section('title', 'Platform Integrations')

@section('content')
    <div id="admin-settings-integrations-root" data-admin-settings-integrations-entry="resources/js/admin-settings-integrations/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-settings-integrations-props">
        @json($adminIntegrationsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Platform Integrations</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to manage platform integrations.
                </p>
            </div>
        </div>
    </noscript>
@endsection
