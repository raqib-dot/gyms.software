@extends('layouts.app')

@section('title', 'Member Payments')

@section('content')
    <div id="settings-billing-root"></div>

    <script @cspNonce type="application/json" id="settings-billing-props">
        @json($billingSettings, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Member Payments</h1>
            <p class="app-page-sub">This page needs JavaScript. Turn it on and reload to manage payment methods and billing preferences.</p>
            <p class="mt-4 text-sm"><a class="text-blue-600 underline" href="{{ route('settings.index') }}">Back to settings</a></p>
        </div>
    </noscript>
@endsection
