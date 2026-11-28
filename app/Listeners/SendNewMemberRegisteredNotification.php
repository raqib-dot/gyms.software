<?php

namespace App\Listeners;

use App\Events\MembershipCreated;
use App\Notifications\NewMemberRegisteredNotification;
use App\Services\GymStaffNotifier;

class SendNewMemberRegisteredNotification
{
    public function __construct(protected GymStaffNotifier $notifier)
    {
    }

    public function handle(MembershipCreated $event): void
    {
        // One email per imported row to the owner and each manager used up
        // the gym's monthly email allowance and slowed the import to a crawl.
        if ($event->fromImport) {
            return;
        }

        $membership = $event->membership->loadMissing(['user', 'membershipPlan']);

        $this->notifier->send($membership->gym_id, 'new_member_registered', new NewMemberRegisteredNotification($membership));
    }
}
