<?php

namespace App\Policies;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SupportTicketPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->isGymOwner() || $user->isSoftwareAdmin() || $user->isMember();
    }

    public function view(User $user, SupportTicket $ticket): bool
    {
        if ($user->isSoftwareAdmin()) {
            return $ticket->isPlatformSupport();
        }

        if ($ticket->isPlatformSupport()) {
            return $user->isGymOwner()
                && $user->gym_id === $ticket->gym_id
                && $user->id === ($ticket->requester_user_id ?: $ticket->created_by);
        }

        if ($ticket->isMemberSupport()) {
            if ($user->isMember()) {
                return $user->gym_id === $ticket->gym_id
                    && $user->id === ($ticket->requester_user_id ?: $ticket->created_by);
            }

            return ($user->isGymOwner() || $user->isGymAdmin() || $user->isFrontDesk())
                && $user->gym_id === $ticket->gym_id;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->isGymOwner();
    }

    public function createMember(User $user): bool
    {
        return $user->isMember();
    }

    public function reply(User $user, SupportTicket $ticket): bool
    {
        if ($ticket->isPlatformSupport()) {
            return $user->isGymOwner()
                && $user->gym_id === $ticket->gym_id
                && $user->id === ($ticket->requester_user_id ?: $ticket->created_by);
        }

        if ($ticket->isMemberSupport()) {
            return $user->isMember()
                && $user->gym_id === $ticket->gym_id
                && $user->id === ($ticket->requester_user_id ?: $ticket->created_by);
        }

        return false;
    }

    public function viewAdminQueue(User $user): bool
    {
        return $user->isSoftwareAdmin();
    }

    public function replyAsAdmin(User $user, SupportTicket $ticket): bool
    {
        return $user->isSoftwareAdmin();
    }

    public function updateStatus(User $user, SupportTicket $ticket): bool
    {
        return $user->isSoftwareAdmin();
    }

    public function viewMemberSupportInbox(User $user): bool
    {
        return $user->isGymOwner() || $user->isGymAdmin() || $user->isFrontDesk();
    }

    public function replyAsGymResponder(User $user, SupportTicket $ticket): bool
    {
        return $ticket->isMemberSupport()
            && ($user->isGymOwner() || $user->isGymAdmin() || $user->isFrontDesk())
            && $user->gym_id === $ticket->gym_id;
    }
}
