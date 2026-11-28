<?php

namespace App\Policies;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class MembershipPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view any memberships
     */
    public function viewAny(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }

    /**
     * Determine if the user can view the membership
     */
    public function view(User $user, Membership $membership): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Own membership
        if ($user->id === $membership->user_id) {
            return true;
        }

        // Gym staff
        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $membership->gym_id;
    }

    /**
     * Determine if the user can create memberships
     */
    public function create(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner();
    }

    /**
     * Determine if the user can update the membership
     */
    public function update(User $user, Membership $membership): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $membership->gym_id;
    }

    /**
     * Determine if the user can delete the membership
     */
    public function delete(User $user, Membership $membership): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $membership->gym_id;
    }

    /**
     * Determine if the user can pause the membership
     */
    public function pause(User $user, Membership $membership): bool
    {
        if ($user->isSoftwareAdmin() || $user->isGymOwner()) {
            return $user->gym_id === $membership->gym_id || $user->isSoftwareAdmin();
        }

        // Members can pause their own membership
        return $user->id === $membership->user_id && $membership->canPause();
    }

    /**
     * Determine if the user can cancel the membership
     */
    public function cancel(User $user, Membership $membership): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        if ($user->isGymOwner() && $user->gym_id === $membership->gym_id) {
            return true;
        }

        // Members can request cancellation of their own membership
        return $user->id === $membership->user_id && $membership->canCancel();
    }

    /**
     * Determine if the user can change plan
     */
    public function changePlan(User $user, Membership $membership): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $membership->gym_id;
    }
}