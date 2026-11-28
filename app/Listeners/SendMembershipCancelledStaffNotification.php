<?php

namespace App\Listeners;

use App\Events\MembershipCancelled;
use App\Notifications\MembershipCancelledStaffNotification;
use App\Services\GymStaffNotifier;

class SendMembershipCancelledStaffNotification
{
    public function __construct(protected GymStaffNotifier $notifier)
    {
    }

    public function handle(MembershipCancelled $event): void
    {
        $membership = $event->membership->loadMissing(['user', 'membershipPlan']);

        $this->notifier->send($membership->gym_id, 'membership_cancelled', new MembershipCancelledStaffNotification($membership));
    }
}
