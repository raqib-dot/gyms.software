@extends('layouts.app')

@php
    $surface = (string) ($loginSurface ?? 'owner');
    $isAdminSurface = (bool) ($isAdminLoginSurface ?? ($surface === 'admin'));
    $loginRouteName = (string) ($loginActionRoute ?? ($isAdminSurface ? 'admin.login.store' : 'login'));
    $passwordRequestParams = in_array($surface, ['admin', 'gym', 'member'], true) ? ['surface' => $surface] : [];
    $brandingGym = $brandingGym ?? null;
    $brandingName = trim((string) ($brandingGym?->name ?? ''));
    $brandingInitials = collect(preg_split('/\s+/', $brandingName) ?: [])
        ->filter()
        ->map(fn (string $segment): string => strtoupper(substr($segment, 0, 1)))
        ->take(2)
        ->implode('');
    $brandingInitials = $brandingInitials !== '' ? $brandingInitials : ($surface === 'member' ? 'MP' : 'GS');
    $hasSurfaceConflict = isset($surfaceConflictUser) && $surfaceConflictUser !== null;
    $surfaceConflictDashboardRoute = $surfaceConflictDashboardRoute ?? null;
    $noticeMessage = $authNotice ?? session('auth_notice');
    $surfaceEyebrow = match ($surface) {
        'member' => $brandingName !== '' ? $brandingName : 'Member Access',
        'admin' => 'Admin Access',
        default => $brandingName !== '' ? $brandingName : 'Gyms Software Access',
    };
    $surfaceHeading = match ($surface) {
        'member' => 'Member Portal',
        'admin' => 'Welcome back',
        default => 'Welcome back',
    };
    $surfaceDescription = match ($surface) {
        'member' => 'Sign in to view your visits, QR access, billing history, and upcoming bookings in one secure place.',
        'admin' => 'Sign in to your command center and continue managing members, classes, and check-ins.',
        default => 'Sign in to your command center and continue managing members, classes, and check-ins.',
    };
    $surfaceBullets = match ($surface) {
        'member' => [
            'Check your visit history, QR code, and club access PIN.',
            'Manage bookings, renewals, billing, and support messages.',
        ],
        default => [
            'Track live gym activity and occupancy.',
            'Manage memberships, billing, and staff workflows.',
        ],
    };
@endphp

@section('title', 'Login')

@section('content')
@if ($isAdminSurface)

