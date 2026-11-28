<?php

namespace App\Listeners;

use App\Services\GymEmailLimitService;
use Illuminate\Mail\Events\MessageSent;

class RecordGymEmailUsage
{
    public function __construct(
        private readonly GymEmailLimitService $emailLimitService,
    ) {
    }

    public function handle(MessageSent $event): void
    {
        $this->emailLimitService->recordSent($event);
    }
}
