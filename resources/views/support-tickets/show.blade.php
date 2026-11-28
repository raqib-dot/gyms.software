@extends('layouts.app')

@section('title', ($ticketShowPayload['meta']['subject'] ?? 'Support Ticket').' — Support')

@push('scripts')
    @vite('resources/js/support-ticket-show/index.jsx')
@endpush

@section('content')
    <div id="support-ticket-show-root"></div>

    <script @cspNonce type="application/json" id="support-ticket-show-props">
        @json($ticketShowPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Support ticket</h1>
            <p class="app-page-sub">This page needs JavaScript. Enable it and reload.</p>
        </div>
    </noscript>
@endsection
