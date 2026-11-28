@extends('layouts.app')

@section('title', 'All members')

@section('content')
    <div id="members-root" data-members-entry="resources/js/members/index.jsx"></div>

    <script @cspNonce type="application/json" id="members-props">
        @json($membersPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">All members</h1>
            <p class="app-page-sub">JavaScript is required to manage members from this view.</p>
        </div>
    </noscript>
@endsection
