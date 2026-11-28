<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\RemoteGymOwnerPasswordSyncService;
use App\Support\TenantHostContext;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request): View|RedirectResponse
    {
        // Our emails only ever put plain text in these. Anything else (such
        // as ?account[]=x) is a broken or hand-made link, and the page reads
        // these values again, so send it to the "link expired" page rather
        // than let the cast fail with a 500.
        foreach (['email', 'surface', 'account'] as $key) {
            if ($request->query->has($key) && !is_string($request->query($key))) {
                return redirect()->route('password.expired');
            }
        }

        $token = (string) $request->route('token');
        $email = mb_strtolower(trim($this->textInput($request, 'email')));
        $surface = $this->textInput($request, 'surface');

        if ($token !== '' && $email !== '') {
            $user = User::passwordResetAccount(
                $email,
                $this->textInput($request, 'account'),
                $surface,
                $this->tenantGymId(),
            );

            if (!$user || !Password::broker()->tokenExists($user, $token)) {
                return redirect()->route('password.expired', [
                    'email' => $email,
                    'surface' => $surface !== '' ? $surface : null,
                ]);
            }
        }

        return view('auth.reset-password', [
            'request' => $request,
            'surface' => $surface,
        ]);
    }

    public function expired(Request $request): View
    {
        return view('auth.reset-password-expired', [
            'email' => $this->textInput($request, 'email'),
            'surface' => $this->textInput($request, 'surface'),
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request, RemoteGymOwnerPasswordSyncService $passwordSync): RedirectResponse
    {
        $request->validate([
            // token[]=x used to reach the token check, fail there, and come
            // back as the misleading "could not be synced" error.
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // The form only sends these as hidden text fields. An array here
            // used to reach a string cast and answer with a 500.
            'surface' => ['nullable', 'string'],
            'account' => ['nullable', 'string'],
        ]);

        $surface = $this->textInput($request, 'surface');

        // Reset tokens are stored per email and several accounts can share one,
        // so pin the lookup to a single account. Left to itself the broker
        // changes whichever row comes first, often a member at another gym.
        $account = User::passwordResetAccount(
            mb_strtolower(trim((string) $request->input('email'))),
            $this->textInput($request, 'account'),
            $surface,
            $this->tenantGymId(),
        );
        $credentials = $request->only('email', 'password', 'password_confirmation', 'token');
        // No match gives id 0, which finds nobody, so the broker reports an invalid user.
        $credentials['id'] = $account?->id ?? 0;
        $resetUser = null;

        try {
            $status = Password::reset(
                $credentials,
                function (User $user) use ($request, $passwordSync, &$resetUser): void {
                    $resetUser = $user;
                    $newPassword = (string) $request->password;
                    $previousPasswordHash = (string) ($user->getAttributes()['password'] ?? '');

                    $user->forceFill([
                        'password' => Hash::make($newPassword),
                        'remember_token' => Str::random(60),
                    ])->save();

                    $syncResult = $passwordSync->syncFromAdminNode($user, $newPassword);
                    if (!($syncResult['success'] ?? false)) {
                        if ($previousPasswordHash !== '') {
                            $user->forceFill(['password' => $previousPasswordHash])->save();
                        }

                        throw new \RuntimeException((string) ($syncResult['message'] ?? 'Password sync to hosting node failed.'));
                    }

                    // The new remember token above stops remembered devices;
                    // this also ends sessions that are still open elsewhere.
                    // The password is already changed, so a failure here must
                    // not be reported as a failed reset.
                    try {
                        app(\App\Services\ClusterSessionLogoutService::class)->signOutEverywhere($user);
                    } catch (\Throwable $e) {
                        report($e);
                    }

                    event(new PasswordReset($user));
                }
            );
        } catch (\Throwable $e) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors([
                    'email' => 'Password reset could not be synced to the hosting node. Please retry in a few moments.',
                ]);
        }

        if ($status == Password::PASSWORD_RESET) {
            return $this->redirectToSignIn($resetUser, $surface)
                ->with('status', __($status));
        }

        if (in_array($status, [Password::INVALID_TOKEN, Password::RESET_THROTTLED], true)) {
            return redirect()->route('password.expired', [
                'email' => (string) $request->input('email'),
                'surface' => $surface !== '' ? $surface : null,
            ]);
        }

        return back()->withInput($request->only('email'))
            ->withErrors(['email' => __($status)]);
    }

    private function hostContext(): ?TenantHostContext
    {
        $hostContext = app()->bound(TenantHostContext::class) ? app(TenantHostContext::class) : null;

        return $hostContext instanceof TenantHostContext ? $hostContext : null;
    }

    private function onTenantHost(): bool
    {
        return (bool) $this->hostContext()?->isTenantHost();
    }

    private function tenantGymId(): ?int
    {
        return $this->onTenantHost() ? (int) $this->hostContext()->gym->id : null;
    }

    /**
     * A request value that should be plain text. Anything else counts as not sent.
     */
    private function textInput(Request $request, string $key): string
    {
        $value = $request->input($key, '');

        return is_string($value) ? $value : '';
    }

    /**
     * Send the person to the sign-in page for the account whose password just
     * changed. The account's role decides it, not the link's surface: links an
     * admin sends from the admin panel carry no surface, and the plain /login
     * route is a 404, so they used to end on "Not Found" after a good reset.
     */
    private function redirectToSignIn(?User $resetUser, string $surface): RedirectResponse
    {
        $role = $resetUser?->role;

        if ($role === User::ROLE_MEMBER || ($role === null && $surface === 'member')) {
            $tenantGymId = $this->tenantGymId();
            $memberGymId = $resetUser?->gym_id;

            // Member sign-in only exists on the gym's own host. Stay here when
            // this is that gym's host; otherwise (the platform host, or another
            // gym's host) go to the member's own gym.
            if ($tenantGymId !== null && ($memberGymId === null || (int) $memberGymId === $tenantGymId)) {
                return redirect()->route('member.login');
            }

            $memberGymUrl = $resetUser?->gym?->tenantBaseUrl();
            if (is_string($memberGymUrl) && $memberGymUrl !== '') {
                return redirect()->away(rtrim($memberGymUrl, '/') . route('member.login', [], false));
            }

            if ($this->onTenantHost()) {
                return redirect()->route('member.login');
            }

            // No gym host to send them to. The gym sign-in page at least loads.
            return redirect()->route('gym.login');
        }

        $isAdmin = $role === User::ROLE_SOFTWARE_ADMIN || ($role === null && $surface === 'admin');

        // Admin sign-in only exists on the platform host; gym sign-in loads on
        // both the platform host and a gym's host.
        if ($isAdmin) {
            if ($this->hostContext()?->isMasterHost()) {
                return redirect()->route('admin.login');
            }

            // Finished on a gym's host or an unknown one. The gym sign-in page
            // there cannot sign an admin in, so go to the platform's admin
            // sign-in instead. The address comes from config, never the request.
            $adminUrl = trim((string) config('cluster.admin_url', ''));
            if (preg_match('#^https?://[^/]+#i', $adminUrl) === 1) {
                return redirect()->away(rtrim($adminUrl, '/') . route('admin.login', [], false));
            }
        }

        return redirect()->route('gym.login');
    }
}
