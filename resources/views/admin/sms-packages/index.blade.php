@extends('layouts.app')

@section('title', 'SMS Packages')

@section('content')
    <div id="admin-sms-packages-root"
         data-admin-sms-packages-entry="resources/js/admin-sms-packages/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-sms-packages-props">
        @json($smsPackagesPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <p class="text-sm text-neutral-500">
                    Managing SMS packages needs JavaScript. Enable JavaScript and reload the page.
                </p>
            </div>
        </div>
    </noscript>
@endsection
