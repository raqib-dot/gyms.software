<?php

namespace App\Services;

use App\Mail\MemberSupportExternalReplyMail;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\MemberSupportCaseCreatedNotification;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

class MemberSupportCaseNotifier
{
    public function notifyGymRespondersOfCreated(SupportTicket $ticket, SupportTicketMessage $message): void
    {
        $notification = new MemberSupportCaseCreatedNotification($ticket, $message);

        foreach ($this->gymRespondersFor($ticket) as $responder) {
            $this->notifySafely($responder, $notification);
        }
    }

    public function notifyGymRespondersOfReply(SupportTicket $ticket, SupportTicketMessage $message): void
    {
        $notification = new MemberSupportCaseRepliedNotification($ticket, $message);

        foreach ($this->gymRespondersFor($ticket) as $responder) {
            $this->notifySafely($responder, $notification);
        }
    }

    public function notifyGymRespondersOfStatus(SupportTicket $ticket, string $status, bool $changedByStaff): void
    {
        $notification = new MemberSupportCaseStatusChangedNotification($ticket, $status, $changedByStaff);

        foreach ($this->gymRespondersFor($ticket) as $responder) {
            $this->notifySafely($responder, $notification);
        }
    }

    public function notifyRequesterOfReply(SupportTicket $ticket, SupportTicketMessage $message): void
    {
        $requester = $ticket->requester ?? $ticket->creator;

        if ($requester instanceof User) {
            $this->notifySafely($requester, new MemberSupportCaseRepliedNotification($ticket, $message));

            return;
        }

        $email = trim((string) ($ticket->requester_email ?? ''));
        if ($email === '' || !$ticket->notify_via_email) {
            return;
        }

        try {
            Mail::to($email)->send(new MemberSupportExternalReplyMail($ticket, $message));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function notifyRequesterOfStatus(SupportTicket $ticket, string $status, bool $changedByStaff): void
    {
        $requester = $ticket->requester ?? $ticket->creator;
        if (!$requester instanceof User) {
            return;
        }

        $this->notifySafely($requester, new MemberSupportCaseStatusChangedNotification($ticket, $status, $changedByStaff));
    }

    /**
     * A failing mail transport must not fail the support action itself — the
     * ticket/reply is already saved by the time notifications go out.
     */
    private function notifySafely(User $user, Notification $notification): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function gymRespondersFor(SupportTicket $ticket): Collection
    {
        return User::query()
            ->where('gym_id', $ticket->gym_id)
            ->where('is_active', true)
            ->whereIn('role', ['gym_owner', 'gym_admin'])
            ->get();
    }
}
