@extends('layouts.app')

@section('title', 'Trainers')

@section('content')
    <div id="trainers-root" data-trainers-entry="resources/js/trainers/index.jsx"></div>

    <script @cspNonce type="application/json" id="trainers-props">
        @json($trainersPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Trainers</h1>
            <p class="app-page-sub">JavaScript is required to read the trainer list from this view.</p>
        </div>
    </noscript>
@endsection
