@extends('layouts.app')

@php
    $surface = (string) ($surface ?? request('surface', ''));
@endphp

@section('title', 'Reset Password')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 20h9" />
                    <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Secure Reset</p>
            <h1 class="auth-simple-title">Set a new password</h1>
            <p class="auth-simple-subtitle">Reset links are valid for 60 minutes. Choose a strong password you do not use elsewhere.</p>
        </div>

        <div class="auth-simple-body">
            <form method="POST" action="{{ route('password.store', absolute: false) }}" class="auth-simple-form">
                @csrf
                <input type="hidden" name="token" value="{{ $request->route('token') }}">
                @if ($surface !== '')
                    <input type="hidden" name="surface" value="{{ $surface }}">
                @endif
                @if ((string) $request->query('account', '') !== '')
                    {{-- Which of the accounts sharing this email the link resets. --}}
                    <input type="hidden" name="account" value="{{ (string) $request->query('account', '') }}">
                @endif

                <div>
                    <label for="email" class="auth-simple-label">Email address</label>
                    {{-- A refused post of email[]=x flashes an array back; printing it would answer with a 500. --}}
                    <input id="email" type="email" name="email" value="{{ is_string(old('email')) ? old('email') : (is_string($request->email) ? $request->email : '') }}" class="auth-simple-input" required autocomplete="username" autofocus>
                    @error('email')
                        <p class="auth-simple-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="password" class="auth-simple-label">New password</label>
                    <input id="password" type="password" name="password" class="auth-simple-input" required autocomplete="new-password">
                    @error('password')
                        <p class="auth-simple-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="password_confirmation" class="auth-simple-label">Confirm password</label>
                    <input id="password_confirmation" type="password" name="password_confirmation" class="auth-simple-input" required autocomplete="new-password">
                </div>

                <button type="submit" class="auth-simple-action w-full">
                    Reset password
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
