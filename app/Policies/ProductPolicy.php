<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ProductPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view any products
     */
    public function viewAny(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }

    /**
     * Determine if the user can view the product
     */
    public function view(User $user, Product $product): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->gym_id === $product->gym_id;
    }

    /**
     * Determine if the user can create products
     */
    public function create(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner();
    }

    /**
     * Determine if the user can update the product
     */
    public function update(User $user, Product $product): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return $user->isGymOwner() && $user->gym_id === $product->gym_id;
    }

    /**
     * Determine if the user can remove (archive) the product
     *
     * Whoever can manage products here, the same people who can create, edit,
     * switch off and restock one (the manage-products gate, finance.process).
     * It used to be the owner alone, so managers and front desk were shown
     * "Remove this product" and always refused. Removing a product that has
     * been sold only switches it off, which the edit form already lets them do.
     */
    public function delete(User $user, Product $product): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return (int) $user->gym_id === (int) $product->gym_id
            && $user->hasDashboardCapability('finance.process');
    }

    /**
     * Determine if the user can manage inventory
     */
    public function manageInventory(User $user, Product $product): bool
    {
        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return ($user->isGymOwner() || $user->isTrainer()) && $user->gym_id === $product->gym_id;
    }

    /**
     * Determine if the user can sell products (EPOS)
     */
    public function sell(User $user): bool
    {
        return $user->isSoftwareAdmin() || $user->isGymOwner() || $user->isTrainer();
    }
}