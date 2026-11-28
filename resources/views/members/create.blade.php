@extends('layouts.app')

@section('title', 'Add Member')

@push('scripts')
    @vite('resources/js/members-create/index.jsx')
@endpush

@section('content')
    <div id="member-create-root"></div>

    <script @cspNonce type="application/json" id="member-create-props">
        @json($memberCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Add New Member</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
