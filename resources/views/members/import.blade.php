@extends('layouts.app')

@section('title', 'Import Members')

@push('scripts')
    @vite('resources/js/members-import/index.jsx')
@endpush

@section('content')
    <div id="member-import-root"></div>

    <script @cspNonce type="application/json" id="member-import-props">
        @json($memberImportPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Import Members</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
