<?php

namespace App\Mail;

use App\Models\Gym;
use App\Models\User;
use App\Services\QrCodeService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MemberCredentialsMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly User $member,
        public readonly string $tempPassword,
        public readonly ?string $pinCode,
        public readonly string $signInQrPayload,
        public readonly ?string $signInQrSvg,
        public readonly string $loginUrl,
    ) {
    }

    public function build(): self
    {
        $fromAddress = (string) config('mail.from.address', 'no-reply@gyms.software');
        $fromName = trim((string) $this->gym->name) !== ''
            ? trim((string) $this->gym->name)
            : (string) config('mail.from.name', 'Gyms.Software');

        // Gmail (and most clients) strip inline <svg>, so the QR must go out
        // as a CID-embedded PNG; the SVG stays as a fallback for when GD is
        // unavailable and no PNG could be rendered.
        $signInQrPng = app(QrCodeService::class)->png($this->signInQrPayload, 320, 1);

        return $this
            ->from($fromAddress, $fromName)
            ->subject("Your {$this->gym->name} sign-in credentials")
            ->view('emails.member-credentials')
            ->with(['signInQrPng' => is_string($signInQrPng) && $signInQrPng !== '' ? $signInQrPng : null]);
    }
}
