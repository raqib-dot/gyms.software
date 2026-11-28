<?php

namespace App\Policies;

use App\Models\Enquiry;
use App\Models\User;

/**
 * Enquiries are a software-admin queue. Gym owners and members never see them,
 * so every ability here asks the same question as the admin support queue does.
 */
class EnquiryPolicy
{
    public function viewAdminQueue(User $user): bool
    {
        return $user->isSoftwareAdmin();
    }

    public function view(User $user, Enquiry $enquiry): bool
    {
        return $user->isSoftwareAdmin();
    }

    public function reply(User $user, Enquiry $enquiry): bool
    {
        return $user->isSoftwareAdmin();
    }

    public function update(User $user, Enquiry $enquiry): bool
    {
        return $user->isSoftwareAdmin();
    }
}
