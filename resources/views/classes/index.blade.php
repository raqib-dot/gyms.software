@extends('layouts.app')

@section('title', 'Classes')

@section('content')
    <div id="classes-root" data-classes-entry="resources/js/classes/index.jsx"></div>

    <script @cspNonce type="application/json" id="classes-props">
        @json($classesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Classes</h1>
            <p class="app-page-sub">JavaScript is required to read the timetable from this view.</p>
        </div>
    </noscript>
@endsection
