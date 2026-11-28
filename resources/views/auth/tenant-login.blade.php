@php
    $surface = (string) ($loginSurface ?? 'gym');
    $brandingGym = $brandingGym ?? null;
    $brandingName = trim((string) ($brandingGym?->name ?? ''));
    $brandingInitials = collect(preg_split('/\s+/', $brandingName) ?: [])
        ->filter()
        ->map(fn (string $segment): string => strtoupper(substr($segment, 0, 1)))
        ->take(2)
        ->implode('');
    $brandingInitials = $brandingInitials !== '' ? $brandingInitials : ($surface === 'member' ? 'MP' : 'GS');
    $noticeMessage = $authNotice ?? session('auth_notice');
    $hasSurfaceConflict = isset($surfaceConflictUser) && $surfaceConflictUser !== null;
    $surfaceConflictDashboardRoute = $surfaceConflictDashboardRoute ?? null;
    $loginRouteName = (string) ($loginActionRoute ?? ($surface === 'member' ? 'member.login.store' : 'gym.login.store'));
    $platformLogoRelativePath = 'images/logo-black.png';
    $platformLogoAbsolutePath = public_path($platformLogoRelativePath);
    $platformLogoUrl = is_file($platformLogoAbsolutePath)
        ? asset($platformLogoRelativePath) . '?v=' . filemtime($platformLogoAbsolutePath)
        : null;
    $passwordRequestParams = in_array($surface, ['gym', 'member'], true) ? ['surface' => $surface] : [];
    $surfaceLabel = $surface === 'member' ? 'Member Portal' : 'Staff Portal';
    $surfaceEyebrow = $brandingName !== '' ? $brandingName : ($surface === 'member' ? 'Member Access' : 'Gym Access');
    $surfaceDescription = $surface === 'member'
        ? 'Sign in to view visits, QR access, billing history, bookings, and renewal details in one place.'
        : 'Welcome back, team. Sign in to manage members, classes, and daily gym operations.';
    $formIntro = $surface === 'member'
        ? 'Welcome back! Enter your details to access your account.'
        : 'Enter your staff credentials to access the dashboard.';
    $surfaceBullets = $surface === 'member'
        ? [
            'Check your visit history, access QR code, and club PIN.',
            'Manage bookings, renewals, billing history, and support messages.',
        ]
        : [
            "Review today's check-ins, classes, and operational priorities.",
            'Keep staff, billing, and member access connected in one place.',
        ];
    $surfaceSwitchRoute = $surface === 'member' ? 'gym.login' : 'member.login';
    $surfaceSwitchLabel = $surface === 'member' ? 'Staff portal' : 'Member portal';
    $memberSignupUrl = Route::has('tenant.website.memberships')
        ? route('tenant.website.memberships', absolute: false)
        : '/memberships';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $surfaceLabel }} | {{ $brandingName !== '' ? $brandingName : 'gyms.software' }}</title>
    <meta name="robots" content="noindex, nofollow, noarchive">
    <link rel="canonical" href="{{ request()->fullUrl() }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>

<div class="auth-split">

    {{-- ── FORM PANE (left) ──────────────────────────────────────── --}}
    <aside class="auth-form-pane">
        <div class="auth-form-inner">

            {{-- Brand logo/initials --}}
            <div class="auth-brand" style="margin-bottom:auto;">
                <div style="width:44px; height:44px; border-radius:14px; display:grid; place-items:center; background:linear-gradient(135deg,#006bff,#0047cc); color:#fff; font-weight:900; font-size:14px; letter-spacing:0.12em;">
                    @if ($brandingGym?->public_logo_url)
                        <img src="{{ $brandingGym->public_logo_url }}" alt="{{ $brandingName !== '' ? $brandingName : 'Gym' }} logo" style="width:100%; height:100%; object-fit:contain; background:#fff; padding:6px; border-radius:14px;">
                    @else
                        {{ $brandingInitials }}
                    @endif
                </div>
            </div>

            <div style="flex:1.2;"></div>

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
            <h1 class="auth-h1">{{ $surfaceLabel }}.</h1>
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
                                   placeholder="you@example.com" />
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
                            <span>Remember me for 30 days</span>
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

            @if ($surface === 'member')
                <p class="auth-footer-text">
                    Not a member? <a href="{{ $memberSignupUrl }}">Sign up now</a>
                </p>
            @endif

            <p class="auth-footer-text" style="margin-top:10px;">
                Looking for the {{ strtolower($surfaceSwitchLabel) }}?
                <a href="{{ route($surfaceSwitchRoute, absolute: false) }}">{{ $surfaceSwitchLabel }}</a>
            </p>

            {{-- Powered by --}}
            <div class="auth-utility" style="margin-top:auto; padding-top:20px;">
                <div class="auth-utility-links">
                    @if ($platformLogoUrl)
                        <span style="display:inline-flex; align-items:center; gap:6px; font-size:12px; color:#9ca3af;">
                            Powered by <img src="{{ $platformLogoUrl }}" alt="gyms.software" style="height:14px; width:auto;">
                        </span>
                    @else
                        <span style="font-size:12px; color:#9ca3af;">Powered by gyms.software</span>
                    @endif
                </div>
            </div>

        </div>
    </aside>

    {{-- ── HERO PANE (right) ─────────────────────────────────────── --}}
    <section class="auth-hero-pane" aria-hidden="true">
        <div class="auth-hero-img" style="background-image: url('{{ asset('assets/images/trainers/personal-trainer-coaching-01.webp') }}');"></div>

        <div class="auth-hero-content">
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
                    <p style="margin-top:4px; font-size:13px; color:rgba(255,255,255,0.75);">{{ $surface === 'member' ? 'Member access for your gym account.' : 'Staff access for your gym.' }}</p>
                </div>
            </div>
        </div>
    </section>

</div>

</body>
</html>
