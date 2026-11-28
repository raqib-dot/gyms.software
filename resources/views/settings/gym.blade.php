@extends('layouts.app')

@section('title', 'General Settings')

@section('content')
    <div id="settings-general-root"></div>

    <script @cspNonce type="application/json" id="settings-general-props">
        @json($generalSettings, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">General Settings</h1>
            <p class="app-page-sub">This page needs JavaScript. Turn it on and reload to edit your gym's details.</p>
            <p class="mt-4 text-sm"><a class="text-blue-600 underline" href="{{ route('settings.index') }}">Back to settings</a></p>
        </div>
    </noscript>
@endsection
