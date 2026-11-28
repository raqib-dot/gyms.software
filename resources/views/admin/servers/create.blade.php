@extends('layouts.app')

@section('title', 'Add Server Node')

@section('content')
    <div id="admin-server-node-create-root" data-admin-server-node-create-entry="resources/js/admin-server-node-create/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-server-node-create-props">
        @json($serverNodeCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card p-6">
            <h1 class="text-lg font-semibold">Register Server Node</h1>
            <p class="mt-2 text-sm text-gray-500">Turn on JavaScript to register a server node.</p>
            <a href="{{ route('admin.servers.index') }}" class="mt-4 inline-block text-sm font-semibold text-blue-600">Back to server nodes</a>
        </div>
    </noscript>
@endsection
