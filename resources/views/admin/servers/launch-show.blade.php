@extends('layouts.app')

@section('title', 'Node Launch #' . $launch->id)

@section('content')
    <div id="admin-node-launch-root" data-admin-node-launch-entry="resources/js/admin-node-launch/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-node-launch-props">
        @json($nodeLaunchPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Node Launch #{{ $launch->id }}</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to follow the launch progress.
                </p>
                <p class="mt-3 text-sm text-neutral-700 dark:text-neutral-300">
                    Status: {{ $launch->status }} — {{ (int) $launch->progress_percent }}%
                    @if($launch->message) — {{ $launch->message }} @endif
                </p>
                <a href="{{ route('admin.servers.index') }}" class="btn-secondary mt-4 inline-flex">Back to Servers</a>
            </div>
        </div>
    </noscript>
@endsection
