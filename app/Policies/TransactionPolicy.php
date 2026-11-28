<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class TransactionPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view any transactions
     */
    public function viewAny(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }

    /**
     * Determine if the user can view the transaction
     */
    public function view(User $user, Transaction $transaction): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Own transaction
        if ($user->id === $transaction->customer_id) {
            return true;
        }

        // Gym staff
        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $transaction->gym_id;
    }

    /**
     * Determine if the user can create transactions
     */
    public function create(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }

    /**
     * Determine if the user can update the transaction
     */
    public function update(User $user, Transaction $transaction): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        // Only pending transactions can be updated
        if (!$transaction->isPending()) {
            return false;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $transaction->gym_id;
    }

    /**
     * Determine if the user can void the transaction
     */
    public function void(User $user, Transaction $transaction): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $transaction->gym_id;
    }

    /**
     * Determine if the user can refund the transaction
     */
    public function refund(User $user, Transaction $transaction): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $transaction->gym_id;
    }

    /**
     * Determine if the user can process payment
     */
    public function processPayment(User $user, Transaction $transaction): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $transaction->gym_id;
    }

    /**
     * Determine if the user can view reports
     */
    public function viewReports(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner();
    }
}