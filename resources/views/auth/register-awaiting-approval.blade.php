@extends('layouts.app')

@section('title', 'Awaiting Approval')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 6 9 17l-5-5" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Registration Received</p>
            <h1 class="auth-simple-title">Your account is awaiting approval</h1>
            <p class="auth-simple-subtitle">Please look out for an activation email within 24 hours. You can safely close this page.</p>
        </div>
    </div>
</div>
@endsection
