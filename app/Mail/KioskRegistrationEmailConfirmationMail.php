<?php

namespace App\Mail;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class KioskRegistrationEmailConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly User $member,
        public readonly string $confirmationUrl,
        public readonly int $expiresInDays,
    ) {
    }

    public function build(): self
    {
        $fromAddress = (string) config('mail.from.address', 'no-reply@gyms.software');
        $fromName = trim((string) $this->gym->name) !== ''
            ? trim((string) $this->gym->name)
            : (string) config('mail.from.name', 'Gyms Software');

        return $this
            ->from($fromAddress, $fromName)
            ->subject("Verify your email to receive your {$this->gym->name} PIN")
            ->view('emails.kiosk-registration-email-confirmation');
    }
}
