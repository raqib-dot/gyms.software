@extends('layouts.app')

@section('title', __('pages/settings_integrations.title'))

@section('content')
    <div id="settings-integrations-root" data-settings-integrations-entry="resources/js/settings-integrations/index.jsx"></div>

    <script @cspNonce type="application/json" id="settings-integrations-props">
        @json($integrationsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">{{ __('pages/settings_integrations.title') }}</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to manage your gym's integrations.
                </p>
            </div>
        </div>
    </noscript>
@endsection
