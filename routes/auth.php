<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegistrationWizardController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Auth\ClusterAuthController;
use App\Http\Controllers\Auth\WebAuthnController;
use Illuminate\Support\Facades\Route;

Route::get('admin/login', [AuthenticatedSessionController::class, 'create'])
    ->middleware('route.surface:master')
    ->name('admin.login');

Route::get('gym/login', [AuthenticatedSessionController::class, 'create'])
    ->middleware('route.surface:master-or-tenant')
    ->name('gym.login');

Route::get('member/login', [AuthenticatedSessionController::class, 'create'])
    ->middleware('route.surface:tenant')
    ->name('member.login');

Route::get('login', static fn () => abort(404))
    ->name('login');

Route::post('admin/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware(['guest:admin', 'route.surface:master'])
    ->name('admin.login.store');

Route::middleware('guest')->group(function () {
    // Gym creation (self-signup) is admin-node only, and stops entirely when
    // a software admin closes signups from Settings -> Maintenance.
    // The link in an Admin -> Gyms -> Invite gym email. Outside signups.open:
    // it is how an invited address gets in while signups are closed.
    Route::get('register/invite/{token}', [RegistrationWizardController::class, 'acceptInvitation'])
        ->middleware('cluster.role:admin')
        ->where('token', '[A-Za-z0-9]+')
        ->name('register.invite');

    Route::middleware(['cluster.role:admin', 'signups.open'])->group(function () {
        Route::get('register', [RegistrationWizardController::class, 'create'])
            ->name('register');

        Route::post('register/otp/send', [RegistrationWizardController::class, 'sendOtp'])
            ->name('register.otp.send');
        Route::post('register/otp/verify', [RegistrationWizardController::class, 'verifyOtp'])
            ->name('register.otp.verify');
        Route::post('register/details', [RegistrationWizardController::class, 'storeDetails'])
            ->name('register.details');

        Route::post('register', [RegistrationWizardController::class, 'storeDetails'])->name('register.store');
    });

    Route::post('login', static fn () => abort(404))
        ->name('login.store');

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::get('reset-password-expired', [NewPasswordController::class, 'expired'])
        ->name('password.expired');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');

    // Two-factor authentication challenge (shown during login for users with 2FA enabled)
    Route::get('two-factor-challenge', [AuthenticatedSessionController::class, 'showTwoFactorChallenge'])
        ->name('two-factor.challenge');

    // Broad per-IP cap; the controller also counts wrong codes per pending login.
    Route::post('two-factor-challenge', [AuthenticatedSessionController::class, 'verifyTwoFactor'])
        ->middleware('throttle:10,1')
        ->name('two-factor.verify');

    // WebAuthn / Windows Hello login (guest)
    Route::prefix('webauthn')->name('webauthn.')->group(function () {
        Route::post('/login/options', [WebAuthnController::class, 'loginOptions'])->name('login.options');
        Route::post('/login', [WebAuthnController::class, 'login'])->name('login');
    });

});

// Gym/member login surfaces intentionally allow cross-surface session switching.
// They cannot live behind the global `guest` middleware because a currently
// authenticated user from the other surface must still be able to sign in.
Route::post('gym/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware('route.surface:master-or-tenant')
    ->name('gym.login.store');

Route::post('member/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware('route.surface:tenant')
    ->name('member.login.store');

/*
|--------------------------------------------------------------------------
| Cluster Cross-Server Auth Routes
|--------------------------------------------------------------------------
|
| These routes handle the cross-server authentication flow between
| admin and client nodes in a multi-server cluster.
|
*/
Route::prefix('auth/cluster')->name('cluster.auth.')->group(function () {
    // [Admin Node] After login, issue a token and redirect back to client.
    Route::get('/issue-token', [ClusterAuthController::class, 'issueToken'])
        ->middleware(['auth:web', 'auth.ip_block'])
        ->name('issue-token');

    // [Admin Node] Login page with redirect_url parameter.
    // This reuses the standard login route but the login controller
    // will detect the redirect_url and call issueToken after success.
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->middleware('guest')
        ->name('login');

    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('guest')
        ->name('login.store');

    // [Client Node] Receive the token callback.
    Route::get('/callback', [ClusterAuthController::class, 'callback'])
        ->name('callback');

    // [Client Node] Redirect to admin for login.
    Route::get('/redirect', [ClusterAuthController::class, 'redirectToAdmin'])
        ->name('redirect');
});

Route::get('gym/host', [AuthenticatedSessionController::class, 'showGymHostHandoff'])
    ->middleware('route.surface:master')
    ->name('gym.login.host');

Route::middleware(['auth', 'auth.ip_block', 'password.change.required'])->group(function () {
    Route::middleware(['registration.pre_onboarding', 'cluster.role:admin'])->group(function () {
        Route::get('register/packages', [RegistrationWizardController::class, 'showPackages'])
            ->name('register.packages.show');
        Route::post('register/packages/checkout', [RegistrationWizardController::class, 'startPackageCheckout'])
            ->name('register.packages.checkout');
        Route::get('register/packages/success', [RegistrationWizardController::class, 'packageCheckoutSuccess'])
            ->name('register.packages.success');
        Route::get('register/awaiting-approval', [RegistrationWizardController::class, 'awaitingApproval'])
            ->name('register.awaiting-approval');
    });

    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    // Two-factor authentication management
    Route::prefix('two-factor')->name('two-factor.')->group(function () {
        Route::get('/', [TwoFactorController::class, 'show'])->name('show');
        Route::post('/enable', [TwoFactorController::class, 'enable'])->name('enable');
        Route::post('/confirm', [TwoFactorController::class, 'confirm'])->name('confirm');
        Route::post('/disable', [TwoFactorController::class, 'disable'])->name('disable');
        Route::get('/recovery-codes', [TwoFactorController::class, 'showRecoveryCodes'])->name('recovery-codes');
        Route::post('/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('recovery-codes.regenerate');
    });
});
