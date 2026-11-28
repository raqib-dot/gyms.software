@extends('layouts.app')

@section('title', 'Verify Email')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="4" width="20" height="16" rx="3" />
                    <path d="m4 7 7.4 5.3a2 2 0 0 0 2.2 0L21 7" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Email Verification</p>
            <h1 class="auth-simple-title">Verify your email</h1>
            <p class="auth-simple-subtitle">Before getting started, confirm your email address using the secure link we sent you.</p>
        </div>

        <div class="auth-simple-body">
            @if (session('status') == 'verification-link-sent')
                <div class="auth-simple-note">
                    A new verification link has been sent to your email address.
                </div>
            @endif

            <div class="grid gap-3">
                <form method="POST" action="{{ route('verification.send', absolute: false) }}">
                    @csrf
                    <button type="submit" class="auth-simple-action w-full">
                        Resend verification email
                    </button>
                </form>

                <form method="POST" action="{{ route('logout', absolute: false) }}">
                    @csrf
                    <button type="submit" class="auth-simple-secondary w-full">
                        Log out
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
