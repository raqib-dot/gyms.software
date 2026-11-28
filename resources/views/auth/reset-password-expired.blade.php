@extends('layouts.app')

@php
    $surface = (string) ($surface ?? request('surface', ''));
    $requestLinkParams = ['email' => $email];
    if ($surface !== '') {
        $requestLinkParams['surface'] = $surface;
    }
@endphp

@section('title', 'Reset Link Expired')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 8v4" />
                    <path d="M12 16h.01" />
                    <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Reset Link Expired</p>
            <h1 class="auth-simple-title">This reset link has expired</h1>
            <p class="auth-simple-subtitle">For security, password reset links expire after 60 minutes. Request a new link to continue.</p>
        </div>

        <div class="auth-simple-body">
            <a href="{{ route('password.request', $requestLinkParams, absolute: false) }}" class="auth-simple-action w-full">
                Request a new reset link
            </a>
        </div>
    </div>
</div>
@endsection
