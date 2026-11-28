<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class UserPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        // Software admins can view all users
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Gym staff can view users in their own gym according to role-scoped checks.
        return $user->isStaff();
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, User $model): bool
    {
        // Software admins can view anyone
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Users can view themselves
        if ($user->id === $model->id) {
            return true;
        }

        // Users can only view users in their own gym
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Gym owners and admins can view all users in their gym
        if ($user->isGymOwner() || $user->isGymAdmin()) {
            return true;
        }

        // Coaches/front desk can view members.
        if (($user->isTrainer() || $user->isFrontDesk()) && $model->isMember()) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        // Software admins can create any user
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Gym owners and managers can create users in their gym.
        return $user->isGymOwner() || $user->isGymAdmin();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, User $model): bool
    {
        // Software admins can update anyone
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Users can update themselves
        if ($user->id === $model->id) {
            return true;
        }

        // Cannot update users from different gyms
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Gym owners can update anyone in their gym
        if ($user->isGymOwner()) {
            return true;
        }

        // Gym managers can update coaches, front desk, and members.
        if ($user->isGymAdmin()) {
            return in_array($model->role, ['gym_trainer', 'gym_front_desk', 'member'], true);
        }

        // Front desk can only update member details.
        if ($user->isFrontDesk()) {
            return $model->isMember();
        }

        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, User $model): bool
    {
        // Cannot delete yourself
        if ($user->id === $model->id) {
            return false;
        }

        // Software admins can delete anyone
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Cannot delete users from different gyms
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Gym owners can delete anyone in their gym
        if ($user->isGymOwner()) {
            return true;
        }

        // Gym managers can remove coaches, front desk, and members.
        if ($user->isGymAdmin()) {
            return in_array($model->role, ['gym_trainer', 'gym_front_desk', 'member'], true);
        }

        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, User $model): bool
    {
        return $this->delete($user, $model);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, User $model): bool
    {
        // Only software admins can permanently delete
        return $user->role === 'software_admin';
    }

    /**
     * Determine whether the user can check in the member.
     */
    public function checkIn(User $user, User $model): bool
    {
        // Only members can be checked in
        if ($model->role !== 'member') {
            return false;
        }

        // Users can check themselves in
        if ($user->id === $model->id) {
            return true;
        }

        // Must be in the same gym
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Staff can check in members
        return $user->isStaff();
    }

    /**
     * Determine whether the user can manage the member's membership.
     */
    public function manageMembership(User $user, User $model): bool
    {
        // Only members have memberships
        if ($model->role !== 'member') {
            return false;
        }

        // Software admins can manage any membership
        if ($user->role === 'software_admin') {
            return true;
        }

        // Must be in the same gym
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Gym owners and admins can manage memberships
        return $user->isGymOwner() || $user->isGymAdmin() || $user->isFrontDesk();
    }

    /**
     * Determine whether the user can book classes for the member.
     */
    public function bookClass(User $user, User $model): bool
    {
        // Only members can book classes
        if ($model->role !== 'member') {
            return false;
        }

        // Users can book classes for themselves
        if ($user->id === $model->id) {
            return true;
        }

        // Must be in the same gym
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Staff can book classes for members
        return $user->isGymOwner() || $user->isGymAdmin() || $user->isTrainer() || $user->isFrontDesk();
    }

    /**
     * Determine whether the user can impersonate the member.
     */
    public function impersonate(User $user, User $model): bool
    {
        // Cannot impersonate yourself
        if ($user->id === $model->id) {
            return false;
        }

        // Only certain roles can impersonate
        if (!($user->isSoftwareAdmin() || $user->isGymOwner())) {
            return false;
        }

        // Software admins can impersonate anyone
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Gym owners can only impersonate users in their gym
        if ($user->isGymOwner()) {
            return $user->gym_id === $model->gym_id
                && in_array($model->role, ['gym_admin', 'gym_front_desk', 'gym_trainer', 'member'], true);
        }

        return false;
    }

    /**
     * Determine whether the user can change the member's role.
     */
    public function changeRole(User $user, User $model): bool
    {
        // Cannot change your own role
        if ($user->id === $model->id) {
            return false;
        }

        // Software admins can change anyone's role
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Must be in the same gym
        if ($user->gym_id !== $model->gym_id) {
            return false;
        }

        // Gym owners can change roles within their gym (except other owners)
        if ($user->isGymOwner() && !$model->isGymOwner()) {
            return true;
        }

        return false;
    }
}
