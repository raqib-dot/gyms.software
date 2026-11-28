<?php

namespace App\Listeners;

use App\Services\GymMailSenderResolver;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;

class ResolveGymOutgoingSender
{
    public function __construct(
        private readonly GymMailSenderResolver $resolver,
    ) {}

    public function handle(MessageSending $event): void
    {
        if (! $event->message instanceof Email) {
            return;
        }

        $resolved = $this->resolver->resolve($event->message, is_array($event->data) ? $event->data : []);
        $this->resolver->apply($event->message, $resolved);
    }
}