{{-- ═══════════════════════════════════════════════════════════════ --}}
{{-- ADMIN SURFACE                                                   --}}
{{-- ═══════════════════════════════════════════════════════════════ --}}
<main class="admin-shell">
    <div class="admin-card">

        {{-- HEAD --}}
        <header class="admin-head">
            <div class="admin-logo-badge" aria-hidden="true">
                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    <path d="m9 12 2 2 4-4"/>
                </svg>
            </div>
        </header>

        {{-- Notices --}}
        @if ($noticeMessage)
            <div class="mb-5 overflow-hidden rounded-2xl border border-amber-500/30 bg-amber-950/40 px-4 py-3.5">
                <p class="text-xs font-semibold uppercase tracking-widest text-amber-400">Sign-in notice</p>
                <p class="mt-1 text-sm font-medium text-amber-200">{{ $noticeMessage }}</p>
            </div>
        @endif

        @if (session('status'))
            <div class="mb-5 overflow-hidden rounded-2xl border border-emerald-500/30 bg-emerald-950/40 px-4 py-3.5">
                <p class="text-xs font-semibold uppercase tracking-widest text-emerald-400">Status</p>
                <p class="mt-1 text-sm font-medium text-emerald-200">{{ session('status') }}</p>
            </div>
        @endif

        @if ($hasSurfaceConflict)
            {{-- Surface conflict --}}
            <div class="rounded-2xl border border-white/10 bg-white/5 p-5">
                <p class="text-sm font-semibold text-slate-100">Active session detected</p>
                <p class="mt-2 text-sm leading-6 text-slate-400">
                    Sign out to access the admin portal.
                </p>
                <div class="mt-5 flex flex-col gap-3 sm:flex-row">
                    @if ($surfaceConflictDashboardRoute)
                        <a href="{{ route($surfaceConflictDashboardRoute, absolute: false) }}"
                           class="inline-flex items-center justify-center rounded-xl border border-white/15 px-4 py-3 text-sm font-semibold text-slate-300 transition hover:bg-white/10">
                            Go to current dashboard
                        </a>
                    @endif
                    <form method="POST" action="{{ route('logout', absolute: false) }}">
                        @csrf
                        <button type="submit" class="admin-submit">
                            Sign out
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                                <line x1="5" y1="12" x2="19" y2="12"/>
                                <polyline points="12 5 19 12 12 19"/>
                            </svg>
                        </button>
                    </form>
                </div>
            </div>
        @else
            {{-- FORM --}}
            <form class="admin-form" method="POST" action="{{ route($loginRouteName, absolute: false) }}">
                @csrf

                {{-- Email --}}
                <div class="auth-field">
                    <label class="admin-label" for="email">Email address</label>
                    <div class="auth-input-wrap">
                        <span class="auth-input-icon admin-input-icon" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="2" y="4" width="20" height="16" rx="3"/>
                                <path d="m4 7 7.4 5.3a2 2 0 0 0 2.2 0L21 7"/>
                            </svg>
                        </span>
                        <input class="admin-input @error('email') border-rose-500/60 @enderror"
                               type="email" id="email" name="email"
                               value="{{ is_string(old('email')) ? old('email') : '' }}"
                               required autofocus autocomplete="username"
                               placeholder="you@gyms.software" />
                    </div>
                    @error('email')
                        <p class="auth-error" style="margin-top:6px; font-size:12px; color:#fda4af;">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Password --}}
                <div class="auth-field">
                    <label class="admin-label" for="password">Password</label>
                    <div class="auth-input-wrap">
                        <span class="auth-input-icon admin-input-icon" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="11" width="18" height="11" rx="2"/>
                                <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                            </svg>
                        </span>
                        <input class="admin-input @error('password') border-rose-500/60 @enderror"
                               type="password" id="password" name="password"
                               required autocomplete="current-password"
                               placeholder="••••••••••••" />
                        <button
                            type="button"
                            class="auth-pass-toggle"
                            aria-label="Show password"
                            data-password-toggle="password"
                        >
                            <svg data-eye width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg data-eye-off class="hidden" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.542-7a9.956 9.956 0 012.243-3.95m3.1-2.427A9.959 9.959 0 0112 5c4.478 0 8.268 2.943 9.542 7a10.058 10.058 0 01-4.132 5.411M15 12a3 3 0 00-3-3m0 0a2.99 2.99 0 00-2.19.949M3 3l18 18"/>
                            </svg>
                        </button>
                    </div>
                    @error('password')
                        <p class="auth-error" style="margin-top:6px; font-size:12px; color:#fda4af;">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Turnstile --}}
                <div>
                    <x-cloudflare-turnstile />
                    @error('cf-turnstile-response')
                        <p class="auth-error" style="margin-top:6px; font-size:12px; color:#fda4af;">{{ $message }}</p>
                    @enderror
                </div>

                <button type="submit" class="admin-submit">
                    Sign in
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="5" y1="12" x2="19" y2="12"/>
                        <polyline points="12 5 19 12 12 19"/>
                    </svg>
                </button>
            </form>
        @endif

    </div>
</main>

@else

