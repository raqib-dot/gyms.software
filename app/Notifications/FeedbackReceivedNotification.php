<?php

namespace App\Notifications;

use App\Models\Feedback;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class FeedbackReceivedNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly Feedback $feedback)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        $feedback = $this->feedback;

        $severity = in_array((string) $feedback->priority, ['high', 'urgent'], true) ? 'warning' : 'info';

        return [
            'title' => 'New feedback received',
            'message' => $this->summary(),
            'action_url' => route('feedback.show', $feedback->id),
            'severity' => $severity,
            'gym_id' => $feedback->gym_id,
            'entity' => [
                'type' => 'feedback',
                'id' => $feedback->id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('New feedback received')
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary())
            ->action('View feedback', route('feedback.show', $this->feedback->id));

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return 'New feedback received: '.$this->summary();
    }

    protected function summary(): string
    {
        $feedback = $this->feedback;

        $rating = $feedback->rating;
        $category = $feedback->category ?? $feedback->feedback_type ?? 'feedback';

        return $rating
            ? sprintf('%s (%s★)', ucfirst((string) $category), $rating)
            : ucfirst((string) $category);
    }
}
