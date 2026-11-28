<?php

namespace App\Mail;

use App\Models\Gym;
use App\Models\StaffInvitation as StaffInvitationModel;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class StaffInvitation extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Gym $gym,
        public readonly StaffInvitationModel $invitation,
        public readonly string $acceptUrl,
        public readonly string $loginUrl,
        public readonly CarbonInterface $expiresAt,
        public readonly ?string $subjectLineOverride = null,
        public readonly ?string $htmlContentOverride = null,
    ) {
    }

    public function build(): self
    {
        $subject = $this->subjectLineOverride ?: "You're invited to {$this->gym->name} on Gyms.Software";

        if ($this->htmlContentOverride !== null) {
            return $this
                ->subject($subject)
                ->view('emails.reach.raw', [
                    'html' => $this->htmlContentOverride,
                ]);
        }

        return $this
            ->subject($subject)
            ->view('emails.staff-invite');
    }
}
