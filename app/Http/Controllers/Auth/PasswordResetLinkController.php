<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TenantHostContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(Request $request): View
    {
        return view('auth.forgot-password', [
            'surface' => $this->textInput($request, 'surface'),
            'email' => $this->textInput($request, 'email'),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            // A hidden text field on the form. An array here used to reach a
            // string cast and answer with a 500.
            'surface' => ['nullable', 'string'],
        ]);

        $email = mb_strtolower(trim((string) $request->input('email')));
        $throttleKey = 'password-reset-link:' . Str::lower($email . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            return back()->with('status', 'If an account exists for that email, a reset link has been sent.');
        }

        RateLimiter::hit($throttleKey, 60);

        // Several accounts can share an email. Name the one this page is for,
        // or the broker takes whichever row comes first (often a member at
        // another gym) and emails that account's reset link instead.
        $account = User::passwordResetAccount(
            $email,
            null,
            $this->textInput($request, 'surface'),
            $this->tenantGymId(),
        );

        // Always go through the broker: it runs inside a fixed-time box, so an
        // email with no account (id 0 matches nobody) takes as long as one
        // with an account, and response timing cannot reveal who is
        // registered. Skipping the call for unknown emails made that visible.
        Password::sendResetLink(['email' => $email, 'id' => $account?->id ?? 0]);

        return back()->with('status', 'If an account exists for that email, a reset link has been sent.');
    }

    /**
     * A request value that should be plain text. Anything else counts as not sent.
     */
    private function textInput(Request $request, string $key): string
    {
        $value = $request->input($key, '');

        return is_string($value) ? $value : '';
    }

    private function tenantGymId(): ?int
    {
        $hostContext = app()->bound(TenantHostContext::class) ? app(TenantHostContext::class) : null;

        return $hostContext instanceof TenantHostContext && $hostContext->isTenantHost()
            ? (int) $hostContext->gym->id
            : null;
    }
}
