<?php

namespace App\Mail;

use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class KioskRegistrationPaymentFailedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly string $recipientEmail,
        public readonly string $reason,
        public readonly ?string $retryUrl = null,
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
            ->subject("Payment update for {$this->gym->name} registration")
            ->view('emails.kiosk-registration-payment-failed');
    }
}
