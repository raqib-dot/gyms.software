@extends('layouts.app')

@section('title', 'Enquiries')

@section('content')
    <div
        id="admin-enquiries-root"
        data-admin-enquiries-entry="resources/js/admin-enquiries/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-enquiries-props">
        @json($enquiriesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Enquiries</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload to work the enquiry queue.</p>
        </div>
    </noscript>
@endsection
