@extends('layouts.app')

@section('title', 'Create Class')

@push('scripts')
    @vite('resources/js/classes-create/index.jsx')
@endpush

@section('content')
    <div id="class-create-root"></div>

    <script @cspNonce type="application/json" id="class-create-props">
        @json($classCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Create Class</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
