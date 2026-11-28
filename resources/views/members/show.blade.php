@extends('layouts.app')

@section('title', $memberViewPayload['member']['name'] ?? $member->full_name)

@section('content')
    <div
        id="member-view-root"
        data-member-view-entry="resources/js/member-view/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="member-view-props">
        @json($memberViewPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ $memberViewPayload['member']['name'] ?? 'Member Details' }}</h1>
            <p class="app-page-sub">JavaScript is required to view this member profile.</p>
        </div>
    </noscript>
@endsection
