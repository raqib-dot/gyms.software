<?php

namespace App\Mail;

use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent while somebody is standing at the kiosk part-way through signing up.
 *
 * There is no member row yet — that is the whole point, the address has to be
 * proved before one is created — so this mailable carries the gym and a link
 * and nothing else.
 *
 * The subject has to keep saying "Verify your email": EmailRecipientCompliance
 * lets a verification message reach an address it has never seen before, and it
 * decides that from the class name and the subject.
 */
class KioskRegistrationEmailVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly string $verificationUrl,
        public readonly int $expiresInMinutes,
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
            ->subject("Verify your email to finish signing up at {$this->gym->name}")
            ->view('emails.kiosk-registration-email-verification');
    }
}
