<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MembershipExpiringStaffNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly Membership $membership)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Membership expiring soon',
            'message' => $this->summary(),
            'action_url' => $this->membership->user_id ? route('members.show', $this->membership->user_id) : null,
            'severity' => 'warning',
            'gym_id' => $this->membership->gym_id,
            'entity' => [
                'type' => 'member',
                'id' => $this->membership->user_id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Membership expiring soon')
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary());

        if ($this->includeMemberDetails() && $this->membership->user_id) {
            $message->action('View member', route('members.show', $this->membership->user_id));
        }

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return $this->summary();
    }

    protected function summary(): string
    {
        $membership = $this->membership->loadMissing('user');

        $memberName = $this->includeMemberDetails()
            ? ($membership->user?->full_name ?? $membership->user?->name)
            : null;
        $endDate = $membership->end_date?->format('j M Y');

        $subject = $memberName ? $memberName."'s membership" : 'A membership';

        return $endDate
            ? sprintf('%s expires on %s.', $subject, $endDate)
            : sprintf('%s is about to expire.', $subject);
    }
}
