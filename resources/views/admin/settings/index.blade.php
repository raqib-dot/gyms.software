@extends('layouts.app')

@section('title', 'System Settings')

@section('content')
    <div
        id="admin-system-settings-root"
        data-admin-system-settings-entry="resources/js/admin-system-settings/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-system-settings-props">
        @json($systemSettingsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">System Settings</h1>
            <p class="app-page-sub">JavaScript is required to manage system settings from this view.</p>
        </div>
    </noscript>
@endsection
