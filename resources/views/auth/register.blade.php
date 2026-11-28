@extends('layouts.app')

@section('title', 'Create Account')

@php
    $lockedEmail = (string) data_get($wizardState ?? [], 'locked_email', '');
    $verifiedEmail = (string) data_get($wizardState ?? [], 'verified_email', '');
    $invitedEmail = (string) data_get($wizardState ?? [], 'invited_email', '');
    $transactionalConsentGiven = (bool) data_get($wizardState ?? [], 'transactional_consent', false);
    $marketingConsentGiven = (bool) data_get($wizardState ?? [], 'marketing_consent', false);
    $showDetailsStep = $verifiedEmail !== '' || $errors->any();
    $initialStep = $showDetailsStep ? 'details' : ($lockedEmail !== '' ? 'otp' : 'email');
@endphp

@push('head')
<script @cspNonce>
    document.documentElement.classList.add('register-page');
</script>
<style>
    html.register-page,
    html.register-page body {
        min-height: 100%;
        background: #f6f8fb !important;
    }

    html.register-page body > .min-h-screen > footer {
        display: none !important;
    }

    html.register-page #main-content {
        min-height: 100vh;
    }

    .register-shell {
        min-height: 100vh;
        display: grid;
        grid-template-columns: minmax(27rem, 35rem) minmax(0, 1fr);
        background: #f6f8fb;
        color: #07111f;
    }

    .register-form-pane {
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 1.35rem;
        padding: 1.5rem clamp(1.5rem, 4vw, 3.25rem);
        background: #ffffff;
        border-right: 1px solid rgba(148, 163, 184, 0.28);
    }

    .register-brand {
        width: fit-content;
        display: inline-flex;
        align-items: center;
    }

    .register-brand img {
        height: 2.5rem;
        width: auto;
    }

    .register-copy {
        margin-top: auto;
        display: grid;
        gap: 0.55rem;
    }

    .register-eyebrow,
    .register-step-kicker,
    .register-side-kicker {
        margin: 0;
        color: #2563eb;
        font-size: 0.76rem;
        font-weight: 800;
        line-height: 1.3;
    }

    .register-title {
        margin: 0;
        color: #07111f;
        font-size: clamp(2rem, 4.2vw, 2.75rem);
        font-weight: 850;
        line-height: 1.03;
    }

    .register-nowrap {
        white-space: nowrap;
    }

    .register-subtitle {
        margin: 0;
        max-width: 29rem;
        color: #475569;
        font-size: 1rem;
        font-weight: 600;
        line-height: 1.65;
    }

    .register-stepper {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 0.5rem;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .register-stepper li {
        min-width: 0;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        background: #f8fafc;
        padding: 0.6rem;
        color: #64748b;
    }

    .register-stepper li.is-active,
    .register-stepper li.is-complete {
        border-color: rgba(37, 99, 235, 0.3);
        background: #eff6ff;
        color: #0f172a;
    }

    .register-step-number {
        display: inline-flex;
        width: 1.5rem;
        height: 1.5rem;
        align-items: center;
        justify-content: center;
        border-radius: 999px;
        background: #e2e8f0;
        color: #334155;
        font-size: 0.72rem;
        font-weight: 850;
    }

    .register-stepper li.is-active .register-step-number,
    .register-stepper li.is-complete .register-step-number {
        background: #006bff;
        color: #ffffff;
    }

    .register-step-label {
        display: block;
        margin-top: 0.35rem;
        overflow-wrap: anywhere;
        font-size: 0.76rem;
        font-weight: 850;
        line-height: 1.25;
    }

    .register-panel {
        display: grid;
        gap: 0.95rem;
        margin-bottom: auto;
    }

    .register-progress {
        height: 0.45rem;
        overflow: hidden;
        border-radius: 999px;
        background: #e2e8f0;
    }

    .register-progress-bar {
        height: 100%;
        border-radius: inherit;
        background: #006bff;
        transition: width 280ms ease;
    }

    .register-step {
        display: grid;
        gap: 0.8rem;
    }

    .register-step-heading {
        margin: 0;
        color: #0f172a;
        font-size: 1rem;
        font-weight: 850;
        line-height: 1.25;
    }

    .register-step-copy {
        margin: 0.35rem 0 0;
        color: #475569;
        font-size: 0.9rem;
        font-weight: 600;
        line-height: 1.55;
    }

    .register-form-grid,
    .register-form {
        display: grid;
        gap: 0.95rem;
    }

    .register-field {
        display: grid;
        gap: 0.4rem;
    }

    .register-label {
        color: #334155;
        font-size: 0.78rem;
        font-weight: 850;
        line-height: 1.3;
    }

    .register-input-wrap {
        position: relative;
        display: flex;
        align-items: center;
    }

    .register-input-icon {
        position: absolute;
        left: 0.9rem;
        color: #94a3b8;
        pointer-events: none;
    }

    .register-input {
        width: 100%;
        min-height: 3.2rem;
        border: 1.5px solid #dbe3ee;
        border-radius: 8px;
        background: #ffffff;
        padding: 0 1rem;
        color: #0f172a;
        font-size: 0.95rem;
        font-weight: 650;
        outline: 0;
        transition: border-color 140ms ease, box-shadow 140ms ease;
    }

    .register-input.has-icon {
        padding-left: 2.75rem;
    }

    .register-input:focus {
        border-color: #006bff;
        box-shadow: 0 0 0 4px rgba(0, 107, 255, 0.14);
    }

    .register-input::placeholder {
        color: #94a3b8;
    }

    .register-check {
        display: grid;
        grid-template-columns: 1rem minmax(0, 1fr);
        gap: 0.75rem;
        align-items: start;
        color: #334155;
        cursor: pointer;
    }

    .register-check input {
        width: 1rem;
        height: 1rem;
        margin-top: 0.18rem;
        flex-shrink: 0;
        accent-color: #006bff;
    }

    .register-check-title {
        display: block;
        color: #1e293b;
        font-size: 0.84rem;
        font-weight: 850;
        line-height: 1.35;
    }

    .register-check-copy {
        display: block;
        margin-top: 0.18rem;
        color: #64748b;
        font-size: 0.76rem;
        font-weight: 600;
        line-height: 1.45;
    }

    .register-actions {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 0.75rem;
    }

    .register-action,
    .register-secondary {
        display: inline-flex;
        min-height: 3.15rem;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        border-radius: 8px;
        padding: 0 1rem;
        font-size: 0.9rem;
        font-weight: 850;
        transition: transform 140ms ease, background 140ms ease, border-color 140ms ease;
    }

    .register-action {
        border: 1px solid #006bff;
        background: #006bff;
        color: #ffffff;
        box-shadow: 0 16px 34px rgba(0, 107, 255, 0.24);
    }

    .register-secondary {
        border: 1px solid #dbe3ee;
        background: #ffffff;
        color: #334155;
    }

    .register-action:hover,
    .register-secondary:hover {
        transform: translateY(-1px);
    }

    .register-action svg,
    .register-secondary svg {
        width: 1rem;
        height: 1rem;
        flex: 0 0 auto;
    }

    .register-message {
        border: 1px solid #dbeafe;
        border-radius: 8px;
        background: #eff6ff;
        padding: 0.9rem 1rem;
        color: #334155;
        font-size: 0.86rem;
        font-weight: 650;
        line-height: 1.5;
    }

    .register-message.is-error {
        border-color: #fecaca;
        background: #fef2f2;
        color: #b91c1c;
    }

    .register-message.is-success {
        border-color: #bbf7d0;
        background: #f0fdf4;
        color: #166534;
    }

    .register-error {
        margin: 0.25rem 0 0;
        color: #dc2626;
        font-size: 0.78rem;
        font-weight: 750;
    }

    .register-name-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 0.75rem;
    }

    .register-footer {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        color: #64748b;
        font-size: 0.84rem;
        font-weight: 650;
    }

    .register-footer a {
        color: #006bff;
        font-weight: 850;
    }

    .register-hero-pane {
        position: relative;
        min-width: 0;
        min-height: 100vh;
        display: flex;
        align-items: flex-end;
        overflow: hidden;
        isolation: isolate;
        background: #07111f;
        color: #ffffff;
    }

    .register-hero-image {
        position: absolute;
        inset: 0;
        z-index: -2;
        background-image: url('{{ asset('assets/images/trainers/personal-trainer-coaching-02.webp') }}');
        background-position: center;
        background-size: cover;
        filter: saturate(0.98) contrast(1.04);
    }

    .register-hero-pane::after {
        content: "";
        position: absolute;
        inset: 0;
        z-index: -1;
        background: linear-gradient(180deg, rgba(7, 17, 31, 0.24) 0%, rgba(7, 17, 31, 0.72) 54%, rgba(7, 17, 31, 0.94) 100%);
    }

    .register-hero-content {
        width: 100%;
        display: grid;
        gap: 1.5rem;
        padding: clamp(2rem, 5vw, 4rem);
    }

    .register-hero-text {
        max-width: 42rem;
        display: grid;
        gap: 0.75rem;
    }

    .register-hero-title {
        margin: 0;
        color: #ffffff;
        font-size: clamp(2rem, 4.6vw, 4rem);
        font-weight: 850;
        line-height: 1.02;
    }

    .register-hero-copy {
        margin: 0;
        max-width: 35rem;
        color: rgba(255, 255, 255, 0.78);
        font-size: 1rem;
        font-weight: 650;
        line-height: 1.65;
    }

    .register-preview-grid {
        display: grid;
        grid-template-columns: minmax(0, 1.1fr) minmax(15rem, 0.75fr);
        gap: 1rem;
        align-items: end;
    }

    .register-preview-card,
    .register-preview-list {
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 8px;
        background: rgba(7, 17, 31, 0.72);
        box-shadow: 0 24px 52px rgba(0, 0, 0, 0.28);
        backdrop-filter: blur(18px);
    }

    .register-preview-card {
        display: grid;
        gap: 1rem;
        padding: 1rem;
    }

    .register-preview-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
    }

    .register-preview-title {
        margin: 0;
        color: #ffffff;
        font-size: 0.9rem;
        font-weight: 850;
    }

    .register-preview-tag {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        border-radius: 999px;
        background: rgba(34, 197, 94, 0.14);
        padding: 0.35rem 0.65rem;
        color: #bbf7d0;
        font-size: 0.72rem;
        font-weight: 850;
    }

    .register-preview-rows {
        display: grid;
        gap: 0.65rem;
    }

    .register-preview-row {
        display: grid;
        grid-template-columns: 2rem minmax(0, 1fr) auto;
        gap: 0.75rem;
        align-items: center;
        border-radius: 8px;
        background: rgba(255, 255, 255, 0.08);
        padding: 0.75rem;
    }

    .register-preview-icon {
        display: inline-flex;
        width: 2rem;
        height: 2rem;
        align-items: center;
        justify-content: center;
        border-radius: 8px;
        background: rgba(0, 107, 255, 0.22);
        color: #bfdbfe;
    }

    .register-preview-icon svg {
        width: 1rem;
        height: 1rem;
    }

    .register-preview-row strong {
        display: block;
        color: #ffffff;
        font-size: 0.8rem;
        line-height: 1.3;
    }

    .register-preview-row span {
        color: rgba(255, 255, 255, 0.66);
        font-size: 0.72rem;
        font-weight: 650;
    }

    .register-preview-status {
        color: #93c5fd;
        font-size: 0.72rem;
        font-weight: 850;
        white-space: nowrap;
    }

    .register-preview-list {
        display: grid;
        gap: 0.7rem;
        padding: 1rem;
    }

    .register-preview-list p {
        margin: 0;
        color: rgba(255, 255, 255, 0.62);
        font-size: 0.75rem;
        font-weight: 700;
        line-height: 1.45;
    }

    .register-preview-list strong {
        display: block;
        color: #ffffff;
        font-size: 0.95rem;
        line-height: 1.35;
    }

    .hidden {
        display: none !important;
    }

    html.dark.register-page,
    html.dark.register-page body,
    html.dark.register-page .register-shell {
        background: #07111f !important;
        color: #f8fafc;
    }

    html.dark.register-page .register-form-pane {
        background: #0b1220;
        border-right-color: rgba(148, 163, 184, 0.22);
    }

    html.dark.register-page :is(.register-title, .register-step-heading, .register-check-title) {
        color: #f8fafc;
    }

    html.dark.register-page :is(.register-subtitle, .register-step-copy, .register-check-copy, .register-footer) {
        color: #aab4c5;
    }

    html.dark.register-page .register-stepper li,
    html.dark.register-page .register-secondary,
    html.dark.register-page .register-input {
        border-color: rgba(148, 163, 184, 0.24);
        background: rgba(15, 23, 42, 0.82);
        color: #f8fafc;
    }

    html.dark.register-page .register-stepper li.is-active,
    html.dark.register-page .register-stepper li.is-complete {
        border-color: rgba(96, 165, 250, 0.44);
        background: rgba(0, 107, 255, 0.16);
    }

    html.dark.register-page .register-message {
        border-color: rgba(96, 165, 250, 0.28);
        background: rgba(0, 107, 255, 0.12);
        color: #dbeafe;
    }

    @media (max-width: 1020px) {
        .register-shell {
            grid-template-columns: 1fr;
        }

        .register-form-pane {
            border-right: 0;
            border-bottom: 1px solid rgba(148, 163, 184, 0.28);
        }

        .register-copy {
            margin-top: 1rem;
        }

        .register-hero-pane {
            min-height: 28rem;
        }

        .register-preview-grid {
            grid-template-columns: 1fr;
        }
    }

    @media (max-width: 640px) {
        .register-form-pane {
            gap: 1.35rem;
            padding: 1.35rem 1rem 1.75rem;
        }

        .register-actions,
        .register-name-grid {
            grid-template-columns: 1fr;
        }

        .register-title {
            font-size: 2rem;
        }

        .register-footer {
            align-items: flex-start;
            flex-direction: column;
        }

        .register-hero-content {
            padding: 1.5rem 1rem;
        }

        .register-preview-row {
            grid-template-columns: 2rem minmax(0, 1fr);
        }

        .register-preview-status {
            grid-column: 2;
        }
    }
