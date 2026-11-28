@extends('layouts.app')

@section('title', 'Two-Factor Verification')

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z" />
                    <path d="M9 12l2 2 4-4" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Two-Factor Verification</p>
            <h1 class="auth-simple-title">Confirm it is you</h1>
            <p class="auth-simple-subtitle">{{ __('auth.two_factor.prompt') }}</p>
        </div>

        <div class="auth-simple-body">
            <form method="POST" action="{{ route('two-factor.verify', absolute: false) }}" class="auth-simple-form">
                @csrf

                <div>
                    <label for="code" class="auth-simple-label">{{ __('auth.code') }}</label>
                    <input id="code" class="auth-simple-input text-center tracking-[0.32em]" type="text" name="code" inputmode="numeric" pattern="[0-9]*" maxlength="6" autofocus autocomplete="one-time-code">
                    @error('code')
                        <p class="auth-simple-error">{{ $message }}</p>
                    @enderror
                </div>

                @if ($recoveryCodesEnabled)
                    <div class="auth-simple-note">
                        {{ __('auth.two_factor.recovery_hint') }}
                    </div>

                    {{-- Recovery codes are 21 letters and digits, so they need their own box: the one above stops at 6 digits. --}}
                    <div>
                        <label for="recovery_code" class="auth-simple-label">{{ __('auth.two_factor.recovery_code') }}</label>
                        <input id="recovery_code" class="auth-simple-input" type="text" name="recovery_code" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
                        @error('recovery_code')
                            <p class="auth-simple-error">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                <div>
                    <x-cloudflare-turnstile />
                    @error('cf-turnstile-response')
                        <p class="auth-simple-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid gap-3 sm:grid-cols-[1fr_auto]">
                    <a class="auth-simple-secondary" href="{{ app(\App\Support\AuthSurfaceRedirector::class)->loginUrlForRequest(request()) }}">
                        {{ __('auth.back_to_login') }}
                    </a>
                    <button type="submit" class="auth-simple-action">
                        {{ __('auth.verify') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
