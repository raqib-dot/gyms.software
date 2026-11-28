@extends('layouts.app')

@section('title', 'Settings')

@section('content')
    <div id="settings-overview-root" data-settings-overview-entry="resources/js/settings-overview/index.jsx"></div>

    <script @cspNonce type="application/json" id="settings-overview-props">
        @json($settingsOverview, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Settings</h1>
            <p class="app-page-sub">This page needs JavaScript. Turn it on and reload to manage your gym settings.</p>
            <ul class="mt-4 space-y-2 text-sm">
                <li><a class="text-blue-600 underline" href="{{ route('settings.gym') }}">Gym Settings</a></li>
                <li><a class="text-blue-600 underline" href="{{ route('settings.billing') }}">Billing</a></li>
                <li><a class="text-blue-600 underline" href="{{ route('settings.notifications') }}">Notifications</a></li>
                <li><a class="text-blue-600 underline" href="{{ route('settings.integrations') }}">Integrations</a></li>
            </ul>
        </div>
    </noscript>
@endsection
