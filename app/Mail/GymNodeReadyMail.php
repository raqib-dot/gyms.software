<?php

namespace App\Mail;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent once a gym's own server is live: where to sign in, the username, and
 * — when it is still the one they chose at signup — the password.
 */
class GymNodeReadyMail extends Mailable implements ForcesPlatformMailSender
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly User $owner,
        public readonly string $loginUrl,
        public readonly ?string $password = null,
        public readonly string $nodeCity = '',
        public readonly ?string $logoUrl = null,
    ) {
    }

    public function build(): self
    {
        $host = (string) (parse_url($this->loginUrl, PHP_URL_HOST) ?: $this->loginUrl);

        return $this
            ->subject($this->gym->name.' is live — sign in at '.$host)
            ->view('emails.gym-node-ready');
    }
}
