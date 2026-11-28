<?php

namespace App\Policies;

use App\Models\GymClass;
use App\Models\User;

/**
 * Class types follow the same 'classes.manage' capability as the Classes
 * menu, the schedule and the session pages (the manage-classes gate).
 *
 * The old check allowed only the owner and coaches. A manager saw Classes
 * in the menu and could run the timetable, but got a 403 on the class
 * type pages and could not add a class type at all. Software admins pass
 * through Gate::before.
 */
class GymClassPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->managesClasses($user);
    }

    public function view(User $user, GymClass $gymClass): bool
    {
        return $this->managesClasses($user)
            && $user->gym_id === $gymClass->gym_id;
    }

    public function create(User $user): bool
    {
        return $this->managesClasses($user);
    }

    public function update(User $user, GymClass $gymClass): bool
    {
        return $this->managesClasses($user)
            && $user->gym_id === $gymClass->gym_id;
    }

    public function delete(User $user, GymClass $gymClass): bool
    {
        return $this->managesClasses($user)
            && $user->gym_id === $gymClass->gym_id;
    }

    private function managesClasses(User $user): bool
    {
        return $user->hasDashboardCapability('classes.manage');
    }
}
