@extends('layouts.app')

@section('title', 'Edit ' . $member->full_name)

@push('scripts')
    @vite('resources/js/members-edit/index.jsx')
@endpush

@section('content')
    <div id="member-edit-root"></div>

    <script @cspNonce type="application/json" id="member-edit-props">
        @json($memberEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Edit {{ $member->full_name }}</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
