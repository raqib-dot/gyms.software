@extends('layouts.app')

@php
    $gymName = trim((string) ($gymName ?? ($gym?->name ?? 'Your gym')));
    $hostUrl = (string) ($hostUrl ?? '');
    $hostLabel = trim((string) ($hostLabel ?? $hostUrl));
    $showSignOut = (bool) ($showSignOut ?? false);
@endphp

@section('title', 'Continue On ' . $gymName)

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="M12 8v4l3 3"/>
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Gym host sign-in</p>
            <h1 class="auth-simple-title">Continue to {{ $gymName }}</h1>
            <p class="auth-simple-subtitle">Use your gym host below for day-to-day sign-in.</p>
        </div>

        <div class="auth-simple-body">
            <a href="{{ $hostUrl }}" style="
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 1rem;
                padding: 1rem 1.1rem;
                border-radius: 18px;
                border: 1px solid #e2e8f0;
                background: #f8fafc;
                color: #0f172a;
                text-decoration: none;
                transition: background 160ms ease, border-color 160ms ease;
            ">
                <div>
                    <strong style="display:block; font-size:1rem; font-weight:700;">{{ $hostLabel }}</strong>
                    <span style="display:block; font-size:0.88rem; color:#64748b; word-break:break-all;">{{ $hostUrl }}</span>
                </div>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M7 17L17 7M9 7h8v8"/>
                </svg>
            </a>

            <a href="{{ $hostUrl }}" class="auth-simple-action w-full">
                Open {{ $gymName }} host
            </a>

            @if ($showSignOut)
                <form method="POST" action="{{ route('logout', absolute: false) }}">
                    @csrf
                    <button class="auth-simple-secondary w-full" type="submit">Sign out</button>
                </form>
            @else
                <a class="auth-simple-secondary w-full" href="{{ route('gym.login', absolute: false) }}">Back to sign-in</a>
            @endif
        </div>
    </div>
</div>
@endsection
