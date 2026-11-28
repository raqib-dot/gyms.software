<?php

namespace App\Listeners;

use App\Services\MailHistoryService;
use Illuminate\Mail\Events\MessageSent;

class LogOutgoingEmail
{
    public function __construct(
        private readonly MailHistoryService $mailHistoryService,
    ) {
    }

    public function handle(MessageSent $event): void
    {
        $this->mailHistoryService->logMessageSent($event);
    }
}
