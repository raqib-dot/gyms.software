@extends('layouts.app')

@section('title', 'Create Gym Package')

@section('content')
    <div
        id="admin-package-create-root"
        data-admin-package-create-entry="resources/js/admin-package-create/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-package-create-props">
        @json($adminPackageCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Create Gym Package</h1>
            <p class="app-page-sub">JavaScript is required to create packages from this view.</p>
        </div>
    </noscript>
@endsection
