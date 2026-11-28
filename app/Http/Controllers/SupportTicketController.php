<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StoresSupportTicketAttachments;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketOwnerMessageNotification;
use App\Notifications\SupportTicketRepliedNotification;
use App\Notifications\SupportTicketStatusChangedNotification;
use App\Services\SupportTicketClusterSyncService;
use App\Services\SupportTicketShowPayload;
use App\Services\SupportTicketsPayload;
use App\Support\SupportTicketAttachments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupportTicketController extends Controller
{
    use StoresSupportTicketAttachments;

    public function __construct(protected SupportTicketsPayload $payload) {}

    /**
     * The support tickets page (React).
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', SupportTicket::class);

        return view('support-tickets.index', [
            'ticketsPayload' => $this->payload->build($request->user(), $request->query()),
        ]);
    }

    /**
     * The tickets payload rebuilt for a new filter set or page.
     */
    public function data(Request $request): JsonResponse
    {
        $this->authorize('viewAny', SupportTicket::class);

        return response()->json($this->payload->build($request->user(), $request->query()));
    }

    public function create(): View
    {
        $this->authorize('create', SupportTicket::class);

        return view('support-tickets.create', [
            'priorities' => SupportTicket::PRIORITIES,
            'categories' => SupportTicket::CATEGORIES,
            'impactLevels' => SupportTicket::IMPACT_LEVELS,
            'gymLocations' => [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', SupportTicket::class);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:180'],
            'priority' => ['required', 'string', 'in:' . implode(',', SupportTicket::PRIORITIES)],
            'category' => ['nullable', 'string', 'in:' . implode(',', SupportTicket::CATEGORIES)],
            'impact_level' => ['nullable', 'string', 'in:' . implode(',', SupportTicket::IMPACT_LEVELS)],
            'gym_location_id' => ['nullable', 'integer', 'min:1'],
            'message' => ['required', 'string', 'max:5000'],
            'notify_via_email' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => SupportTicketAttachments::rules(),
        ]);

        $user = $request->user();

        $ticket = SupportTicket::create([
            'gym_id' => $user->gym_id,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'created_by' => $user->id,
            'requester_user_id' => $user->id,
            'subject' => $validated['subject'],
            'priority' => $validated['priority'],
            'category' => $validated['category'] ?? 'general',
            'impact_level' => $validated['impact_level'] ?? 'single_user',
            'gym_location_id' => $validated['gym_location_id'] ?? null,
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => $request->boolean('notify_via_email', true),
            'last_reply_at' => now(),
        ]);

        $ownerMessage = $ticket->messages()->create([
            'user_id' => $user->id,
            'body' => $validated['message'],
            'is_admin_reply' => false,
            'attachments' => [],
        ]);

        $attachments = $this->storeUploadedAttachments(
            $request->file('attachments', []),
            $ticket,
            $ownerMessage->id,
        );
        if ($attachments !== []) {
            $ownerMessage->update(['attachments' => $attachments]);
        }

        $this->notifySoftwareAdminsOfOwnerMessage($ticket, $ownerMessage->body, true);
        app(SupportTicketClusterSyncService::class)->syncOwnerActivityToAdmin($ticket, $ownerMessage);

        return redirect()
            ->route('support-tickets.show', $ticket)
            ->with('success', 'Your support ticket has been submitted successfully.');
    }

    public function show(Request $request, SupportTicket $supportTicket): View
    {
        $this->authorize('view', $supportTicket);

        $user = $request->user();
        if ($user) {
            $user->unreadNotifications()
                ->whereIn('type', [
                    SupportTicketRepliedNotification::class,
                    SupportTicketStatusChangedNotification::class,
                ])
                ->where('data->support_ticket_id', $supportTicket->id)
                ->update(['read_at' => now()]);
        }

        return view('support-tickets.show', [
            'ticketShowPayload' => app(SupportTicketShowPayload::class)->build($user, $supportTicket),
        ]);
    }

    public function reply(Request $request, SupportTicket $supportTicket): RedirectResponse|JsonResponse
    {
        $this->authorize('reply', $supportTicket);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => SupportTicketAttachments::rules(),
        ]);

        $ownerMessage = $supportTicket->messages()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['message'],
            'is_admin_reply' => false,
            'attachments' => [],
        ]);

        $attachments = $this->storeUploadedAttachments(
            $request->file('attachments', []),
            $supportTicket,
            $ownerMessage->id,
        );
        if ($attachments !== []) {
            $ownerMessage->update(['attachments' => $attachments]);
        }

        $this->notifySoftwareAdminsOfOwnerMessage($supportTicket, $ownerMessage->body, false);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'last_reply_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
        ]);

        app(SupportTicketClusterSyncService::class)->syncOwnerActivityToAdmin($supportTicket, $ownerMessage);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Your reply has been added to the ticket.',
                'payload' => app(SupportTicketShowPayload::class)
                    ->build($request->user(), $supportTicket->refresh()),
            ]);
        }

        return back()->with('success', 'Your reply has been added to the ticket.');
    }

    public function close(Request $request, SupportTicket $supportTicket): RedirectResponse|JsonResponse
    {
        $this->authorize('reply', $supportTicket);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $request->user()->id,
        ]);

        app(SupportTicketClusterSyncService::class)->syncOwnerActivityToAdmin($supportTicket);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'The ticket has been closed.',
                'payload' => app(SupportTicketShowPayload::class)
                    ->build($request->user(), $supportTicket->refresh()),
            ]);
        }

        return back()->with('success', 'The ticket has been closed.');
    }

    public function reopen(Request $request, SupportTicket $supportTicket): RedirectResponse|JsonResponse
    {
        $this->authorize('reply', $supportTicket);

        $supportTicket->update([
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'closed_at' => null,
            'closed_by' => null,
            'last_reply_at' => now(),
        ]);

        app(SupportTicketClusterSyncService::class)->syncOwnerActivityToAdmin($supportTicket);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'The ticket has been reopened.',
                'payload' => app(SupportTicketShowPayload::class)
                    ->build($request->user(), $supportTicket->refresh()),
            ]);
        }

        return back()->with('success', 'The ticket has been reopened.');
    }

    protected function notifySoftwareAdminsOfOwnerMessage(SupportTicket $ticket, string $messageBody, bool $isNewTicket): void
    {
        $softwareAdmins = User::query()
            ->withoutGlobalScope('gym')
            ->where('role', 'software_admin')
            ->get();

        foreach ($softwareAdmins as $softwareAdmin) {
            $softwareAdmin->notify(new SupportTicketOwnerMessageNotification(
                $ticket,
                $messageBody,
                $isNewTicket,
            ));
        }
    }
}
