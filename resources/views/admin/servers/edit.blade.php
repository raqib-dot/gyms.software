@extends('layouts.app')

@section('title', 'Edit ' . $server->name)

@section('content')
    <div id="admin-server-node-edit-root" data-admin-server-node-edit-entry="resources/js/admin-server-node-edit/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-server-node-edit-props">
        @json($serverNodeEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card p-6">
            <h1 class="text-lg font-semibold">Edit {{ $server->name }}</h1>
            <p class="mt-2 text-sm text-gray-500">Turn on JavaScript to edit this server node.</p>
            <a href="{{ route('admin.servers.show', $server) }}" class="mt-4 inline-block text-sm font-semibold text-blue-600">Back to node details</a>
        </div>
    </noscript>
@endsection
