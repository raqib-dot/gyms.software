@extends('layouts.app')

@section('title', __('settings.notifications_page.title'))

@section('content')
    <div id="settings-notifications-root"></div>

    <script @cspNonce type="application/json" id="settings-notifications-props">
        @json($notificationSettings, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ __('settings.notifications_page.title') }}</h1>
            <p class="app-page-sub">{{ __('settings.notifications_page.js_required') }}</p>
            <p class="mt-4 text-sm"><a class="text-blue-600 underline" href="{{ route('settings.index') }}">{{ __('settings.notifications_page.back') }}</a></p>
        </div>
    </noscript>
@endsection
