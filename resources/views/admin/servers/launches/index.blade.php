@extends('layouts.app')

@section('title', 'Node Launches')

@section('content')
    <div id="admin-node-launches-root" data-admin-node-launches-entry="resources/js/admin-node-launches/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-node-launches-props">
        @json($nodeLaunchesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Node Launches</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to view node provisioning launches.
                </p>
            </div>
        </div>
    </noscript>
@endsection
