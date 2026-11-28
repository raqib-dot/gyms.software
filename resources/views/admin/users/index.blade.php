@extends('layouts.app')

@section('title', 'All Users')

@section('content')
    <div
        id="admin-users-root"
        data-admin-users-entry="resources/js/admin-users/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-users-props">
        @json($adminUsersPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">All Users</h1>
            <p class="app-page-sub">JavaScript is required to manage users from this view.</p>
        </div>
    </noscript>
@endsection
