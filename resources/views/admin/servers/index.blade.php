@extends('layouts.app')

@section('title', 'Server Nodes')

@section('content')
    <div id="admin-server-nodes-root" data-admin-server-nodes-entry="resources/js/admin-server-nodes/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-server-nodes-props">
        @json($serverNodesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Server Nodes</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to monitor the cluster.
                </p>
            </div>
        </div>
    </noscript>
@endsection
