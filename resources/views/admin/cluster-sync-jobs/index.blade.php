@extends('layouts.app')

@section('title', 'Cluster Sync Queue')

@section('content')
    <div id="admin-cluster-sync-queue-root" data-admin-cluster-sync-queue-entry="resources/js/admin-cluster-sync-queue/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-cluster-sync-queue-props">
        @json($syncQueuePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Cluster Sync Queue</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to view cross-node sync deliveries.
                </p>
            </div>
        </div>
    </noscript>
@endsection
