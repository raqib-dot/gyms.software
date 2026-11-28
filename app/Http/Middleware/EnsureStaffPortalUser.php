<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStaffPortalUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        if ($user->isMember()) {
            if ($request->expectsJson() || !$request->isMethodSafe()) {
                abort(403, 'Staff portal access required.');
            }

            return redirect()->route('member.dashboard');
        }

        // A gym owner who came through the signup wizard (only it verifies
        // the email with a code) and is still pre-onboarding has no gym to
        // run yet. Until checkout is done they belong on the package step,
        // and after it on the approval page; the dashboard already sends
        // them there, but Settings and the rest of the portal did not.
        // Owners an admin created by hand are never marked verified, so
        // they keep their access whatever their status says.
        if ($this->isUnpaidSignup($user)) {
            if ($request->expectsJson() || !$request->isMethodSafe()) {
                abort(403, 'Finish registration before using the portal.');
            }

            return redirect()->route(
                $user->hasCompletedOnboardingCheckout() ? 'register.awaiting-approval' : 'register.packages.show'
            );
        }

        return $next($request);
    }

    private function isUnpaidSignup(User $user): bool
    {
        return $user->isGymOwner()
            && $user->isPreOnboarding()
            && $user->hasVerifiedRegistrationEmail();
    }
}

