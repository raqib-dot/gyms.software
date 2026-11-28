@extends('layouts.app')

@section('title', $server->name)

@section('content')
    <div id="admin-server-node-view-root" data-admin-server-node-view-entry="resources/js/admin-server-node-view/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-server-node-view-props">
        @json($serverNodePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">{{ $server->name }}</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to manage this server node.
                </p>
            </div>
        </div>
    </noscript>
@endsection
