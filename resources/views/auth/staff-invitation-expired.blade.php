@extends('layouts.app')

@section('title', 'Invitation Unavailable')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
                    <circle cx="9" cy="7" r="4" />
                    <path d="m17 8 5 5" />
                    <path d="m22 8-5 5" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Staff Invitation</p>
            <h1 class="auth-simple-title">This invite is no longer available</h1>
            <p class="auth-simple-subtitle">The invitation link expired, was already accepted, or was revoked. Ask the gym owner to send a new invite.</p>
        </div>

        @if(!empty($loginUrl))
            <div class="auth-simple-body">
                <a href="{{ $loginUrl }}" class="auth-simple-action w-full">
                    Open login
                </a>
            </div>
        @endif
    </div>
</div>
@endsection
