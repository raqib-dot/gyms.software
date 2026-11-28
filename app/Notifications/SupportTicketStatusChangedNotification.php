<?php

namespace App\Notifications;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the gym owner that the support team resolved or reopened one of
 * their platform support tickets. Counted alongside reply notifications in
 * the sidebar/header unread badges and marked read when the ticket is viewed.
 * Sent from the platform, not the owner's own gym mailbox.
 */
class SupportTicketStatusChangedNotification extends Notification implements ForcesPlatformMailSender
{
    use Queueable;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly string $status,
    ) {}

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($this->ticket->notify_via_email && !empty($notifiable->email)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'message' => '#' . $this->ticket->id . ' ' . $this->ticket->subject,
            'action_url' => route('support-tickets.show', $this->ticket->id),
            'severity' => 'info',
            'gym_id' => $this->ticket->gym_id,
            'entity' => [
                'type' => 'support_ticket',
                'id' => $this->ticket->id,
            ],
            'support_ticket_id' => $this->ticket->id,
            'status' => $this->status,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title() . ': #' . $this->ticket->id . ' ' . $this->ticket->subject)
            ->line($this->status === SupportTicket::STATUS_CLOSED
                ? 'The support team resolved your ticket "' . $this->ticket->subject . '".'
                : 'The support team reopened your ticket "' . $this->ticket->subject . '".')
            ->action('View the ticket', route('support-tickets.show', $this->ticket->id))
            ->line($this->status === SupportTicket::STATUS_CLOSED
                ? 'If the problem comes back, reply to the ticket and it will reopen.'
                : 'We will follow up on the ticket.');
    }

    private function title(): string
    {
        return $this->status === SupportTicket::STATUS_CLOSED
            ? 'Your support ticket was resolved'
            : 'Your support ticket was reopened';
    }
}
