<?php

namespace App\Mail;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MembershipActivatedMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly Gym $gym,
        public readonly User $owner,
        public readonly string $recipientType = 'owner',
        public readonly array $details = [],
        public readonly ?string $logoUrl = null,
    ) {
    }

    public function build(): self
    {
        $platformName = (string) config('app.name', 'Gyms Software');
        $isAdminRecipient = $this->recipientType === 'admin';

        // Off when the gym finished onboarding after its trial had ended.
        $onTrial = (bool) ($this->details['on_trial'] ?? true);

        $subject = match (true) {
            $isAdminRecipient => "[Admin] Membership activated - {$this->gym->name}",
            $onTrial => "{$platformName} membership activated - your trial is live",
            default => "{$platformName} membership activated",
        };

        return $this
            ->subject($subject)
            ->view('emails.membership-activated');
    }
}

