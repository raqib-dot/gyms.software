@extends('layouts.app')

@section('title', 'Email Templates')

@section('content')
    <div id="admin-reach-templates-root"
         data-admin-reach-templates-entry="resources/js/admin-reach-templates/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-reach-templates-props">
        @json($reachTemplatesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <p class="text-sm text-neutral-500">
                    Email templates need JavaScript. Enable JavaScript and reload the page.
                </p>
            </div>
        </div>
    </noscript>
@endsection
