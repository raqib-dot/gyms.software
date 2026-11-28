@extends('layouts.app')

@section('title', 'Gym Packages')

@push('scripts')
    @vite('resources/js/admin-packages/index.jsx')
@endpush

@section('content')
    <div
        id="admin-packages-root"
        data-admin-packages-entry="resources/js/admin-packages/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-packages-props">
        @json($adminPackagesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Gym Packages</h1>
            <p class="app-page-sub">JavaScript is required to manage packages from this view.</p>
        </div>
    </noscript>
@endsection