{{-- ═══════════════════════════════════════════════════════════════ --}}
{{-- OWNER / MEMBER SURFACE                                          --}}
{{-- ═══════════════════════════════════════════════════════════════ --}}
<div class="auth-split">

    {{-- ── FORM PANE (left) ──────────────────────────────────────── --}}
    <aside class="auth-form-pane">
        <div class="auth-form-inner">

            {{-- Brand logo --}}
            <a class="auth-brand" href="{{ route('home', absolute: false) }}" aria-label="gyms.software home">
                <img src="{{ asset('images/logo-black.png') }}" alt="Gyms Software" />
            </a>

            <div style="flex: 1.4"></div>

            {{-- Notices --}}
            @if ($noticeMessage)
                <div class="mb-5 overflow-hidden rounded-2xl border border-amber-200/80 bg-amber-50 px-4 py-3.5">
                    <p class="text-xs font-semibold uppercase tracking-widest text-amber-700">Sign-in notice</p>
                    <p class="mt-1 text-sm font-medium text-amber-900">{{ $noticeMessage }}</p>
                </div>
            @endif

            @if (session('status'))
                <div class="mb-5 overflow-hidden rounded-2xl border border-emerald-200/80 bg-emerald-50 px-4 py-3.5">
                    <p class="text-xs font-semibold uppercase tracking-widest text-emerald-700">Status</p>
                    <p class="mt-1 text-sm font-medium text-emerald-900">{{ session('status') }}</p>
                </div>
            @endif

            {{-- Eyebrow + heading + sub --}}
            <span class="auth-eyebrow-form">{{ $surfaceEyebrow }}</span>
            <h1 class="auth-h1">{{ $surfaceHeading }}.</h1>
            <p class="auth-sub">{{ $surfaceDescription }}</p>

            @if ($hasSurfaceConflict)
                {{-- Surface conflict --}}
                <div class="mt-8 rounded-2xl border border-slate-200 bg-slate-50 p-5">
                    <p class="text-sm font-semibold text-slate-900">Active session detected</p>
                    <p class="mt-2 text-sm leading-6 text-slate-600">
                        Sign out to access the {{ $surface === 'member' ? 'member portal' : 'staff portal' }}.
                    </p>
                    <div class="mt-5 flex flex-col gap-3 sm:flex-row">
                        @if ($surfaceConflictDashboardRoute)
                            <a href="{{ route($surfaceConflictDashboardRoute, absolute: false) }}"
                               class="inline-flex items-center justify-center rounded-xl border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700 transition hover:border-slate-400 hover:bg-white">
                                Go to current dashboard
                            </a>
                        @endif
                        <form method="POST" action="{{ route('logout', absolute: false) }}">
                            @csrf
                            <button type="submit" class="auth-submit">
                                Sign out
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                                    <line x1="5" y1="12" x2="19" y2="12"/>
                                    <polyline points="12 5 19 12 12 19"/>
                                </svg>
                            </button>
                        </form>
                    </div>
                </div>
            @else
                {{-- Login form --}}
                <form class="auth-form" method="POST" action="{{ route($loginRouteName, absolute: false) }}">
                    @csrf

                    {{-- Email --}}
                    <div class="auth-field">
                        <div class="auth-field-label-row">
                            <label class="auth-label" for="email">Email address</label>
                        </div>
                        <div class="auth-input-wrap">
                            <span class="auth-input-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="2" y="4" width="20" height="16" rx="3"/>
                                    <path d="m4 7 7.4 5.3a2 2 0 0 0 2.2 0L21 7"/>
                                </svg>
                            </span>
                            <input class="auth-input @error('email') border-rose-400 focus:border-rose-500 @enderror"
                                   type="email" id="email" name="email"
                                   value="{{ is_string(old('email')) ? old('email') : '' }}"
                                   required autofocus autocomplete="username"
                                   placeholder="you@yourgym.com" />
                        </div>
                        @error('email')
                            <p class="auth-error" style="margin-top:6px; font-size:12px; color:#e11d48;">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- Password --}}
                    <div class="auth-field">
                        <div class="auth-field-label-row">
                            <label class="auth-label" for="password">Password</label>
                            @if (Route::has('password.request'))
                                <a class="auth-forgot" href="{{ route('password.request', $passwordRequestParams, absolute: false) }}">
                                    Forgot password?
                                </a>
                            @endif
                        </div>
                        <div class="auth-input-wrap">
                            <span class="auth-input-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="11" width="18" height="11" rx="2"/>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                </svg>
                            </span>
                            <input class="auth-input @error('password') border-rose-400 focus:border-rose-500 @enderror"
                                   type="password" id="password" name="password"
                                   required autocomplete="current-password"
                                   placeholder="••••••••••" />
                            <button
                                type="button"
                                class="auth-pass-toggle"
                                aria-label="Show password"
                                data-password-toggle="password"
                            >
                                <svg data-eye width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                                <svg data-eye-off class="hidden" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.542-7a9.956 9.956 0 012.243-3.95m3.1-2.427A9.959 9.959 0 0112 5c4.478 0 8.268 2.943 9.542 7a10.058 10.058 0 01-4.132 5.411M15 12a3 3 0 00-3-3m0 0a2.99 2.99 0 00-2.19.949M3 3l18 18"/>
                                </svg>
                            </button>
                        </div>
                        @error('password')
                            <p class="auth-error" style="margin-top:6px; font-size:12px; color:#e11d48;">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- Remember --}}
                    <div class="auth-row">
                        <label class="auth-check">
                            <input type="checkbox" name="remember" {{ old('remember') ? 'checked' : '' }} />
                            <span>Keep me signed in</span>
                        </label>
                    </div>

                    {{-- Turnstile --}}
                    <div>
                        <x-cloudflare-turnstile />
                        @error('cf-turnstile-response')
                            <p class="auth-error" style="margin-top:6px; font-size:12px; color:#e11d48;">{{ $message }}</p>
                        @enderror
                    </div>

                    <button type="submit" class="auth-submit">
                        Sign in
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="5" y1="12" x2="19" y2="12"/>
                            <polyline points="12 5 19 12 12 19"/>
                        </svg>
                    </button>
                </form>
            @endif

            {{-- Sign-up CTA (owner surface only). Hidden while signups are
                 closed: the link would only open the "not taking signups" page. --}}
            @if (Route::has('register') && app(\App\Services\SignupAvailabilityService::class)->isOpen())
                <p class="auth-footer-text">
                    New to gyms.software? <a href="{{ route('register', absolute: false) }}">Start a 14-day trial</a>
                </p>
            @endif

            {{-- Bottom utility links --}}
            <div class="auth-utility">
                <div class="auth-utility-links">
                    @if (Route::has('privacy'))
                        <a href="{{ route('privacy', absolute: false) }}">Privacy</a>
                    @else
                        <a href="/privacy">Privacy</a>
                    @endif
                    @if (Route::has('terms'))
                        <a href="{{ route('terms', absolute: false) }}">Terms</a>
                    @else
                        <a href="/terms">Terms</a>
                    @endif
                    <a href="https://status.gyms.software" target="_blank" rel="noopener" style="display:inline-flex; align-items:center; gap:6px;">
                        <span style="width:6px; height:6px; border-radius:999px; background:#22c55e; box-shadow:0 0 8px #22c55e;"></span>
                        Status
                    </a>
                </div>
            </div>

        </div>
    </aside>

    {{-- ── HERO PANE (right) ─────────────────────────────────────── --}}
    <section class="auth-hero-pane" aria-hidden="true">
        <div class="auth-hero-img" style="background-image: url('{{ asset('assets/images/trainers/personal-trainer-coaching-01.webp') }}');"></div>

        <div class="auth-hero-content">

            @if ($surface === 'member')
                {{-- Member surface: show gym branding badge --}}
                <div class="inline-flex items-center gap-3 rounded-2xl border border-white/15 bg-white/10 px-4 py-3 shadow-lg shadow-slate-950/20 backdrop-blur">
                    <div class="flex h-12 w-12 items-center justify-center overflow-hidden rounded-2xl border border-white/15 bg-white/90 text-sm font-black tracking-[0.18em] text-slate-900">
                        @if ($brandingGym?->public_logo_url)
                            <img src="{{ $brandingGym->public_logo_url }}" alt="{{ $brandingName !== '' ? $brandingName : 'Gym' }} logo" class="h-full w-full object-contain bg-white p-2">
                        @else
                            {{ $brandingInitials }}
                        @endif
                    </div>
                    <div>
                        <p class="auth-eyebrow">{{ $surfaceEyebrow }}</p>
                        <p style="margin-top:4px; font-size:13px; color:rgba(255,255,255,0.75);">Member access for your gym account.</p>
                    </div>
                </div>
            @else
                {{-- Owner surface: standard eyebrow + heading + stats --}}
                <span class="auth-eyebrow">The all-in-one gym platform</span>
                <h2 class="auth-hero-h1">
                    Run the entire gym from <em>one screen.</em>
                </h2>

                <div style="display:flex; flex-wrap:wrap; gap:12px;">
                    <div class="auth-hero-stat">
                        <div class="auth-hero-stat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M2 12a10 10 0 0 1 18-6"/><path d="M2 16h.01"/><path d="M21.8 16c.2-2 .131-5.354 0-6"/><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2"/><path d="M8.65 22c.21-.66.45-1.32.57-2"/><path d="M14 13.12c0 2.38 0 6.38-1 8.88"/><path d="M17.29 21.02c.12-.6.43-2.3.5-3.02"/><path d="M9.07 6A6 6 0 0 1 18 11"/>
                            </svg>
                        </div>
                        <div>
                            <div class="auth-hero-stat-value">3 seconds</div>
                            <div class="auth-hero-stat-label">Avg member check-in</div>
                        </div>
                    </div>
                    <div class="auth-hero-stat">
                        <div class="auth-hero-stat-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/>
                            </svg>
                        </div>
                        <div>
                            <div class="auth-hero-stat-value">+18%</div>
                            <div class="auth-hero-stat-label">90-day retention lift</div>
                        </div>
                    </div>
                </div>

                <div style="display:flex; align-items:center; gap:12px; color:rgba(255,255,255,0.66); font-size:12px; font-weight:700;">
                    <div style="display:flex;">
                        <div style="width:28px; height:28px; border-radius:999px; border:2px solid #030712; margin-left:-6px; background:linear-gradient(135deg,#e0f2fe,#fef3c7); display:grid; place-items:center; color:#172033; font-size:10px; font-weight:900;">IP</div>
                        <div style="width:28px; height:28px; border-radius:999px; border:2px solid #030712; margin-left:-6px; background:linear-gradient(135deg,#fed7aa,#f0abfc); display:grid; place-items:center; color:#172033; font-size:10px; font-weight:900;">FC</div>
                        <div style="width:28px; height:28px; border-radius:999px; border:2px solid #030712; margin-left:-6px; background:linear-gradient(135deg,#a7f3d0,#93c5fd); display:grid; place-items:center; color:#172033; font-size:10px; font-weight:900;">BX</div>
                        <div style="width:28px; height:28px; border-radius:999px; border:2px solid #030712; margin-left:-6px; background:linear-gradient(135deg,#fbcfe8,#fef9c3); display:grid; place-items:center; color:#172033; font-size:10px; font-weight:900;">RG</div>
                    </div>
                    Trusted by 800+ gyms across the UK, EU, and US
                </div>
            @endif

        </div>
    </section>

</div>

@endif
@endsection
