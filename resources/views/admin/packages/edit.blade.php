@extends('layouts.app')

@section('title', 'Edit Package')

@section('content')
    <div
        id="admin-package-edit-root"
        data-admin-package-edit-entry="resources/js/admin-package-edit/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-package-edit-props">
        @json($adminPackageEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Edit Package</h1>
            <p class="app-page-sub">JavaScript is required to edit packages from this view.</p>
        </div>
    </noscript>
@endsection
