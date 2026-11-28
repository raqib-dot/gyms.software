<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Notifications\Concerns\ResolvesSupportCaseActionUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class MemberSupportCaseCreatedNotification extends Notification
{
    use Queueable;
    use ResolvesSupportCaseActionUrl;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly SupportTicketMessage $message,
    ) {}

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        // "Email me updates" is the member's own choice, so it only mutes
        // their emails. Gym staff are emailed about the case either way.
        $requesterId = (int) ($this->ticket->requester_user_id ?: $this->ticket->created_by);
        $isRequester = $requesterId > 0 && (int) ($notifiable->id ?? 0) === $requesterId;

        if ((!$isRequester || $this->ticket->notify_via_email) && !empty($notifiable->email)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'New member support case',
            'message' => Str::limit($this->message->body, 120),
            'action_url' => $this->supportCaseActionUrl(
                $notifiable,
                $this->ticket,
                'member/support/' . $this->ticket->id,
                'gym/support/members/' . $this->ticket->id,
            ),
            'severity' => 'info',
            'gym_id' => $this->ticket->gym_id,
            'entity' => [
                'type' => 'member_support_case',
                'id' => $this->ticket->id,
            ],
            'support_ticket_id' => $this->ticket->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New member support case: #' . $this->ticket->id . ' ' . $this->ticket->subject)
            ->view('emails.member-support-case-created', [
                'ticket' => $this->ticket,
                'supportMessage' => $this->message,
                'ticketUrl' => $this->supportCaseActionUrl(
                    $notifiable,
                    $this->ticket,
                    'member/support/' . $this->ticket->id,
                    'gym/support/members/' . $this->ticket->id,
                ),
            ]);
    }
}
