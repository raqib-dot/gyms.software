@extends('layouts.app')

@section('title', 'Edit User')

@section('content')
    <div
        id="admin-user-edit-root"
        data-admin-user-edit-entry="resources/js/admin-user-edit/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-user-edit-props">
        @json($adminUserEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Edit User</h1>
            <p class="app-page-sub">JavaScript is required to edit users from this view.</p>
        </div>
    </noscript>
@endsection
