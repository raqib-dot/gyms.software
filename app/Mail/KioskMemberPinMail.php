<?php

namespace App\Mail;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class KioskMemberPinMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly User $member,
        public readonly string $pinCode,
        public readonly string $signInQrPayload = '',
        public readonly ?string $signInQrSvg = null,
    ) {
    }

    public function build(): self
    {
        $fromAddress = (string) config('mail.from.address', 'no-reply@gyms.software');
        $fromName = trim((string) $this->gym->name) !== ''
            ? trim((string) $this->gym->name)
            : (string) config('mail.from.name', 'Gyms.Software');

        $mail = $this
            ->from($fromAddress, $fromName)
            ->subject("Your {$this->gym->name} kiosk PIN")
            ->view('emails.kiosk-member-pin');

        if (is_string($this->signInQrSvg) && trim($this->signInQrSvg) !== '') {
            $mail->attachData($this->signInQrSvg, 'member-sign-in-qr.svg', [
                'mime' => 'image/svg+xml',
            ]);
        }

        return $mail;
    }
}
