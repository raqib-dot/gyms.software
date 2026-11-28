<?php

namespace App\Mail;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GymOwnerWelcomeMail extends Mailable implements ForcesPlatformMailSender
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly User $owner,
        public readonly ?string $logoUrl = null,
        public readonly bool $isTestEmail = false,
    ) {}

    public function build(): self
    {
        $subject = 'Welcome to '.config('app.name', 'Gyms.Software').' - your activation is live';

        if ($this->isTestEmail) {
            $subject = '[Test] '.$subject;
        }

        return $this
            ->subject($subject)
            ->view('emails.gym-owner-welcome');
    }
}
