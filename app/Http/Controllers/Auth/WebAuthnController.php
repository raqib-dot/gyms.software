<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\LoginAttempt;
use App\Models\User;
use App\Services\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WebAuthnController extends Controller
{
    public function __construct(
        protected WebAuthnService $webauthn
    ) {}

    /**
     * Return WebAuthn registration options for the authenticated user.
     */
    public function registerOptions(Request $request): JsonResponse
    {
        return $this->unavailable();

        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        $options = $this->webauthn->generateRegisterOptions($user);

        return response()->json($options);
    }

    /**
     * Verify and persist a newly registered WebAuthn credential.
     */
    public function register(Request $request): JsonResponse
    {
        return $this->unavailable();

        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        $data = $request->validate([
            'credential' => ['required', 'array'],
        ]);

        try {
            $this->webauthn->verifyAndStoreCredential($user, $data['credential']);

            return response()->json([
                'success' => true,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to register Windows Hello credential.',
            ], 422);
        }
    }

    /**
     * Return WebAuthn authentication options for a user identified by email.
     */
    public function loginOptions(Request $request): JsonResponse
    {
        return $this->unavailable();

        if (! $this->passwordlessLoginEnabled()) {
            return response()->json([
                'message' => 'Passwordless sign-in is currently disabled by the platform administrator.',
            ], 403);
        }

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (! $user) {
            return response()->json([
                'message' => 'We could not start Windows Hello for this account.',
            ], 422);
        }

        $options = $this->webauthn->generateAuthenticationOptions($user);

        return response()->json($options);
    }

    /**
     * Complete a WebAuthn-based login using an assertion from the browser.
     */
    public function login(Request $request)
    {
        return $this->unavailable();

        if (! $this->passwordlessLoginEnabled()) {
            return response()->json([
                'message' => 'Passwordless sign-in is currently disabled by the platform administrator.',
            ], 403);
        }

        $validated = $request->validate([
            'email' => ['required', 'email'],
            // Tests (and our JS helper) submit this payload as "credential".
            // Keep "assertion" as a backwards-compat alias.
            'credential' => ['nullable', 'array'],
            'assertion' => ['nullable', 'array'],
        ]);

        $assertion = $validated['assertion'] ?? $validated['credential'] ?? null;
        if (!is_array($assertion)) {
            return response()->json([
                'message' => 'The credential field is required.',
                'errors' => [
                    'credential' => ['The credential field is required.'],
                ],
            ], 422);
        }

        $user = User::where('email', $validated['email'])->first();

        if (! $user) {
            LoginAttempt::logFailure(
                $validated['email'],
                LoginAttempt::METHOD_BIOMETRIC,
                'Unknown user for WebAuthn login',
                null,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'reason_code' => 'unknown_user',
                    'auth_surface' => 'webauthn_login',
                ]
            );

            return response()->json([
                'message' => 'Authentication failed.',
            ], 422);
        }

        try {
            $verified = $this->webauthn->verifyAuthentication($user, $assertion);

            if (! $verified) {
                throw new \RuntimeException('WebAuthn verification returned false');
            }

            // Multi-node policy: gym users must sign in on their regional server, not the admin node.
            if (config('cluster.node_role') === 'admin' && !config('cluster.admin_hosts_tenants') && !$user->isSoftwareAdmin()) {
                $regionalUrl = $user->regionalServerUrl();

                $message = 'This account cannot sign in on the admin node. Please sign in on your regional server';
                if ($regionalUrl) {
                    $message .= ': ' . $regionalUrl;
                }
                $message .= '.';

                LoginAttempt::logFailure(
                    $validated['email'],
                    LoginAttempt::METHOD_BIOMETRIC,
                    'Login blocked on admin node',
                    $user->gym_id ?? null,
                    LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                    $request->userAgent(),
                    [
                        'reason_code' => 'blocked_on_admin_node',
                        'auth_surface' => 'webauthn_login',
                        'regional_url' => $regionalUrl,
                    ]
                );

                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => $message,
                    ], 403);
                }

                return redirect()->route('gym.login')->withErrors([
                    'email' => $message,
                ]);
            }

            Auth::login($user);
            $request->session()->regenerate();

            $user->recordLogin(LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip());

            LoginAttempt::logSuccess(
                $user,
                LoginAttempt::METHOD_BIOMETRIC,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'auth_surface' => 'webauthn_login',
                ]
            );

            $redirect = route('dashboard', absolute: false);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'redirect' => $redirect,
                ]);
            }

            return redirect($redirect);
        } catch (\Throwable $e) {
            report($e);

            LoginAttempt::logFailure(
                $validated['email'],
                LoginAttempt::METHOD_BIOMETRIC,
                'WebAuthn verification failed',
                $user->gym_id ?? null,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'reason_code' => 'webauthn_verification_failed',
                    'auth_surface' => 'webauthn_login',
                ]
            );

            return response()->json([
                'message' => 'Authentication failed.',
            ], 422);
        }
    }

    /**
     * Global passwordless-login switch, managed from Software Admin →
     * System Settings → Security. Defaults to enabled.
     */
    /**
     * Windows Hello sign-in is switched off until it checks signatures.
     *
     * The service never verified an assertion's signature (the check was a
     * placeholder that returned true) and never stored a usable public key.
     * With the credential ids this endpoint gave to anyone, a person who knew
     * an enrolled user's email could sign in as them with no password or
     * two-factor code. Everyone signs in with their password until a real
     * verifier is in place, and no new devices are enrolled meanwhile.
     */
    private function unavailable(): JsonResponse
    {
        return response()->json([
            'message' => 'Windows Hello sign-in is not available. Please sign in with your password.',
        ], 403);
    }

    private function passwordlessLoginEnabled(): bool
    {
        try {
            return filter_var(\App\Models\Setting::get('security.webauthn.enabled', true), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return true;
        }
    }
}
