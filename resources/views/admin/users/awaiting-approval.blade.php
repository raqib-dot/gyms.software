@extends('layouts.app')

@section('title', 'Awaiting Approval')

@section('content')
    <div
        id="admin-awaiting-approval-root"
        data-admin-awaiting-approval-entry="resources/js/admin-awaiting-approval/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-awaiting-approval-props">
        @json($adminAwaitingApprovalPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Awaiting Approval</h1>
            <p class="app-page-sub">JavaScript is required to review pending signup approvals from this view.</p>
        </div>
    </noscript>
@endsection
