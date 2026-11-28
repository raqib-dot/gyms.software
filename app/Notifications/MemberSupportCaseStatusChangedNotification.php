<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use App\Notifications\Concerns\ResolvesSupportCaseActionUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MemberSupportCaseStatusChangedNotification extends Notification
{
    use Queueable;
    use ResolvesSupportCaseActionUrl;

    public function __construct(
        public readonly SupportTicket $ticket,
        public readonly string $status,
        public readonly bool $changedByStaff,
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
            'title' => $this->titleFor($notifiable),
            'message' => $this->messageFor($notifiable),
            'action_url' => $this->supportCaseActionUrl(
                $notifiable,
                $this->ticket,
                'member/support/' . $this->ticket->id,
                'gym/support/members/' . $this->ticket->id,
            ),
            'severity' => $this->status === SupportTicket::STATUS_CLOSED ? 'warning' : 'info',
            'gym_id' => $this->ticket->gym_id,
            'entity' => [
                'type' => 'member_support_case',
                'id' => $this->ticket->id,
            ],
            'support_ticket_id' => $this->ticket->id,
            'status' => $this->status,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->titleFor($notifiable) . ': #' . $this->ticket->id . ' ' . $this->ticket->subject)
            ->view('emails.member-support-case-status-changed', [
                'ticket' => $this->ticket,
                'ticketUrl' => $this->supportCaseActionUrl(
                    $notifiable,
                    $this->ticket,
                    'member/support/' . $this->ticket->id,
                    'gym/support/members/' . $this->ticket->id,
                ),
                'title' => $this->titleFor($notifiable),
                'statusMessage' => $this->messageFor($notifiable),
            ]);
    }

    private function titleFor(object $notifiable): string
    {
        return $this->status === SupportTicket::STATUS_CLOSED
            ? 'Support case closed'
            : 'Support case reopened';
    }

    private function messageFor(object $notifiable): string
    {
        $memberAudience = method_exists($notifiable, 'isMember') && $notifiable->isMember();

        if ($this->status === SupportTicket::STATUS_CLOSED) {
            return $memberAudience
                ? ($this->changedByStaff ? 'The gym team closed your support case.' : 'You closed this support case.')
                : ($this->changedByStaff ? 'Your team closed this member support case.' : 'The member closed this support case.');
        }

        return $memberAudience
            ? ($this->changedByStaff ? 'The gym team reopened your support case.' : 'You reopened this support case.')
            : ($this->changedByStaff ? 'Your team reopened this member support case.' : 'The member reopened this support case.');
    }
}
