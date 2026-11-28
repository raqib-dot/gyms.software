@extends('layouts.app')

@section('title', $adminAddonCreatePayload['meta']['title'] ?? 'Create Add-on')

@push('scripts')
    @vite('resources/js/admin/addons/create.jsx')
@endpush

@section('content')
    <div
        id="admin-addon-create-root"
        data-admin-addon-create-entry="resources/js/admin/addons/create.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-addon-create-props">
        @json($adminAddonCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ $adminAddonCreatePayload['meta']['title'] ?? 'Create Add-on' }}</h1>
            <p class="app-page-sub">This page needs JavaScript switched on.</p>
        </div>
    </noscript>
@endsection
