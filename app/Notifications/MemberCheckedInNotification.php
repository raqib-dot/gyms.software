<?php

namespace App\Notifications;

use App\Models\CheckIn;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MemberCheckedInNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly CheckIn $checkIn)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        $checkIn = $this->checkIn;

        return [
            'title' => 'Member checked in',
            'message' => $this->summary(),
            'action_url' => $checkIn->user_id ? route('members.show', $checkIn->user_id) : null,
            'severity' => 'info',
            'gym_id' => $checkIn->gym_id,
            'entity' => [
                'type' => 'member',
                'id' => $checkIn->user_id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Member checked in')
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary());

        if ($this->includeMemberDetails() && $this->checkIn->user_id) {
            $message->action('View member', route('members.show', $this->checkIn->user_id));
        }

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return $this->summary();
    }

    protected function summary(): string
    {
        $checkIn = $this->checkIn->loadMissing('user');

        $memberName = $this->includeMemberDetails()
            ? ($checkIn->user?->full_name ?? $checkIn->user?->name ?? 'Member')
            : 'A member';

        $method = (string) ($checkIn->check_in_method ?? 'check-in');

        return sprintf('%s checked in (%s).', $memberName, $method);
    }
}
