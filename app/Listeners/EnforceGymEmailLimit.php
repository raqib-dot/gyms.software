<?php

namespace App\Listeners;

use App\Services\GymEmailLimitService;
use Illuminate\Mail\Events\MessageSending;

class EnforceGymEmailLimit
{
    public function __construct(
        private readonly GymEmailLimitService $emailLimitService,
    ) {
    }

    public function handle(MessageSending $event): void
    {
        $this->emailLimitService->assertCanSend($event);
    }
}