</style>
@endpush

@section('content')
<div class="register-shell" data-register-shell>
    <aside class="register-form-pane">
        <a class="register-brand" href="{{ route('home', absolute: false) }}" aria-label="gyms.software home">
            <img src="{{ asset('images/logo-black.png') }}" alt="Gyms Software">
        </a>

        <div class="register-copy">
            <p class="register-eyebrow">Gym owner registration</p>
            <h1 class="register-title">Start your <span class="register-nowrap">14-day</span> trial</h1>
            <p class="register-subtitle">Use your business email. We will send a code before asking for gym details.</p>
        </div>

        <ol class="register-stepper" data-registration-stepper aria-label="Registration steps">
            <li data-step-indicator="email" class="{{ $initialStep === 'email' ? 'is-active' : 'is-complete' }}">
                <span class="register-step-number">1</span>
                <span class="register-step-label">Verify email</span>
            </li>
            <li data-step-indicator="otp" class="{{ $initialStep === 'otp' ? 'is-active' : ($initialStep === 'details' ? 'is-complete' : '') }}">
                <span class="register-step-number">2</span>
                <span class="register-step-label">Enter code</span>
            </li>
            <li data-step-indicator="details" class="{{ $initialStep === 'details' ? 'is-active' : '' }}">
                <span class="register-step-number">3</span>
                <span class="register-step-label">Create account</span>
            </li>
        </ol>

        <div class="register-panel">
            <div class="register-progress" aria-hidden="true">
                <div
                    id="wizard-progress"
                    class="register-progress-bar"
                    style="width: {{ $initialStep === 'details' ? '100%' : ($initialStep === 'otp' ? '55%' : '12%') }};"
                ></div>
            </div>

            <section id="step-email" class="register-step {{ $initialStep === 'email' ? '' : 'hidden' }}">
                <div>
                    <p class="register-step-kicker">Step 1</p>
                    <h2 class="register-step-heading">Verify your email</h2>
                    <p class="register-step-copy">We will send a 6-digit code to this address.</p>
                </div>

                <div class="register-form-grid">
                    <div class="register-field">
                        <label for="signup-email" class="register-label">Business email</label>
                        <div class="register-input-wrap">
                            <span class="register-input-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="2" y="4" width="20" height="16" rx="3"/>
                                    <path d="m4 7 7.4 5.3a2 2 0 0 0 2.2 0L21 7"/>
                                </svg>
                            </span>
                            <input id="signup-email" type="email" value="{{ old('email', $verifiedEmail ?: ($lockedEmail ?: $invitedEmail)) }}" class="register-input has-icon" placeholder="owner@example.com" autocomplete="email">
                        </div>
                    </div>

                    <label class="register-check">
                        <input id="transactional-consent" type="checkbox" required @checked($transactionalConsentGiven)>
                        <span>
                            <span class="register-check-title">Send essential account emails *</span>
                            <span class="register-check-copy">Required for verification, account setup, billing notices, and support.</span>
                        </span>
                    </label>

                    <label class="register-check">
                        <input id="marketing-consent" type="checkbox" @checked($marketingConsentGiven)>
                        <span>
                            <span class="register-check-title">Send product and marketing updates</span>
                            <span class="register-check-copy">Optional product updates and offers.</span>
                        </span>
                    </label>

                    @error('transactional_consent')
                        <p class="register-error">{{ $message }}</p>
                    @enderror

                    <button type="button" id="send-otp-btn" class="register-action">
                        Send verification code
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M5 12h14"/>
                            <path d="m12 5 7 7-7 7"/>
                        </svg>
                    </button>
                </div>
            </section>

            <section id="step-otp" class="register-step {{ $initialStep === 'otp' ? '' : 'hidden' }}">
                <div>
                    <p class="register-step-kicker">Step 2</p>
                    <h2 class="register-step-heading">Enter your code</h2>
                    <p class="register-step-copy">Code sent to <span id="locked-email-label" style="font-weight:850;">{{ $lockedEmail }}</span></p>
                </div>

                <div class="register-form-grid">
                    <div class="register-field">
                        <label for="otp-code" class="register-label">6-digit code</label>
                        <input id="otp-code" type="text" maxlength="6" inputmode="numeric" autocomplete="one-time-code" class="register-input" style="text-align:center; font-size:1.15rem;" placeholder="123456">
                    </div>

                    <div class="register-actions">
                        <button type="button" id="resend-otp-btn" class="register-secondary">Resend</button>
                        <button type="button" id="verify-otp-btn" class="register-action">Verify code</button>
                    </div>

                    <button type="button" id="change-email-btn" class="register-secondary">Change email</button>
                </div>
            </section>

            <section id="step-details" class="register-step {{ $initialStep === 'details' ? '' : 'hidden' }}">
                <div>
                    <p class="register-step-kicker">Step 3</p>
                    <h2 class="register-step-heading">Create your owner account</h2>
                    <p class="register-step-copy">Verified email: <span id="verified-email-label" style="font-weight:850;">{{ $verifiedEmail }}</span></p>
                </div>

                <form method="POST" action="{{ route('register.store', absolute: false) }}" class="register-form">
                    @csrf

                    <div class="register-field">
                        <label for="gym_name" class="register-label">Gym name</label>
                        <input id="gym_name" name="gym_name" value="{{ old('gym_name') }}" class="register-input" required>
                        @error('gym_name')<p class="register-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="register-name-grid">
                        <div class="register-field">
                            <label for="first_name" class="register-label">First name</label>
                            <input id="first_name" name="first_name" value="{{ old('first_name') }}" class="register-input" required>
                            @error('first_name')<p class="register-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="register-field">
                            <label for="last_name" class="register-label">Last name</label>
                            <input id="last_name" name="last_name" value="{{ old('last_name') }}" class="register-input" required>
                            @error('last_name')<p class="register-error">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div class="register-field">
                        <label for="password" class="register-label">Password</label>
                        <input id="password" type="password" name="password" class="register-input @error('password') border-rose-400 @enderror" required autocomplete="new-password">
                        @error('password')<p class="register-error">{{ $message }}</p>@enderror
                    </div>

                    <div class="register-field">
                        <label for="password_confirmation" class="register-label">Confirm password</label>
                        <input id="password_confirmation" type="password" name="password_confirmation" class="register-input" required autocomplete="new-password">
                    </div>

                    <button type="submit" class="register-action">
                        Continue to package selection
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M5 12h14"/>
                            <path d="m12 5 7 7-7 7"/>
                        </svg>
                    </button>
                </form>
            </section>

            <div class="register-message" id="wizard-message">
                Start with your business email to receive a verification code.
            </div>
        </div>

        <p class="register-footer">
            <span>Already have an account?</span>
            <a href="{{ route('gym.login', absolute: false) }}">Sign in</a>
        </p>
    </aside>

    <section class="register-hero-pane" aria-label="Registration overview">
        <div class="register-hero-image" aria-hidden="true"></div>

        <div class="register-hero-content">
            <div class="register-hero-text">
                <p class="register-side-kicker">What happens next</p>
                <h2 class="register-hero-title">Email, account, package.</h2>
                <p class="register-hero-copy">After the code is confirmed, add your gym name and choose the package you want to start with.</p>
            </div>

            <div class="register-preview-grid">
                <div class="register-preview-card" aria-hidden="true">
                    <div class="register-preview-head">
                        <p class="register-preview-title">Registration checklist</p>
                        <span class="register-preview-tag">In progress</span>
                    </div>

                    <div class="register-preview-rows">
                        <div class="register-preview-row">
                            <span class="register-preview-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="3"/><path d="m4 7 7.4 5.3a2 2 0 0 0 2.2 0L21 7"/></svg>
                            </span>
                            <span>
                                <strong>Email verification</strong>
                                <span>Confirm the business email.</span>
                            </span>
                            <span class="register-preview-status">Step 1</span>
                        </div>
                        <div class="register-preview-row">
                            <span class="register-preview-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6"/><path d="M22 11h-6"/></svg>
                            </span>
                            <span>
                                <strong>Owner account</strong>
                                <span>Add the gym and owner details.</span>
                            </span>
                            <span class="register-preview-status">Step 3</span>
                        </div>
                        <div class="register-preview-row">
                            <span class="register-preview-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3 5 6v6c0 4 3 7 7 9 4-2 7-5 7-9V6l-7-3Z"/><path d="m9 12 2 2 4-5"/></svg>
                            </span>
                            <span>
                                <strong>Package selection</strong>
                                <span>Choose the package after the account is created.</span>
                            </span>
                            <span class="register-preview-status">Next</span>
                        </div>
                    </div>
                </div>

                <div class="register-preview-list">
                    <strong>Built for daily gym work.</strong>
                    <p>Members, classes, billing, check-in and reports are handled inside the platform after setup.</p>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection

