<?php

namespace App\Http\Controllers\Gym;

use App\Http\Controllers\Concerns\StoresSupportTicketAttachments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Gym\ReplyMemberSupportCaseRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\MemberSupportCaseCreatedNotification;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use App\Models\SupportTicketMessage;
use App\Services\MemberSupportCaseNotifier;
use App\Services\MemberSupportCaseShowPayload;
use App\Services\MemberSupportCasesPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class MemberSupportCaseController extends Controller
{
    use StoresSupportTicketAttachments;

    public function __construct(
        protected MemberSupportCasesPayload $payload,
        protected MemberSupportCaseShowPayload $showPayload,
    ) {}

    /**
     * The member support inbox (React).
     */
    public function index(Request $request): View
    {
        $this->authorize('viewMemberSupportInbox', SupportTicket::class);

        return view('gym.support.member-cases.index', [
            'memberSupportPayload' => $this->payload->build($request->user(), $request->query()),
        ]);
    }

    /**
     * The inbox payload rebuilt for a new filter set or page.
     */
    public function data(Request $request): JsonResponse
    {
        $this->authorize('viewMemberSupportInbox', SupportTicket::class);

        return response()->json($this->payload->build($request->user(), $request->query()));
    }

    public function show(Request $request, SupportTicket $supportTicket): View
    {
        $this->authorize('view', $supportTicket);

        $request->user()?->unreadNotifications()
            ->whereIn('type', [
                MemberSupportCaseCreatedNotification::class,
                MemberSupportCaseRepliedNotification::class,
                MemberSupportCaseStatusChangedNotification::class,
            ])
            ->where('data->support_ticket_id', $supportTicket->id)
            ->update(['read_at' => now()]);

        return view('gym.support.member-cases.show', [
            'memberSupportCasePayload' => $this->showPayload->build($request->user(), $supportTicket),
        ]);
    }

    public function reply(
        ReplyMemberSupportCaseRequest $request,
        SupportTicket $supportTicket,
        MemberSupportCaseNotifier $notifier,
    ): RedirectResponse|JsonResponse {
        $this->authorize('replyAsGymResponder', $supportTicket);

        $isInternalNote = $request->boolean('internal')
            && SupportTicketMessage::supportsInternalNotes();

        if (!$isInternalNote && $supportTicket->status === SupportTicket::STATUS_CLOSED) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => 'Reopen the case before replying.',
                    'errors' => ['message' => ['Reopen the case before replying.']],
                ], 422);
            }

            return back()->withErrors([
                'message' => 'Reopen the case before replying.',
            ]);
        }

        $validated = $request->validated();

        $message = $supportTicket->messages()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['message'],
            'is_staff_reply' => true,
            'is_internal_note' => $isInternalNote,
            'attachments' => [],
        ]);

        $attachments = $this->storeUploadedAttachments($request->file('attachments', []), $supportTicket, $message->id);
        if ($attachments !== []) {
            $message->update(['attachments' => $attachments]);
        }

        if ($isInternalNote) {
            // Notes are staff-only: no status change and nothing sent to the member.
            $flash = 'Internal note saved.';
        } else {
            $supportTicket->update([
                'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
                'last_reply_at' => now(),
                'closed_at' => null,
                'closed_by' => null,
            ]);

            $supportTicket->loadMissing('gym', 'requester');
            $notifier->notifyRequesterOfReply($supportTicket, $message);
            $flash = 'Reply sent to the member.';
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $flash,
                'payload' => $this->showPayload->build($request->user(), $supportTicket),
            ]);
        }

        return back()->with('success', $flash);
    }

    public function close(
        Request $request,
        SupportTicket $supportTicket,
        MemberSupportCaseNotifier $notifier,
    ): RedirectResponse|JsonResponse {
        $this->authorize('replyAsGymResponder', $supportTicket);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $request->user()->id,
        ]);

        $supportTicket->loadMissing('gym', 'requester');
        $notifier->notifyRequesterOfStatus($supportTicket, SupportTicket::STATUS_CLOSED, true);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'The member support case has been closed.',
                'payload' => $this->showPayload->build($request->user(), $supportTicket),
            ]);
        }

        return redirect()
            ->route('gym.support.members.show', $supportTicket)
            ->with('success', 'The member support case has been closed.');
    }

    public function reopen(
        Request $request,
        SupportTicket $supportTicket,
        MemberSupportCaseNotifier $notifier,
    ): RedirectResponse|JsonResponse {
        $this->authorize('replyAsGymResponder', $supportTicket);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
            'closed_at' => null,
            'closed_by' => null,
            'last_reply_at' => now(),
        ]);

        $supportTicket->loadMissing('gym', 'requester');
        $notifier->notifyRequesterOfStatus($supportTicket, SupportTicket::STATUS_WAITING_ON_REQUESTER, true);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'The member support case has been reopened.',
                'payload' => $this->showPayload->build($request->user(), $supportTicket),
            ]);
        }

        return redirect()
            ->route('gym.support.members.show', $supportTicket)
            ->with('success', 'The member support case has been reopened.');
    }

    /**
     * Hand the case to a staff member (or back to the unassigned pool).
     */
    public function assign(Request $request, SupportTicket $supportTicket): RedirectResponse|JsonResponse
    {
        $this->authorize('replyAsGymResponder', $supportTicket);

        if (!Schema::hasColumn('support_tickets', 'assigned_user_id')) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => 'Assignments are not available on this server yet.',
                ], 422);
            }

            return back()->withErrors(['assigned_user_id' => 'Assignments are not available on this server yet.']);
        }

        $validated = $request->validate([
            'assigned_user_id' => ['nullable', 'integer'],
        ]);

        $assigneeId = $validated['assigned_user_id'] ?? null;
        $flash = 'The case is back in the unassigned pool.';

        if ($assigneeId !== null) {
            $assignee = User::query()
                ->where('gym_id', $supportTicket->gym_id)
                ->whereIn('role', [
                    User::ROLE_GYM_OWNER,
                    User::ROLE_GYM_MANAGER,
                    User::ROLE_GYM_FRONT_DESK,
                ])
                ->find($assigneeId);

            if ($assignee === null) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'message' => 'Pick a staff member from this gym.',
                        'errors' => ['assigned_user_id' => ['Pick a staff member from this gym.']],
                    ], 422);
                }

                return back()->withErrors(['assigned_user_id' => 'Pick a staff member from this gym.']);
            }

            $name = trim(trim((string) $assignee->first_name).' '.trim((string) $assignee->last_name));
            if ($name === '') {
                $name = trim((string) $assignee->name) !== '' ? trim((string) $assignee->name) : 'a staff member';
            }
            $flash = 'The case has been assigned to '.$name.'.';
        }

        $supportTicket->update(['assigned_user_id' => $assigneeId]);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $flash,
                'payload' => $this->showPayload->build($request->user(), $supportTicket),
            ]);
        }

        return back()->with('success', $flash);
    }
}
