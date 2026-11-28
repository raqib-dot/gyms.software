@extends('layouts.app')

@section('title', 'Email Shop')

@section('content')
<div class="space-y-6 w-full">
    <!-- Hero -->
    <div class="app-shop-hero">
        <div>
            <span class="app-shop-hero-eyebrow">Shop</span>
            <h1 class="app-shop-hero-title">Email</h1>
            <p class="app-shop-hero-sub">This addon will be used to buy additional email usage for your gym once the purchasing flow is ready.</p>
        </div>
        <div class="app-shop-hero-actions">
            <span class="app-pill app-pill-warn" style="font-size:13px;padding:6px 14px;">Placeholder view</span>
        </div>
    </div>

    <div class="app-empty">
        <h4>Additional email usage coming soon</h4>
        <p>This page is intentionally empty for now and will later handle extra email usage purchases.</p>
    </div>
</div>
@endsection