@push('scripts')
<script @cspNonce>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const sendUrl = @json(route('register.otp.send', absolute: false));
    const verifyUrl = @json(route('register.otp.verify', absolute: false));
    const detailsVisibleInitially = @json($showDetailsStep);

    const stepEmail = document.getElementById('step-email');
    const stepOtp = document.getElementById('step-otp');
    const stepDetails = document.getElementById('step-details');
    const emailInput = document.getElementById('signup-email');
    const otpInput = document.getElementById('otp-code');
    const progress = document.getElementById('wizard-progress');
    const message = document.getElementById('wizard-message');
    const lockedLabel = document.getElementById('locked-email-label');
    const verifiedLabel = document.getElementById('verified-email-label');
    const stepIndicators = Array.from(document.querySelectorAll('[data-step-indicator]'));

    const setMessage = (text, tone = 'neutral') => {
        if (!message) return;
        message.textContent = text;
        message.className = 'register-message';

        if (tone === 'error') {
            message.classList.add('is-error');
            return;
        }

        if (tone === 'success') {
            message.classList.add('is-success');
        }
    };

    const syncStepper = (step) => {
        const order = ['email', 'otp', 'details'];
        const activeIndex = Math.max(0, order.indexOf(step));

        stepIndicators.forEach((indicator) => {
            const key = indicator.getAttribute('data-step-indicator') ?? '';
            const index = order.indexOf(key);
            indicator.classList.toggle('is-active', index === activeIndex);
            indicator.classList.toggle('is-complete', index >= 0 && index < activeIndex);
        });
    };

    const setStep = (step) => {
        syncStepper(step);

        if (step === 'email') {
            stepEmail?.classList.remove('hidden');
            stepOtp?.classList.add('hidden');
            stepDetails?.classList.add('hidden');
            if (progress) progress.style.width = '12%';
            return;
        }

        if (step === 'otp') {
            stepEmail?.classList.add('hidden');
            stepOtp?.classList.remove('hidden');
            stepDetails?.classList.add('hidden');
            if (progress) progress.style.width = '55%';
            return;
        }

        stepEmail?.classList.add('hidden');
        stepOtp?.classList.add('hidden');
        stepDetails?.classList.remove('hidden');
        if (progress) progress.style.width = '100%';
    };

    const postJson = async (url, payload) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify(payload),
        });

        let data = {};
        try {
            data = await response.json();
        } catch {
            data = {};
        }

        return { response, data };
    };

    document.getElementById('send-otp-btn')?.addEventListener('click', async () => {
        const email = (emailInput?.value ?? '').trim();
        const transactionalConsent = document.getElementById('transactional-consent')?.checked === true;
        const marketingConsent = document.getElementById('marketing-consent')?.checked === true;

        if (!email) {
            setMessage('Enter your business email first.', 'error');
            return;
        }

        if (!transactionalConsent) {
            setMessage('Accept essential account emails before requesting your verification code.', 'error');
            return;
        }

        setMessage('Sending verification code...');
        const { response, data } = await postJson(sendUrl, {
            email,
            transactional_consent: transactionalConsent,
            marketing_consent: marketingConsent,
        });

        if (data.redirect_url) {
            window.location.href = data.redirect_url;
            return;
        }

        if (!response.ok || !data.success) {
            setMessage(data.message ?? 'Unable to send verification code.', 'error');
            return;
        }

        if (lockedLabel) {
            lockedLabel.textContent = data.locked_email ?? email;
        }

        setStep('otp');
        setMessage('Verification code sent. Check your inbox.', 'success');
    });

    document.getElementById('resend-otp-btn')?.addEventListener('click', async () => {
        document.getElementById('send-otp-btn')?.click();
    });

    // Back to the email step so a mistyped address can be corrected. Sending
    // a code to the new address moves the session over to it.
    document.getElementById('change-email-btn')?.addEventListener('click', () => {
        if (otpInput) otpInput.value = '';
        setStep('email');
        setMessage('');
        emailInput?.focus();
        emailInput?.select();
    });

    document.getElementById('verify-otp-btn')?.addEventListener('click', async () => {
        const email = ((lockedLabel?.textContent ?? '') || (emailInput?.value ?? '')).trim();
        const otpCode = (otpInput?.value ?? '').trim();

        if (!email || !otpCode) {
            setMessage('Enter the 6-digit code to continue.', 'error');
            return;
        }

        setMessage('Verifying code...');
        const { response, data } = await postJson(verifyUrl, { email, otp_code: otpCode });

        // An email that already has an account is sent to reset its password
        // once the code shows the inbox is theirs.
        if (data.redirect_url) {
            window.location.href = data.redirect_url;
            return;
        }

        if (!response.ok || !data.success) {
            setMessage(data.message ?? 'Verification failed.', 'error');
            return;
        }

        if (verifiedLabel) {
            verifiedLabel.textContent = email;
        }

        setStep('details');
        setMessage('Email verified. Complete your account details.', 'success');
    });

    if (!detailsVisibleInitially) {
        if ((lockedLabel?.textContent ?? '').trim() !== '') {
            setStep('otp');
            return;
        }

        setStep('email');
        return;
    }

    setStep('details');
})();
</script>
@endpush
