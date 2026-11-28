@extends('layouts.app')

@section('title', 'Edit Class Type')

@push('scripts')
    @vite('resources/js/classes-edit/index.jsx')
@endpush

@section('content')
    <div id="class-edit-root"></div>

    <script @cspNonce type="application/json" id="class-edit-props">
        @json($classEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Edit Class Type</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
