<?php

namespace App\Policies;

use App\Models\ClassBooking;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ClassBookingPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view any bookings
     */
    public function viewAny(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }

    /**
     * Determine if the user can view the booking
     */
    public function view(User $user, ClassBooking $booking): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Own booking
        if ($user->id === $booking->user_id) {
            return true;
        }

        // Gym staff
        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $booking->gym_id;
    }

    /**
     * Determine if the user can create bookings
     */
    public function create(User $user): bool
    {
        return true; // All authenticated users can book classes
    }

    /**
     * Determine if the user can update the booking
     */
    public function update(User $user, ClassBooking $booking): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        if (($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $booking->gym_id) {
            return true;
        }

        // Members can only modify their own bookings
        return $user->id === $booking->user_id;
    }

    /**
     * Determine if the user can delete/cancel the booking
     */
    public function delete(User $user, ClassBooking $booking): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        if (($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $booking->gym_id) {
            return true;
        }

        // Members can cancel their own bookings
        return $user->id === $booking->user_id && $booking->canCancel();
    }

    /**
     * Determine if the user can check in the booking
     */
    public function checkIn(User $user, ClassBooking $booking): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $booking->gym_id;
    }

    /**
     * Determine if the user can mark as no-show
     */
    public function markNoShow(User $user, ClassBooking $booking): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $booking->gym_id;
    }
}