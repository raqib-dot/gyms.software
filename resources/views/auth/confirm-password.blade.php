@extends('layouts.app')

@section('title', 'Confirm Password')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                    <path d="M12 15v2" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Secure Area</p>
            <h1 class="auth-simple-title">Confirm your password</h1>
            <p class="auth-simple-subtitle">This area contains sensitive account settings. Confirm your password before continuing.</p>
        </div>

        <div class="auth-simple-body">
            <form method="POST" action="{{ route('password.confirm', absolute: false) }}" class="auth-simple-form">
                @csrf

                <div>
                    <label for="password" class="auth-simple-label">Password</label>
                    <input id="password" type="password" name="password" class="auth-simple-input" required autocomplete="current-password">
                    @error('password')
                        <p class="auth-simple-error">{{ $message }}</p>
                    @enderror
                </div>

                <button type="submit" class="auth-simple-action w-full">
                    Confirm
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
