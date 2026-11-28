<?php

namespace App\Listeners;

use App\Events\MembershipExpiring;
use App\Notifications\MembershipExpiringStaffNotification;
use App\Services\GymStaffNotifier;

class SendMembershipExpiringStaffNotification
{
    public function __construct(protected GymStaffNotifier $notifier)
    {
    }

    public function handle(MembershipExpiring $event): void
    {
        $membership = $event->membership->loadMissing('user');

        $this->notifier->send($membership->gym_id, 'membership_expiring', new MembershipExpiringStaffNotification($membership));
    }
}
