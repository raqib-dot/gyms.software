<?php

namespace App\Notifications;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Platform support answering a gym owner. It goes out from the platform, not
 * the owner's own gym mailbox, so an emailed reply reaches platform support
 * instead of the owner's own inbox.
 */
class SupportTicketRepliedNotification extends Notification implements ForcesPlatformMailSender
{
    use Queueable;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly SupportTicketMessage $message,
    ) {
    }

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
            'title' => 'New reply to your support ticket',
            'message' => Str::limit($this->message->body, 120),
            'action_url' => route('support-tickets.show', $this->ticket->id),
            'severity' => 'info',
            'gym_id' => $this->ticket->gym_id,
            'entity' => [
                'type' => 'support_ticket',
                'id' => $this->ticket->id,
            ],
            'support_ticket_id' => $this->ticket->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New support reply: #' . $this->ticket->id . ' ' . $this->ticket->subject)
            ->view('emails.support-ticket-replied', [
                'ticket' => $this->ticket,
                'supportMessage' => $this->message,
                'ticketUrl' => route('support-tickets.show', $this->ticket->id),
            ]);
    }
}
