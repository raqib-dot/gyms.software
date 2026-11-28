<?php

namespace App\Mail;

use App\Contracts\ForcesPlatformMailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GymOwnerRegistrationOtpMail extends Mailable implements ForcesPlatformMailSender
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $otpCode,
        public readonly int $expiresInMinutes = 10,
        public readonly ?string $brandLogoUrl = null,
    ) {}

    public function build(): self
    {
        return $this
            ->subject('Verify your email to continue setup')
            ->view('emails.gym-owner-registration-otp');
    }
}
