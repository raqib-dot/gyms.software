@extends('layouts.app')

@section('title', 'Email Templates')

@section('content')
    <div id="reach-templates-root" data-reach-templates-entry="resources/js/reach-templates/index.jsx"></div>

    <script @cspNonce type="application/json" id="reach-templates-props">
        @json($templatesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Email Templates</h1>
            <p class="app-page-sub">JavaScript is required to manage templates from this view.</p>
        </div>
    </noscript>
@endsection
