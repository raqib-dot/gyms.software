@extends('layouts.app')

@php
    $surface = (string) ($surface ?? request('surface', ''));
    $passwordEmailParams = $surface !== '' ? ['surface' => $surface] : [];
    $signInRoute = match ($surface) {
        'admin' => 'admin.login',
        'gym' => 'gym.login',
        'member' => 'member.login',
        // The plain /login route is a 404; gym sign-in loads on every host.
        default => 'gym.login',
    };
@endphp

@section('title', 'Forgot Password')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Account Recovery</p>
            <h1 class="auth-simple-title">Forgot your password?</h1>
            <p class="auth-simple-subtitle">Enter your account email and we'll send a secure reset link.</p>
        </div>

        <div class="auth-simple-body">
            @if (session('status'))
                <div class="auth-simple-note">
                    {{ session('status') }}
                </div>
            @endif

            <form method="POST" action="{{ route('password.email', $passwordEmailParams, absolute: false) }}" class="auth-simple-form">
                @csrf
                @if ($surface !== '')
                    <input type="hidden" name="surface" value="{{ $surface }}">
                @endif

                <div>
                    <label for="email" class="auth-simple-label">Email address</label>
                    <input id="email" type="email" name="email" value="{{ is_string(old('email')) ? old('email') : ($email ?? '') }}" class="auth-simple-input" required autofocus autocomplete="email">
                    @error('email')
                        <p class="auth-simple-error">{{ $message }}</p>
                    @enderror
                </div>

                <button type="submit" class="auth-simple-action w-full">
                    Send reset link
                </button>
            </form>

            <p class="auth-simple-footer">
                Remembered your password?
                <a href="{{ route($signInRoute, absolute: false) }}">Back to sign in</a>
            </p>
        </div>
    </div>
</div>
@endsection
