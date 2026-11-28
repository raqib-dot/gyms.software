@extends('layouts.app')

@section('title', 'Email History')

@section('content')
    <div id="admin-mail-history-root" data-admin-mail-history-entry="resources/js/admin-mail-history/index.jsx"></div>

    <script @cspNonce type="application/json" id="admin-mail-history-props">
        @json($mailHistoryPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="card">
            <div class="card-body">
                <h1 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Email History</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    This page needs JavaScript. Enable it and reload to browse the outbound email audit.
                </p>
            </div>
        </div>
    </noscript>
@endsection
