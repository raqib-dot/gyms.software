<?php

namespace App\Http\Requests\Auth;

use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\User;
use App\Rules\ValidCloudflareTurnstile;
use App\Services\AuthFlowLogger;
use App\Services\TenantContext;
use App\Support\DeactivatedAccount;
use App\Support\TenantHostContext;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        $turnstileEnabled = self::turnstileRequired();

        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'cf-turnstile-response' => [
                Rule::requiredIf($turnstileEnabled),
                Rule::when($turnstileEnabled, [new ValidCloudflareTurnstile($this->resolveClientIp() ?? (string) $this->ip())]),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'cf-turnstile-response.required' => 'Please complete the security check.',
        ];
    }

    /**
     * Sign-in asks for the Turnstile check only when it is switched on AND
     * both keys are saved. With the site key missing the check is never
     * shown, and with the secret missing no answer can pass, so every
     * password sign-in on the node (software admins included) would fail
     * with "Please complete the security check." until someone edits .env.
     * The password is still required either way.
     */
    public static function turnstileRequired(): bool
    {
        if (app()->environment(['local', 'testing'])) {
            return false;
        }

        if (! (bool) config('services.cloudflare_turnstile.enabled', false)) {
            return false;
        }

        return trim((string) config('services.cloudflare_turnstile.sitekey', '')) !== ''
            && trim((string) config('services.cloudflare_turnstile.secret', '')) !== '';
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (!is_string($email)) {
            return;
        }

        $this->merge([
            'email' => mb_strtolower(trim($email)),
        ]);
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate(): void
    {
        $this->bootstrapGymTimezoneFromEmail();
        $this->ensureIsNotRateLimited();

        $authGuard = $this->resolveAuthGuard();
        $loginSurface = $this->resolveLoginSurface();
        $guard = Auth::guard($authGuard);
        $email = (string) $this->input('email');
        $password = (string) $this->input('password');
        $remember = $this->boolean('remember');
        $throttleKey = $this->throttleKey();
        $resolvedIp = $this->resolveClientIp();

        AuthFlowLogger::log('auth.login_request.start', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'remember' => $remember,
            'throttle_key' => $throttleKey,
            'throttle_attempts' => RateLimiter::attempts($throttleKey),
            'resolved_ip' => $resolvedIp,
            'auth_guard' => $authGuard,
            'login_surface' => $loginSurface,
        ], 'info', $this);

        $hostGymId = $this->hostGymId();

        $credentials = [
            'email' => $email,
            'password' => $password,
            // A deactivated account is never the one signed in. It is looked
            // at separately below so the person is told why.
            'sign_in_allowed' => static function ($query): void {
                DeactivatedAccount::constrainToSignInAllowed($query);
            },
            // Several accounts can share an email, and sometimes a password
            // too. Try the account this page is for first: a staff account on
            // the staff page, then the gym whose site this is. Without an
            // order the database picks, and a member account could shut the
            // person out of their staff account or open the wrong gym.
            'sign_in_order' => static function ($query) use ($loginSurface, $hostGymId): void {
                if ($loginSurface === 'gym') {
                    $query->orderByRaw("CASE WHEN role = 'member' THEN 1 ELSE 0 END");
                }

                User::orderAuthCandidates($query, $hostGymId);
            },
        ];

        if ($loginSurface === 'member') {
            $credentials['role'] = 'member';
        }

        $deactivatedMatch = null;
        $authenticated = $guard->attempt($credentials, $remember);

        AuthFlowLogger::log('auth.login_request.local_attempt', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'result' => $authenticated ? 'success' : 'failed',
            'auth_user_id' => $guard->id(),
            'auth_guard' => $authGuard,
        ], $authenticated ? 'info' : 'warning', $this);

        // Email is no longer globally unique; fall back to checking all same-email
        // accounts so auth does not depend on DB row ordering.
        if (! $authenticated) {
            $candidates = $this->authCandidatesForSurface($email, $loginSurface);
            $candidateCount = $candidates->count();
            AuthFlowLogger::log('auth.login_request.password_fallback.begin', [
                'email' => AuthFlowLogger::normalizeEmail($email),
                'candidate_count' => $candidateCount,
                'login_surface' => $loginSurface,
            ], 'warning', $this);

            $matchedUser = $this->findPasswordMatchInCandidates(
                $candidates->reject(fn ($candidate): bool => DeactivatedAccount::blocksSignIn($candidate)),
                $password
            );
            if ($matchedUser !== null) {
                $guard->login($matchedUser, $remember);
                $authenticated = true;

                AuthFlowLogger::log('auth.login_request.password_fallback.matched', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'matched_user_id' => $matchedUser->id,
                    'matched_user_uuid' => $matchedUser->uuid,
                    'matched_role' => $matchedUser->role,
                    'matched_gym_id' => $matchedUser->gym_id,
                    'auth_guard' => $authGuard,
                    'login_surface' => $loginSurface,
                ], 'info', $this);
            } else {
                AuthFlowLogger::log('auth.login_request.password_fallback.no_match', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'candidate_count' => $candidateCount,
                    'auth_guard' => $authGuard,
                    'login_surface' => $loginSurface,
                ], 'warning', $this);

                $deactivatedMatch = $this->findPasswordMatchInCandidates(
                    $candidates->filter(fn ($candidate): bool => DeactivatedAccount::blocksSignIn($candidate)),
                    $password
                );
            }
        }

        // The right password for an account an admin has deactivated: refuse
        // it, say why, and do not ask other servers to try the same password.
        if (! $authenticated && $deactivatedMatch instanceof User) {
            $this->refuseDeactivatedAccount($deactivatedMatch, $email, $resolvedIp, $throttleKey);
        }

        if (! $authenticated) {
            RateLimiter::hit($throttleKey, $this->loginLockoutMinutes() * 60);

            // Log failed login attempt
            $user = User::preferredAuthCandidateByEmail($email);
            $failedAttempt = LoginAttempt::logFailure(
                $email,
                LoginAttempt::METHOD_EMAIL,
                'Invalid credentials',
                $user?->gym_id,
                $resolvedIp,
                $this->userAgent(),
                [
                    'reason_code' => 'invalid_credentials',
                    'throttle_key' => $throttleKey,
                    'auth_surface' => 'password_login',
                ]
            );
            // The platform sign-in page may still find this password on a gym
            // server. It then turns this row into the success it really was,
            // so it never counts toward blocking the IP.
            $this->attributes->set('auth_failed_attempt_id', $failedAttempt->id);

            $autoBlock = LoginIpBlock::autoBlockFromFailures(
                $resolvedIp,
                is_numeric($user?->gym_id) ? (int) $user->gym_id : null,
                is_string($user?->role) ? $user->role : null
            );
            if ($autoBlock !== null) {
                $this->markIpBlocked('ip_auto_blocked', $autoBlock->id);

                LoginAttempt::logBlocked(
                    $email,
                    LoginAttempt::METHOD_EMAIL,
                    'IP temporarily blocked after repeated failed login attempts',
                    $user?->gym_id,
                    $resolvedIp,
                    $this->userAgent(),
                    $autoBlock->blocked_until,
                    [
                        'reason_code' => 'ip_auto_blocked',
                        'throttle_key' => $throttleKey,
                        'auth_surface' => 'password_login',
                        'ip_block_id' => $autoBlock->id,
                    ]
                );
            }

            AuthFlowLogger::log('auth.login_request.failed', [
                'email' => AuthFlowLogger::normalizeEmail($email),
                'preferred_user_id' => $user?->id,
                'preferred_user_uuid' => $user?->uuid,
                'preferred_role' => $user?->role,
                'preferred_gym_id' => $user?->gym_id,
                'throttle_key' => $throttleKey,
                'throttle_attempts' => RateLimiter::attempts($throttleKey),
            ], 'warning', $this);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($throttleKey);

        AuthFlowLogger::log('auth.login_request.success', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'auth_user_id' => $guard->id(),
            'throttle_key' => $throttleKey,
            'auth_guard' => $authGuard,
            'login_surface' => $loginSurface,
        ], 'info', $this);
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        $this->bootstrapGymTimezoneFromEmail();
        $this->ensureIpIsNotBlocked();

        if (! $this->loginThrottleEnabled()) {
            return;
        }

        if (! RateLimiter::tooManyAttempts($this->throttleKey(), $this->loginMaxAttempts())) {
            return;
        }

        event(new Lockout($this));

        // Opt-in security alert (Software Admin → System Settings → Security).
        try {
            app(\App\Services\SecurityAlertService::class)->dispatchSuspiciousLogin(
                'Login rate limit exceeded for '.((string) $this->input('email')),
                [
                    'email' => (string) $this->input('email'),
                    'ip' => (string) ($this->resolveClientIp() ?? $this->ip() ?? ''),
                    'max_attempts' => $this->loginMaxAttempts(),
                ]
            );
        } catch (\Throwable) {
            // Alerts must never affect the login flow.
        }

        $seconds = RateLimiter::availableIn($this->throttleKey());

        // While locked out, the platform sign-in page must not pass the guess
        // on to the gym servers either, or the lockout limits nothing.
        $this->attributes->set('auth_rate_limited', true);

        // Log rate limit exceeded
        $email = (string) $this->input('email');
        $user = User::preferredAuthCandidateByEmail($email);
        LoginAttempt::logFailure(
            $email,
            LoginAttempt::METHOD_EMAIL,
            'Rate limit exceeded',
            $user?->gym_id,
            $this->resolveClientIp(),
            $this->userAgent(),
            [
                'reason_code' => 'rate_limited',
                'throttle_key' => $this->throttleKey(),
                'available_in_seconds' => $seconds,
                'auth_surface' => 'password_login',
            ]
        );

        AuthFlowLogger::log('auth.login_request.rate_limited', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'preferred_user_id' => $user?->id,
            'preferred_user_uuid' => $user?->uuid,
            'preferred_role' => $user?->role,
            'preferred_gym_id' => $user?->gym_id,
            'throttle_key' => $this->throttleKey(),
            'retry_after_seconds' => $seconds,
        ], 'warning', $this);

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.($this->resolveClientIp() ?? $this->ip()));
    }

    /**
     * Login throttling settings, managed from Software Admin → System
     * Settings → Security. Defaults preserve the historic behaviour
     * (5 attempts, 60-second decay).
     */
    private function loginThrottleEnabled(): bool
    {
        try {
            return filter_var(\App\Models\Setting::get('security.login.throttle_enabled', true), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return true;
        }
    }

    private function loginMaxAttempts(): int
    {
        try {
            return max(3, min(10, (int) \App\Models\Setting::get('security.login.max_attempts', 5)));
        } catch (\Throwable) {
            return 5;
        }
    }

    private function loginLockoutMinutes(): int
    {
        try {
            return max(1, min(60, (int) \App\Models\Setting::get('security.login.lockout_minutes', 1)));
        } catch (\Throwable) {
            return 1;
        }
    }

    /**
     * Apply gym timezone early in auth flow so lockout windows and login attempt logs
     * are evaluated in the gym's configured timezone.
     */
    protected function bootstrapGymTimezoneFromEmail(): void
    {
        $email = (string) $this->input('email');
        if ($email === '') {
            return;
        }

        $candidate = User::preferredAuthCandidateByEmail($email);
        $gymId = is_numeric($candidate?->gym_id) ? (int) $candidate->gym_id : null;
        TenantContext::applyGymTimezoneByGymId($gymId);
    }

    protected function ensureIpIsNotBlocked(): void
    {
        $resolvedIp = $this->resolveClientIp();
        if ($resolvedIp === null) {
            return;
        }

        $candidateRole = $this->resolveRequestedRole();
        $activeBlock = LoginIpBlock::activeForIpAndRole($resolvedIp, $candidateRole);
        if ($activeBlock === null) {
            return;
        }

        $email = (string) $this->input('email');
        $user = User::preferredAuthCandidateByEmail($email);
        $seconds = max(1, (int) now()->diffInSeconds($activeBlock->blocked_until ?? now()->addMinute()));
        $this->markIpBlocked('ip_blocked', $activeBlock->id);

        LoginAttempt::logBlocked(
            $email,
            LoginAttempt::METHOD_EMAIL,
            'Login blocked by IP brute-force protection',
            $user?->gym_id,
            $resolvedIp,
            $this->userAgent(),
            $activeBlock->blocked_until,
            [
                'reason_code' => 'ip_blocked',
                'auth_surface' => 'password_login',
                'ip_block_id' => $activeBlock->id,
                'retry_after_seconds' => $seconds,
            ]
        );

        throw ValidationException::withMessages([
            'email' => 'Too many failed attempts from this IP. Please try again later.',
        ]);
    }

    protected function resolveClientIp(): ?string
    {
        return LoginAttempt::resolveClientIpForRequest($this);
    }

    protected function resolveRequestedRole(): ?string
    {
        $surface = $this->resolveLoginSurface();
        if ($surface === 'member') {
            return 'member';
        }

        $email = trim((string) $this->input('email', ''));
        if ($email === '') {
            return null;
        }

        $candidate = User::preferredAuthCandidateByEmail($email);

        return is_string($candidate?->role) ? $candidate->role : null;
    }

    protected function resolveAuthGuard(): string
    {
        return match ($this->resolveLoginSurface()) {
            'admin' => 'admin',
            'member' => 'member',
            default => 'web',
        };
    }

    protected function resolveLoginSurface(): string
    {
        if ($this->routeIs('admin.login', 'admin.login.store') || $this->is('admin/login')) {
            return 'admin';
        }

        if ($this->routeIs('member.login', 'member.login.store') || $this->is('member/login')) {
            return 'member';
        }

        return 'gym';
    }

    /**
     * @return Collection<int, User>
     */
    protected function authCandidatesForSurface(string $email, string $loginSurface): Collection
    {
        $query = User::authCandidatesByEmail($email, $this->hostGymId());

        if ($loginSurface === 'member') {
            return $query
                ->where('role', 'member')
                ->get();
        }

        if ($loginSurface === 'gym') {
            return $query
                ->where('role', '!=', 'member')
                ->get();
        }

        return $query->get();
    }

    /**
     * The gym whose site this sign-in page is on, or null on the platform's own host.
     */
    protected function hostGymId(): ?int
    {
        $hostContext = app()->bound(TenantHostContext::class) ? app(TenantHostContext::class) : null;

        return $hostContext instanceof TenantHostContext && $hostContext->isTenantHost()
            ? (int) $hostContext->gym->id
            : null;
    }

    protected function findPasswordMatchInCandidates(Collection $candidates, string $password): ?User
    {
        if ($password === '') {
            return null;
        }

        foreach ($candidates as $candidate) {
            if (!$candidate instanceof User) {
                continue;
            }

            $storedPassword = $candidate->getAuthPassword();
            if (!is_string($storedPassword) || $storedPassword === '') {
                continue;
            }

            try {
                if (Hash::check($password, $storedPassword)) {
                    return $candidate;
                }
            } catch (\Throwable) {
                // Skip malformed legacy password hashes without breaking auth flow.
            }
        }

        return null;
    }

    protected function markIpBlocked(string $reasonCode, ?int $ipBlockId = null): void
    {
        $this->attributes->set('auth_ip_blocked', true);
        $this->attributes->set('auth_ip_blocked_reason', $reasonCode);
        if ($ipBlockId !== null) {
            $this->attributes->set('auth_ip_blocked_id', $ipBlockId);
        }
    }

    /**
     * @throws ValidationException
     */
    protected function refuseDeactivatedAccount(User $user, string $email, ?string $resolvedIp, string $throttleKey): never
    {
        $this->attributes->set('auth_account_deactivated', true);

        LoginAttempt::logFailure(
            $email,
            LoginAttempt::METHOD_EMAIL,
            'Account deactivated',
            $user->gym_id,
            $resolvedIp,
            $this->userAgent(),
            [
                'reason_code' => 'account_deactivated',
                'throttle_key' => $throttleKey,
                'auth_surface' => 'password_login',
            ]
        );

        AuthFlowLogger::log('auth.login_request.blocked.account_deactivated', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'user_role' => $user->role,
            'user_gym_id' => $user->gym_id,
        ], 'warning', $this);

        throw ValidationException::withMessages([
            'email' => DeactivatedAccount::message($user),
        ]);
    }
}
