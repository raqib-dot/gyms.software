<?php

namespace App\Listeners;

use App\Events\MemberCheckedIn;
use App\Notifications\MemberCheckedInNotification;
use App\Services\GymStaffNotifier;

class SendMemberCheckedInNotification
{
    public function __construct(protected GymStaffNotifier $notifier)
    {
    }

    public function handle(MemberCheckedIn $event): void
    {
        $checkIn = $event->checkIn->loadMissing('user');

        $this->notifier->send($checkIn->gym_id, 'member_checked_in', new MemberCheckedInNotification($checkIn));
    }
}
