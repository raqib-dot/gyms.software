@extends('layouts.app')

@section('title', $classShowPayload['class']['name'] ?? 'Class Details')

@push('scripts')
    @vite('resources/js/classes-show/index.jsx')
@endpush

@section('content')
    <div id="classes-show-root"></div>

    <script @cspNonce type="application/json" id="classes-show-props">
        @json($classShowPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Class details</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
