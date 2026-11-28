@extends('layouts.app')

@section('title', 'Email Packages')

@section('content')
    <div id="admin-email-packages-root"
         data-admin-email-packages-entry="resources/js/admin-email-packages/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-email-packages-props">
        @json($emailPackagesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <p class="text-sm text-neutral-500">
                    Email package management needs JavaScript. Enable JavaScript and reload the page.
                </p>
            </div>
        </div>
    </noscript>
@endsection
