<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MembershipCancelledStaffNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly Membership $membership)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Membership cancelled',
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
            ->subject('Membership cancelled')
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

        $plan = $planName ? $planName.' membership' : 'membership';

        return $memberName
            ? sprintf("%s's %s was cancelled.", $memberName, $plan)
            : sprintf('A %s was cancelled.', $plan);
    }
}
