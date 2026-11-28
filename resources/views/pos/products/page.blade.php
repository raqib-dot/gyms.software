@extends('layouts.app')

@section('title', ($posProductsPayload['mode'] ?? 'list') === 'form' ? 'Product' : 'Products')

@push('scripts')
    @vite('resources/js/pos-products/index.jsx')
@endpush

@section('content')
    <div id="pos-products-root"></div>

    <script @cspNonce type="application/json" id="pos-products-props">
        @json($posProductsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Products</h1>
            <p class="app-page-sub">This page needs JavaScript. Turn it on and reload to manage what you sell.</p>
        </div>
    </noscript>
@endsection
