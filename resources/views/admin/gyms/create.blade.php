@extends('layouts.app')

@section('title', 'Add New Gym')

@section('content')
    <div
        id="admin-gym-create-root"
        data-admin-gym-create-entry="resources/js/admin-gym-create/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-gym-create-props">
        @json($adminGymCreatePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Add New Gym</h1>
            <p class="app-page-sub">JavaScript is required to create gyms from this view.</p>
        </div>
    </noscript>
@endsection
