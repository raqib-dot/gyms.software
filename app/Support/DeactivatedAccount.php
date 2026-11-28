<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * An account a software admin has deactivated (users.is_active = false) must
 * not sign in or keep a session: "Deactivate Account" and the bulk "suspend"
 * promise that the person cannot log in until the account is turned back on.
 *
 * One exception: a gym owner still signing up is created switched off and is
 * switched on by checkout or admin approval. That owner has to be able to sign
 * in to finish the sign-up; the approval and onboarding checks decide what
 * they can reach. Once approved, an owner who is switched off was switched
 * off by an admin, even if they have not picked a package yet.
 */
final class DeactivatedAccount
{
    public static function blocksSignIn(mixed $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        // The column is NOT NULL with a default of true; a missing value is
        // not a deactivation and must never lock anyone out.
        if ($user->is_active === null || (bool) $user->is_active) {
            return false;
        }

        return ! self::isOwnerStillSigningUp($user);
    }

    /**
     * The same rule as a query constraint, for Auth::attempt() credentials,
     * so a deactivated row is never picked as the account to sign in.
     */
    public static function constrainToSignInAllowed(Builder $query): void
    {
        $query->where(function (Builder $allowed): void {
            $allowed->where('is_active', true)
                ->orWhereNull('is_active')
                ->orWhere(function (Builder $owner): void {
                    $owner->where('role', User::ROLE_GYM_OWNER)
                        ->where('account_status', User::ACCOUNT_STATUS_PRE_ONBOARDING)
                        ->whereNull('approved_at');
                });
        });
    }

    public static function message(User $user): string
    {
        if ($user->isSoftwareAdmin() || $user->isGymOwner()) {
            return 'This account has been deactivated. Please contact support.';
        }

        return 'This account has been deactivated. Please contact your gym.';
    }

    private static function isOwnerStillSigningUp(User $user): bool
    {
        return $user->isGymOwner() && $user->isPreOnboarding() && $user->approved_at === null;
    }
}
