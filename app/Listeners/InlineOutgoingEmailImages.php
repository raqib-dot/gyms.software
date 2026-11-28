<?php

namespace App\Listeners;

use App\Services\InlineEmailImageService;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;

class InlineOutgoingEmailImages
{
    public function __construct(
        private readonly InlineEmailImageService $service,
    ) {}

    public function handle(MessageSending $event): void
    {
        if (!$event->message instanceof Email) {
            return;
        }

        if ((string) config('mail.default', '') === 'cluster_relay') {
            return;
        }

        $this->service->embedHostedImages($event->message);
    }
}
