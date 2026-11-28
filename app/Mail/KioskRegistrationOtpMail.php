<?php

namespace App\Mail;

use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class KioskRegistrationOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly string $otpCode,
        public readonly int $expiresInMinutes = 10,
    ) {
    }

    public function build(): self
    {
        return $this
            ->subject($this->gym->name . ' registration verification code')
            ->view('emails.kiosk-registration-otp');
    }
}
