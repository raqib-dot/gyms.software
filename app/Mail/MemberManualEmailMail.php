<?php

namespace App\Mail;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MemberManualEmailMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly User $member,
        public readonly string $subjectLine,
        public readonly string $messageBody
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
            ->subject($this->subjectLine)
            ->view('emails.member-manual-message');
    }
}

