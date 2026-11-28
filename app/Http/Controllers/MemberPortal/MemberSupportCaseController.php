<?php

namespace App\Http\Controllers\MemberPortal;

use App\Http\Controllers\Concerns\StoresSupportTicketAttachments;
use App\Http\Controllers\Controller;
use App\Http\Requests\MemberPortal\ReplyMemberSupportCaseRequest;
use App\Http\Requests\MemberPortal\StoreMemberSupportCaseRequest;
use App\Models\SupportTicket;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use App\Services\MemberPortalSupportPayload;
use App\Services\MemberSupportCaseNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberSupportCaseController extends Controller
{
    use StoresSupportTicketAttachments;

    public function index(Request $request, MemberPortalSupportPayload $payload): View
    {
        $this->authorize('viewAny', SupportTicket::class);

        return view('member-portal.support.index', [
            'supportPayload' => $payload->index($request->user(), $request->query()),
        ]);
    }

    public function data(Request $request, MemberPortalSupportPayload $payload): JsonResponse
    {
        $this->authorize('viewAny', SupportTicket::class);

        return response()->json($payload->indexData($request->user(), $request->query()));
    }

    public function create(Request $request, MemberPortalSupportPayload $payload): View
    {
        $this->authorize('createMember', SupportTicket::class);

        return view('member-portal.support.create', [
            'supportPayload' => $payload->create($request->user(), $request->query('category')),
        ]);
    }

    public function store(
        StoreMemberSupportCaseRequest $request,
        MemberSupportCaseNotifier $notifier,
    ): JsonResponse|RedirectResponse {
        $member = $request->user();
        $validated = $request->validated();

        $priority = $validated['priority'] ?? null;
        if (!in_array($priority, MemberPortalSupportPayload::SELECTABLE_PRIORITIES, true)) {
            $priority = SupportTicket::PRIORITY_NORMAL;
        }

        $ticket = SupportTicket::query()->create([
            'gym_id' => $member->gym_id,
            'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
            'created_by' => $member->id,
            'requester_user_id' => $member->id,
            'subject' => $validated['subject'],
            'priority' => $priority,
            'category' => $validated['category'] ?? 'general',
            'impact_level' => 'single_user',
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => $request->boolean('notify_via_email', true),
            'last_reply_at' => now(),
        ]);

        $message = $ticket->messages()->create([
            'user_id' => $member->id,
            'body' => $validated['message'],
            'is_staff_reply' => false,
            'attachments' => [],
        ]);

        $attachments = $this->storeUploadedAttachments($request->file('attachments', []), $ticket, $message->id);
        if ($attachments !== []) {
            $message->update(['attachments' => $attachments]);
        }

        $ticket->loadMissing('gym', 'requester');
        $notifier->notifyGymRespondersOfCreated($ticket, $message);

        $flash = __('member_portal.support.flash_created');

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $flash,
                'redirect' => route('member.support.show', $ticket, absolute: false),
            ]);
        }

        return redirect()
            ->route('member.support.show', $ticket)
            ->with('success', $flash);
    }

    public function show(
        Request $request,
        SupportTicket $supportTicket,
        MemberPortalSupportPayload $payload,
    ): View {
        $this->authorize('view', $supportTicket);

        $request->user()?->unreadNotifications()
            ->whereIn('type', [
                MemberSupportCaseRepliedNotification::class,
                MemberSupportCaseStatusChangedNotification::class,
            ])
            ->where('data->support_ticket_id', $supportTicket->id)
            ->update(['read_at' => now()]);

        return view('member-portal.support.show', [
            'supportPayload' => $payload->show($request->user(), $supportTicket),
        ]);
    }

    public function reply(
        ReplyMemberSupportCaseRequest $request,
        SupportTicket $supportTicket,
        MemberSupportCaseNotifier $notifier,
        MemberPortalSupportPayload $payload,
    ): JsonResponse|RedirectResponse {
        $this->authorize('reply', $supportTicket);

        if ($supportTicket->status === SupportTicket::STATUS_CLOSED) {
            $error = __('member_portal.support.flash_reopen_first');

            if ($request->wantsJson()) {
                return response()->json(['message' => $error], 422);
            }

            return back()->withErrors(['message' => $error]);
        }

        $validated = $request->validated();

        $message = $supportTicket->messages()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['message'],
            'is_staff_reply' => false,
            'attachments' => [],
        ]);

        $attachments = $this->storeUploadedAttachments($request->file('attachments', []), $supportTicket, $message->id);
        if ($attachments !== []) {
            $message->update(['attachments' => $attachments]);
        }

        $supportTicket->update([
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'last_reply_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
        ]);

        $supportTicket->loadMissing('gym', 'requester');
        $notifier->notifyGymRespondersOfReply($supportTicket, $message);

        $flash = __('member_portal.support.flash_replied');

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $flash,
                'payload' => $payload->showData($request->user(), $supportTicket),
            ]);
        }

        return back()->with('success', $flash);
    }

    public function close(
        Request $request,
        SupportTicket $supportTicket,
        MemberSupportCaseNotifier $notifier,
        MemberPortalSupportPayload $payload,
    ): JsonResponse|RedirectResponse {
        $this->authorize('reply', $supportTicket);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $request->user()->id,
        ]);

        $supportTicket->loadMissing('gym', 'requester');
        $notifier->notifyGymRespondersOfStatus($supportTicket, SupportTicket::STATUS_CLOSED, false);

        $flash = __('member_portal.support.flash_closed');

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $flash,
                'payload' => $payload->showData($request->user(), $supportTicket),
            ]);
        }

        return redirect()
            ->route('member.support.show', $supportTicket)
            ->with('success', $flash);
    }

    public function reopen(
        Request $request,
        SupportTicket $supportTicket,
        MemberSupportCaseNotifier $notifier,
        MemberPortalSupportPayload $payload,
    ): JsonResponse|RedirectResponse {
        $this->authorize('reply', $supportTicket);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'closed_at' => null,
            'closed_by' => null,
            'last_reply_at' => now(),
        ]);

        $supportTicket->loadMissing('gym', 'requester');
        $notifier->notifyGymRespondersOfStatus($supportTicket, SupportTicket::STATUS_WAITING_ON_STAFF, false);

        $flash = __('member_portal.support.flash_reopened');

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $flash,
                'payload' => $payload->showData($request->user(), $supportTicket),
            ]);
        }

        return redirect()
            ->route('member.support.show', $supportTicket)
            ->with('success', $flash);
    }
}
