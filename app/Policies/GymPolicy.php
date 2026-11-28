<?php

namespace App\Policies;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class GymPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view any gyms
     */
    public function viewAny(User $user): bool
    {
        return $user->isSoftwareAdmin();
    }

    /**
     * Determine if the user can view the gym
     */
    public function view(User $user, Gym $gym): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->gym_id === $gym->id;
    }

    /**
     * Determine if the user can create gyms
     */
    public function create(User $user): bool
    {
        return $user->isSoftwareAdmin();
    }

    /**
     * Determine if the user can update the gym
     */
    public function update(User $user, Gym $gym): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $gym->id;
    }

    /**
     * Determine if the user can delete the gym
     */
    public function delete(User $user, Gym $gym): bool
    {
        return $user->isSoftwareAdmin();
    }

    /**
     * Determine if the user can manage gym settings
     */
    public function manageSettings(User $user, Gym $gym): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $gym->id;
    }

    /**
     * Determine if the user can view gym reports
     */
    public function viewReports(User $user, Gym $gym): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $gym->id;
    }

    /**
     * Determine if the user can manage staff
     */
    public function manageStaff(User $user, Gym $gym): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $gym->id;
    }
}