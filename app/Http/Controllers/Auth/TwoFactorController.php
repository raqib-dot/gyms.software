<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\TwoFactorAuthenticationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    public function __construct(
        protected TwoFactorAuthenticationService $twoFactorService
    ) {}

    /**
     * Show the 2FA management page.
     */
    public function show(Request $request): View
    {
        $user = $request->user();
        
        // Check if the user is allowed to enable 2FA (only gym_owner and software_admin)
        if (!$user->requiresTwoFactor()) {
            abort(403, 'Two-factor authentication is not available for your account type.');
        }

        $qrCodeImage = null;
        $secret = null;

        // If 2FA is being set up but not confirmed yet
        if ($user->two_factor_secret && !$user->two_factor_confirmed_at) {
            $secret = decrypt($user->two_factor_secret);
            // Drawn here, never by an outside QR service: the code holds the secret.
            $qrCodeImage = $this->twoFactorService->getQrCodeInline($user, $secret);
        }

        return view('auth.two-factor.show', [
            'enabled' => $user->two_factor_enabled,
            'confirmed' => (bool) $user->two_factor_confirmed_at,
            'qrCodeImage' => $qrCodeImage,
            'secret' => $secret,
        ]);
    }

    /**
     * Enable 2FA for the user (generates secret, shows QR code).
     */
    public function enable(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (!$user->requiresTwoFactor()) {
            abort(403, 'Two-factor authentication is not available for your account type.');
        }

        if ($user->two_factor_enabled && $user->two_factor_confirmed_at) {
            return back()->with('error', 'Two-factor authentication is already enabled.');
        }

        $this->twoFactorService->enable($user);

        return back()->with('status', 'Two-factor authentication has been enabled. Please scan the QR code and confirm.');
    }

    /**
     * Confirm 2FA setup with a valid code.
     */
    public function confirm(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = $request->user();

        if (!$user->two_factor_secret) {
            return back()->with('error', 'Two-factor authentication has not been enabled yet.');
        }

        $secret = decrypt($user->two_factor_secret);
        
        if ($this->twoFactorService->verify($secret, $request->code)) {
            $user->two_factor_confirmed_at = now();
            $user->two_factor_recovery_codes = encrypt(json_encode(
                $this->twoFactorService->generateRecoveryCodes()
            ));
            $user->save();

            return back()->with('status', 'Two-factor authentication has been confirmed and is now active.');
        }

        return back()->withErrors(['code' => 'The provided code was invalid.']);
    }

    /**
     * Disable 2FA for the user.
     */
    public function disable(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['bail', 'required', 'string', 'current_password'],
        ]);

        $user = $request->user();

        $this->twoFactorService->disable($user);

        return back()->with('status', 'Two-factor authentication has been disabled.');
    }

    /**
     * Show the recovery codes.
     */
    public function showRecoveryCodes(Request $request): View
    {
        $this->ensureRecoveryCodesFeatureEnabled();

        $user = $request->user();

        if (!$user->two_factor_enabled || !$user->two_factor_confirmed_at) {
            abort(403, 'Two-factor authentication must be enabled to view recovery codes.');
        }

        $recoveryCodes = json_decode(decrypt($user->two_factor_recovery_codes), true);

        return view('auth.two-factor.recovery-codes', [
            'recoveryCodes' => $recoveryCodes,
        ]);
    }

    /**
     * Regenerate recovery codes.
     */
    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $this->ensureRecoveryCodesFeatureEnabled();

        $request->validate([
            'password' => ['bail', 'required', 'string', 'current_password'],
        ]);

        $user = $request->user();

        if (!$user->two_factor_enabled || !$user->two_factor_confirmed_at) {
            abort(403, 'Two-factor authentication must be enabled to regenerate recovery codes.');
        }

        $user->two_factor_recovery_codes = encrypt(json_encode(
            $this->twoFactorService->generateRecoveryCodes()
        ));
        $user->save();

        return back()->with('status', 'Recovery codes have been regenerated.');
    }

    /**
     * Backup recovery codes can be disabled platform-wide from
     * Software Admin → System Settings → Security.
     */
    private function ensureRecoveryCodesFeatureEnabled(): void
    {
        try {
            $enabled = filter_var(
                \App\Models\Setting::get('security.two_factor.recovery_codes_enabled', true),
                FILTER_VALIDATE_BOOLEAN
            );
        } catch (\Throwable) {
            $enabled = true;
        }

        if (! $enabled) {
            abort(403, 'Backup recovery codes are disabled by the platform administrator.');
        }
    }
}