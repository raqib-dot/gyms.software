<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class SupportTicketOwnerMessageNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly string $messageBody,
        public readonly bool $isNewTicket,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->isNewTicket ? 'New support ticket submitted' : 'New owner reply in support ticket',
            'message' => Str::limit($this->messageBody, 120),
            'action_url' => route('admin.support-tickets.show', $this->ticket->id),
            'severity' => 'info',
            'gym_id' => $this->ticket->gym_id,
            'entity' => [
                'type' => 'support_ticket',
                'id' => $this->ticket->id,
            ],
            'support_ticket_id' => $this->ticket->id,
        ];
    }
}
