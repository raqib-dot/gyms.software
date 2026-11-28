<?php

namespace App\Policies;

use App\Models\Feedback;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class FeedbackPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view any feedback
     */
    public function viewAny(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }

    /**
     * Determine if the user can view the feedback
     */
    public function view(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Own feedback (if not anonymous)
        if (!$feedback->is_anonymous && $user->id === $feedback->user_id) {
            return true;
        }

        // Gym staff
        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $feedback->gym_id;
    }

    /**
     * Determine if the user can create feedback
     */
    public function create(User $user): bool
    {
        return true; // All authenticated users can submit feedback
    }

    /**
     * Determine if the user can update the feedback
     */
    public function update(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $feedback->gym_id;
    }

    /**
     * Determine if the user can delete the feedback
     */
    public function delete(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $feedback->gym_id;
    }

    /**
     * Determine if the user can respond to feedback
     */
    public function respond(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $feedback->gym_id;
    }

    /**
     * Determine if the user can resolve feedback
     */
    public function resolve(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $feedback->gym_id;
    }

    /**
     * Determine if the user can assign feedback
     */
    public function assign(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $feedback->gym_id;
    }

    /**
     * Determine if the user can escalate feedback
     */
    public function escalate(User $user, Feedback $feedback): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $feedback->gym_id;
    }
}