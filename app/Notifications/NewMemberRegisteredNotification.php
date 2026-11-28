<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewMemberRegisteredNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly Membership $membership)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'New member registered',
            'message' => $this->summary(),
            'action_url' => $this->membership->user_id ? route('members.show', $this->membership->user_id) : null,
            'severity' => 'info',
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
            ->subject('New member registered')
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
        $membership = $this->membership->loadMissing(['user', 'membershipPlan']);

        $memberName = $this->includeMemberDetails()
            ? ($membership->user?->full_name ?? $membership->user?->name)
            : null;
        $planName = $membership->membershipPlan?->name;

        if ($memberName && $planName) {
            return sprintf('%s started a %s membership.', $memberName, $planName);
        }

        if ($memberName) {
            return sprintf('%s started a membership.', $memberName);
        }

        return $planName
            ? sprintf('A new member started a %s membership.', $planName)
            : 'A new member started a membership.';
    }
}
