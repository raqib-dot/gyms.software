@extends('layouts.app')

@section('title', 'Edit Gym')

@section('content')
    <div
        id="admin-gym-edit-root"
        data-admin-gym-edit-entry="resources/js/admin-gym-edit/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-gym-edit-props">
        @json($adminGymEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Edit Gym</h1>
            <p class="app-page-sub">JavaScript is required to edit gyms from this view.</p>
        </div>
    </noscript>
@endsection
