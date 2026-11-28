<?php

namespace App\Listeners;

use App\Events\MembershipCreated;
use App\Jobs\SendReachAutomationEmailJob;
use App\Models\Gym;

class QueueReachWelcomeNewMemberAutomation
{
    public function handle(MembershipCreated $event): void
    {
        // Imported members already belong to the gym; they are not welcomed
        // as new ones.
        if ($event->fromImport) {
            return;
        }

        $membership = $event->membership;

        $gym = Gym::query()->find((int) $membership->gym_id);
        if (!$gym || !$gym->hasFeature('reach')) {
            return;
        }

        SendReachAutomationEmailJob::dispatch(
            (int) $membership->gym_id,
            'welcome_new_member',
            (int) $membership->id
        );
    }
}
