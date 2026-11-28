@extends('layouts.app')

@section('title', 'Package Add-ons')

@push('scripts')
    @vite('resources/js/admin/addons/index.jsx')
@endpush

@section('content')
    <div
        id="admin-addons-root"
        data-admin-addons-entry="resources/js/admin/addons/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-addons-props">
        @json($adminAddonsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Package Add-ons</h1>
            <p class="app-page-sub">JavaScript is required to manage package add-ons from this view.</p>
        </div>
    </noscript>
@endsection
