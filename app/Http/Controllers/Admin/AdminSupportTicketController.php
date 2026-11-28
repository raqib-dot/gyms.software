<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\StoresSupportTicketAttachments;
use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\SupportTicketOwnerMessageNotification;
use App\Notifications\SupportTicketRepliedNotification;
use App\Notifications\SupportTicketStatusChangedNotification;
use App\Services\SupportTicketClusterSyncService;
use App\Support\SupportTicketAttachments;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminSupportTicketController extends Controller
{
    use ReadsScalarQueryInput;
    use StoresSupportTicketAttachments;

    public function index(Request $request): View
    {
        $this->authorize('viewAdminQueue', SupportTicket::class);

        $tickets = $this->supportTicketsQuery($request)
            ->paginate($this->requestPerPage($request))
            ->withQueryString();

        $stats = $this->buildSupportStats();

        return view('admin.support-tickets.index', [
            'tickets' => $tickets,
            'stats' => $stats,
            'statuses' => SupportTicket::STATUSES,
            'priorities' => SupportTicket::PRIORITIES,
            'adminSupportCentrePayload' => $this->buildSupportCentrePayload($tickets, $stats, $request),
        ]);
    }

    public function apiIndex(Request $request): JsonResponse
    {
        $this->authorize('viewAdminQueue', SupportTicket::class);

        $tickets = $this->supportTicketsQuery($request)
            ->paginate($this->requestPerPage($request))
            ->withQueryString();

        return response()->json($this->buildSupportCentrePayload($tickets, $this->buildSupportStats(), $request));
    }

    public function apiShow(Request $request, SupportTicket $supportTicket): JsonResponse
    {
        $this->authorize('replyAsAdmin', $supportTicket);
        abort_unless($supportTicket->isPlatformSupport(), 404);

        $supportTicket->load([
            'gym:id,name,slug,email',
            'requester:id,first_name,last_name,name,email',
            'creator:id,first_name,last_name,name,email',
            'assignee:id,first_name,last_name,name,email',
            'messages.user:id,first_name,last_name,name,email',
        ])->loadCount('messages');

        return response()->json([
            'ticket' => $this->ticketPayload($supportTicket),
            'messages' => $supportTicket->messages->map(fn (SupportTicketMessage $message) => $this->messagePayload($message))->values(),
        ]);
    }

    public function apiStore(Request $request): JsonResponse
    {
        $this->authorize('viewAdminQueue', SupportTicket::class);

        $validated = $request->validate([
            'gym_id' => ['required', 'integer', 'exists:gyms,id'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'owner_email' => ['nullable', 'email', 'max:255'],
            // 180 is what an owner's own ticket allows and what the admin node
            // accepts back from a gym's node. A longer subject would get every
            // reply the owner sends from their node refused.
            'subject' => ['required', 'string', 'max:180'],
            'message' => ['nullable', 'string', 'max:5000'],
            'priority' => ['required', 'string', Rule::in(['low', 'medium', 'high', 'urgent', SupportTicket::PRIORITY_NORMAL])],
            'product_area' => ['nullable', 'string', 'max:80'],
            'assignee_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $sync = app(SupportTicketClusterSyncService::class);
        $owner = $this->gymOwnerForNewTicket((int) $validated['gym_id'], $validated['owner_email'] ?? null);
        $message = null;

        $ticket = DB::transaction(function () use ($request, $validated, $sync, $owner, &$message): SupportTicket {
            // The ticket belongs to the gym's owner, not to the admin who
            // typed it: an owner only sees and answers tickets they are the
            // requester of, and replies and status changes notify the requester.
            $ticket = SupportTicket::query()->create([
                'gym_id' => $validated['gym_id'],
                'created_by' => $request->user()->id,
                'requester_user_id' => $owner?->id,
                'requester_name' => $validated['owner_name'] ?? null,
                'requester_email' => $validated['owner_email'] ?? null,
                'assigned_user_id' => $validated['assignee_id'] ?? null,
                'subject' => $validated['subject'],
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => $this->databasePriority($validated['priority']),
                'category' => $this->databaseProductArea($validated['product_area'] ?? 'other'),
                'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            ]);

            // A gym on its own node has its owner accounts there, and that
            // node gives the ticket to one of them when it arrives.
            if ($owner === null && !$sync->isHostedOnClientNode($ticket)) {
                throw ValidationException::withMessages([
                    'gym_id' => 'This gym has no owner account, so nobody at the gym could open the ticket. Add an owner to the gym first.',
                ]);
            }

            if (!empty($validated['message'])) {
                $message = $ticket->messages()->create([
                    'user_id' => $request->user()->id,
                    'body' => $validated['message'],
                    'is_admin_reply' => true,
                    'attachments' => [],
                ]);
            }

            return $ticket;
        });

        // A gym on its own node is told by that node when the ticket arrives.
        if ($message !== null && $owner !== null && !$sync->isHostedOnClientNode($ticket)) {
            $owner->notify(new SupportTicketRepliedNotification($ticket, $message));
        }

        $sync->syncAdminUpdateToSourceNode($ticket, $message);

        $ticket->load([
            'gym:id,name,slug,email',
            'requester:id,first_name,last_name,name,email',
            'creator:id,first_name,last_name,name,email',
            'assignee:id,first_name,last_name,name,email',
            'latestMessage.user:id,first_name,last_name,name,email',
        ])->loadCount('messages');

        return response()->json([
            'ticket' => $this->ticketPayload($ticket),
        ], 201);
    }

    /**
     * The owner a ticket opened by platform support is for: the one whose
     * email was typed, otherwise the gym's first owner.
     */
    private function gymOwnerForNewTicket(int $gymId, ?string $email): ?User
    {
        $owners = User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_GYM_OWNER)
            ->orderBy('id')
            ->get();

        $email = trim((string) $email);

        return $owners->first(fn (User $owner): bool => $email !== '' && strcasecmp((string) $owner->email, $email) === 0)
            ?? $owners->first();
    }

    public function apiBulkUpdate(Request $request): JsonResponse
    {
        $this->authorize('viewAdminQueue', SupportTicket::class);

        $validated = $request->validate([
            'ticket_ids' => ['required', 'array', 'min:1'],
            'ticket_ids.*' => ['integer', 'distinct'],
            'status' => ['nullable', 'string', Rule::in(['new', 'open', 'in_progress', 'awaiting_owner', 'answered', 'closed', SupportTicket::STATUS_WAITING_ON_STAFF, SupportTicket::STATUS_WAITING_ON_REQUESTER, SupportTicket::STATUS_CLOSED])],
            'assignee_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $updates = [];
        if (!empty($validated['status'])) {
            $status = $this->databaseStatus($validated['status']);
            $updates['status'] = $status;
            $updates['closed_at'] = $status === SupportTicket::STATUS_CLOSED ? now() : null;
            $updates['closed_by'] = $status === SupportTicket::STATUS_CLOSED ? $request->user()->id : null;
        }

        if ($request->has('assignee_id')) {
            $updates['assigned_user_id'] = $validated['assignee_id'];
        }

        if ($updates === []) {
            return response()->json(['updated' => 0]);
        }

        $transitioning = collect();
        if (isset($updates['status'])) {
            $transitioning = SupportTicket::query()
                ->platformSupport()
                ->whereIn('id', $validated['ticket_ids'])
                ->where('status', '!=', $updates['status'])
                ->with(['requester', 'creator', 'gym'])
                ->get();
        }

        $updated = SupportTicket::query()
            ->platformSupport()
            ->whereIn('id', $validated['ticket_ids'])
            ->update($updates);

        foreach ($transitioning as $ticket) {
            $this->notifyRequesterOfStatusChange(
                $ticket,
                SupportTicket::normalizeStatus($ticket->status),
                $updates['status'],
            );
        }

        // Send the new status to each gym's own node, re-read so closed_at
        // and closed_by are the saved values.
        if ($transitioning->isNotEmpty()) {
            $sync = app(SupportTicketClusterSyncService::class);

            SupportTicket::query()
                ->whereIn('id', $transitioning->modelKeys())
                ->with(['gym', 'closer'])
                ->get()
                ->each(fn (SupportTicket $ticket) => $sync->syncAdminUpdateToSourceNode($ticket));
        }

        return response()->json(['updated' => $updated]);
    }

    private function supportTicketsQuery(Request $request): Builder
    {
        $query = SupportTicket::query()
            ->platformSupport()
            ->with([
                'gym:id,name,slug,email',
                'requester:id,first_name,last_name,name,email',
                'creator:id,first_name,last_name,name,email',
                'assignee:id,first_name,last_name,name,email',
                'latestMessage.user:id,first_name,last_name,name,email',
            ])
            ->withCount('messages')
            ->orderByDesc('updated_at');

        if ($request->filled('status')) {
            $status = $this->scalarInput($request, 'status');
            if ($status === 'unassigned') {
                $query->whereNull('assigned_user_id');
            } else {
                $query->where('status', $this->databaseStatus($status));
            }
        }

        if ($request->filled('priority')) {
            $query->where('priority', $this->databasePriority($this->scalarInput($request, 'priority')));
        }

        if ($request->filled('assignee')) {
            $assignee = $this->scalarInput($request, 'assignee');
            if ($assignee === 'unassigned') {
                $query->whereNull('assigned_user_id');
            } elseif (is_numeric($assignee)) {
                $query->where('assigned_user_id', (int) $assignee);
            }
        }

        $productArea = $this->scalarInput($request, 'product_area') ?: $this->scalarInput($request, 'productArea');
        if ($productArea !== '') {
            $query->where('category', $this->databaseProductArea($productArea));
        }

        if ($fromDate = $this->requestDate($request, 'from')) {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        if ($toDate = $this->requestDate($request, 'to')) {
            $query->whereDate('created_at', '<=', $toDate);
        }

        if ($request->filled('search')) {
            $search = $this->scalarInput($request, 'search');
            $ticketId = preg_replace('/\D+/', '', $search);
            $query->where(function (Builder $builder) use ($search, $ticketId): void {
                $builder->where('subject', 'like', '%' . $search . '%')
                    ->orWhere('requester_email', 'like', '%' . $search . '%')
                    ->orWhere('requester_name', 'like', '%' . $search . '%')
                    ->when($ticketId !== '', fn (Builder $idQuery) => $idQuery->orWhere('id', (int) $ticketId))
                    ->orWhereHas('gym', function (Builder $gymQuery) use ($search): void {
                        $gymQuery->where('name', 'like', '%' . $search . '%')
                            ->orWhere('email', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('requester', function (Builder $creatorQuery) use ($search): void {
                        $creatorQuery
                            ->where('email', 'like', '%' . $search . '%')
                            ->orWhere('name', 'like', '%' . $search . '%')
                            ->orWhere('first_name', 'like', '%' . $search . '%')
                            ->orWhere('last_name', 'like', '%' . $search . '%');
                    })
                    ->orWhereHas('creator', function (Builder $creatorQuery) use ($search): void {
                        $creatorQuery
                            ->where('email', 'like', '%' . $search . '%')
                            ->orWhere('name', 'like', '%' . $search . '%')
                            ->orWhere('first_name', 'like', '%' . $search . '%')
                            ->orWhere('last_name', 'like', '%' . $search . '%');
                    });
            });
        }

        return $query;
    }

    private function requestPerPage(Request $request): int
    {
        $perPage = (int) ($request->integer('per_page') ?: $request->integer('perPage') ?: 10);

        return min(max($perPage, 5), 50);
    }

    private function buildSupportStats(): array
    {
        $baseQuery = SupportTicket::query()->platformSupport();
        $now = now();
        $currentWindowStart = $now->copy()->subDays(30);
        $previousWindowStart = $now->copy()->subDays(60);
        $total = (clone $baseQuery)->count();
        $closed = (clone $baseQuery)->where('status', SupportTicket::STATUS_CLOSED)->count();
        $backlog = (clone $baseQuery)
            ->whereIn('status', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_WAITING_ON_STAFF])
            ->count();

        $firstReplyRows = (clone $baseQuery)
            ->whereNotNull('last_reply_at')
            ->where('last_reply_at', '>=', $currentWindowStart)
            ->latest('last_reply_at')
            ->limit(500)
            ->get(['created_at', 'last_reply_at']);

        $previousFirstReplyRows = (clone $baseQuery)
            ->whereNotNull('last_reply_at')
            ->where('last_reply_at', '>=', $previousWindowStart)
            ->where('last_reply_at', '<', $currentWindowStart)
            ->latest('last_reply_at')
            ->limit(500)
            ->get(['created_at', 'last_reply_at']);

        $resolvedRows = (clone $baseQuery)
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $currentWindowStart)
            ->latest('closed_at')
            ->limit(500)
            ->get(['created_at', 'closed_at']);

        $previousResolvedRows = (clone $baseQuery)
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', $previousWindowStart)
            ->where('closed_at', '<', $currentWindowStart)
            ->latest('closed_at')
            ->limit(500)
            ->get(['created_at', 'closed_at']);

        $open = (clone $baseQuery)->where('status', SupportTicket::STATUS_OPEN)->count();
        $awaitingOwner = (clone $baseQuery)->where('status', SupportTicket::STATUS_WAITING_ON_REQUESTER)->count();
        $answeredToday = (clone $baseQuery)
            ->where('status', SupportTicket::STATUS_WAITING_ON_REQUESTER)
            ->whereDate('updated_at', today())
            ->count();
        $urgentHigh = (clone $baseQuery)
            ->whereIn('priority', [SupportTicket::PRIORITY_URGENT, SupportTicket::PRIORITY_HIGH])
            ->where('status', '!=', SupportTicket::STATUS_CLOSED)
            ->count();

        return [
            'total' => $total,
            'total_this_month' => (clone $baseQuery)->where('created_at', '>=', $now->copy()->startOfMonth())->count(),
            'current_30_days' => (clone $baseQuery)->where('created_at', '>=', $currentWindowStart)->count(),
            'previous_30_days' => (clone $baseQuery)
                ->where('created_at', '>=', $previousWindowStart)
                ->where('created_at', '<', $currentWindowStart)
                ->count(),
            'open' => $open,
            'open_current_30_days' => (clone $baseQuery)
                ->where('status', SupportTicket::STATUS_OPEN)
                ->where('created_at', '>=', $currentWindowStart)
                ->count(),
            'open_previous_30_days' => (clone $baseQuery)
                ->where('status', SupportTicket::STATUS_OPEN)
                ->where('created_at', '>=', $previousWindowStart)
                ->where('created_at', '<', $currentWindowStart)
                ->count(),
            'owner_replied' => (clone $baseQuery)->where('status', SupportTicket::STATUS_WAITING_ON_STAFF)->count(),
            'awaiting_owner_reply' => $awaitingOwner,
            'awaiting_current_30_days' => (clone $baseQuery)
                ->where('status', SupportTicket::STATUS_WAITING_ON_REQUESTER)
                ->where('created_at', '>=', $currentWindowStart)
                ->count(),
            'awaiting_previous_30_days' => (clone $baseQuery)
                ->where('status', SupportTicket::STATUS_WAITING_ON_REQUESTER)
                ->where('created_at', '>=', $previousWindowStart)
                ->where('created_at', '<', $currentWindowStart)
                ->count(),
            'answered' => $awaitingOwner,
            'answered_today' => $answeredToday,
            'answered_yesterday' => (clone $baseQuery)
                ->where('status', SupportTicket::STATUS_WAITING_ON_REQUESTER)
                ->whereDate('updated_at', today()->subDay())
                ->count(),
            'closed' => $closed,
            'urgent_high' => $urgentHigh,
            'urgent_high_current_30_days' => (clone $baseQuery)
                ->whereIn('priority', [SupportTicket::PRIORITY_URGENT, SupportTicket::PRIORITY_HIGH])
                ->where('status', '!=', SupportTicket::STATUS_CLOSED)
                ->where('created_at', '>=', $currentWindowStart)
                ->count(),
            'urgent_high_previous_30_days' => (clone $baseQuery)
                ->whereIn('priority', [SupportTicket::PRIORITY_URGENT, SupportTicket::PRIORITY_HIGH])
                ->where('status', '!=', SupportTicket::STATUS_CLOSED)
                ->where('created_at', '>=', $previousWindowStart)
                ->where('created_at', '<', $currentWindowStart)
                ->count(),
            'backlog' => $backlog,
            'resolution_rate' => $total > 0 ? round(($closed / $total) * 100, 1) : 0,
            'resolved_count' => $closed,
            'csat_score' => null,
            'csat_count' => 0,
            'avg_first_response_minutes' => $this->averageMinutes($firstReplyRows, 'created_at', 'last_reply_at'),
            'avg_first_response_previous_minutes' => $this->averageMinutes($previousFirstReplyRows, 'created_at', 'last_reply_at'),
            'first_reply_count' => $firstReplyRows->count(),
            'previous_first_reply_count' => $previousFirstReplyRows->count(),
            'avg_resolution_minutes' => $this->averageMinutes($resolvedRows, 'created_at', 'closed_at'),
            'avg_resolution_previous_minutes' => $this->averageMinutes($previousResolvedRows, 'created_at', 'closed_at'),
            'resolved_current_count' => $resolvedRows->count(),
            'resolved_previous_count' => $previousResolvedRows->count(),
        ];
    }

    private function buildSupportCentrePayload(LengthAwarePaginator $tickets, array $stats, Request $request): array
    {
        $assignees = User::query()
            ->where('role', 'software_admin')
            ->orderBy('name')
            ->limit(24)
            ->get(['id', 'first_name', 'last_name', 'name', 'email']);

        $gyms = Gym::query()
            ->orderBy('name')
            ->limit(80)
            ->get(['id', 'name', 'email']);

        $attentionTickets = SupportTicket::query()
            ->platformSupport()
            ->with(['gym:id,name,slug,email', 'assignee:id,first_name,last_name,name,email'])
            ->withCount('messages')
            ->where('status', '!=', SupportTicket::STATUS_CLOSED)
            ->where(function ($builder): void {
                $builder
                    ->whereIn('priority', [SupportTicket::PRIORITY_URGENT, SupportTicket::PRIORITY_HIGH])
                    ->orWhereNull('assigned_user_id')
                    ->orWhere('updated_at', '<=', now()->subHours(4));
            })
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderBy('updated_at')
            ->limit(6)
            ->get();

        $routes = [
            'index' => route('admin.support-tickets.index', absolute: false),
            'dashboard' => route('dashboard', absolute: false),
            'knowledgeBase' => null,
            'knowledge_base' => null,
        ];

        $api = [
            'index' => '/api/super-admin/support-centre',
            'tickets' => '/api/super-admin/support-centre/tickets',
            'bulkUpdate' => '/api/super-admin/support-centre/tickets/bulk',
            'bulk_update' => '/api/super-admin/support-centre/tickets/bulk',
        ];

        $productArea = $this->scalarInput($request, 'product_area') ?: $this->scalarInput($request, 'productArea');
        $filters = [
            'search' => $this->scalarInput($request, 'search'),
            'status' => $this->uiStatus($this->scalarInput($request, 'status')),
            'priority' => $this->uiPriority($this->scalarInput($request, 'priority')),
            'assignee' => $this->scalarInput($request, 'assignee'),
            'productArea' => $productArea,
            'product_area' => $productArea,
            'from' => $this->scalarInput($request, 'from'),
            'to' => $this->scalarInput($request, 'to'),
            'page' => (int) ($request->integer('page') ?: 1),
            'perPage' => $this->requestPerPage($request),
            'per_page' => $this->requestPerPage($request),
        ];

        $filterOptions = [
            'statuses' => $this->supportStatusOptions(),
            'priorities' => [
                ['value' => 'low', 'label' => 'Low'],
                ['value' => 'medium', 'label' => 'Medium'],
                ['value' => 'high', 'label' => 'High'],
                ['value' => 'urgent', 'label' => 'Urgent'],
            ],
            'productAreas' => $this->productAreaOptions(),
            'product_areas' => $this->productAreaOptions(),
            'assignees' => $assignees->map(fn (User $user) => [
                'value' => (string) $user->id,
                'label' => $this->userDisplayName($user),
            ])->prepend(['value' => 'unassigned', 'label' => 'Unassigned'])->values(),
            'gyms' => $gyms->map(fn (Gym $gym) => [
                'value' => (string) $gym->id,
                'label' => $gym->name,
                'email' => $gym->email,
            ])->values(),
            'rowsPerPage' => [5, 10, 25, 50],
        ];

        $kpis = $this->kpiPayload($stats);
        $attentionPayload = $attentionTickets->map(fn (SupportTicket $ticket) => $this->attentionPayload($ticket))->values();
        $recentActivityPayload = $this->recentActivityPayload();

        $tools = [
            ['id' => 'new_macro', 'label' => 'New Macro', 'description' => 'Create a reusable response', 'tone' => 'purple', 'action' => 'macro', 'enabled' => false, 'disabledReason' => 'Macro creation is coming soon.'],
            ['id' => 'saved_replies', 'label' => 'Saved Replies', 'description' => 'Manage response templates', 'tone' => 'green', 'action' => 'saved_replies', 'enabled' => false, 'disabledReason' => 'Saved replies are coming soon.'],
            ['id' => 'internal_notes', 'label' => 'Internal Notes', 'description' => 'Add notes inside an open ticket', 'tone' => 'orange', 'action' => 'notes', 'requiresTicket' => true, 'enabled' => true],
            ['id' => 'help_articles', 'label' => 'Help Articles', 'description' => 'Knowledge base is not available', 'tone' => 'blue', 'action' => 'knowledge_base', 'enabled' => false, 'disabledReason' => 'Knowledge base articles are not available.'],
        ];

        return [
            'meta' => [
                'title' => 'Support Centre',
                'subtitle' => 'Central queue for all gym owner support requests. Monitor, respond and resolve faster.',
                'date_range' => $this->formatDateRange($request),
            ],
            'routes' => $routes,
            'api' => $api,
            'filters' => $filters,
            'filterOptions' => $filterOptions,
            'options' => $filterOptions,
            'kpis' => $kpis,
            'metrics' => $kpis,
            'tickets' => $tickets->getCollection()->map(fn (SupportTicket $ticket) => $this->ticketPayload($ticket))->values(),
            'pagination' => [
                'from' => $tickets->firstItem() ?? 0,
                'to' => $tickets->lastItem() ?? 0,
                'total' => $tickets->total(),
                'currentPage' => $tickets->currentPage(),
                'lastPage' => $tickets->lastPage(),
                'perPage' => $tickets->perPage(),
                'prevUrl' => $tickets->previousPageUrl(),
                'nextUrl' => $tickets->nextPageUrl(),
                'current_page' => $tickets->currentPage(),
                'last_page' => $tickets->lastPage(),
                'per_page' => $tickets->perPage(),
                'prev_url' => $tickets->previousPageUrl(),
                'next_url' => $tickets->nextPageUrl(),
            ],
            'needsAttention' => $attentionPayload,
            'needs_attention' => $attentionPayload,
            'performance' => $this->performancePayload($stats),
            'recentActivity' => $recentActivityPayload,
            'latest_replies' => $recentActivityPayload,
            'knowledgeBaseTools' => $tools,
            'tools' => $tools,
            'aiAssist' => [
                'enabled' => true,
                'label' => 'AI Assist is here',
                'description' => 'Summarise ticket threads, draft owner replies and suggest next actions.',
                'endpointReady' => false,
                'comingSoonMessage' => 'AI Assist is coming soon.',
                'requiresTicketMessage' => 'Open a ticket to use AI Assist on its conversation.',
                'useCases' => ['Summarise thread', 'Draft customer reply', 'Suggest next action'],
            ],
            'permissions' => [
                'canCreate' => true,
                'canBulkUpdate' => true,
                'canExport' => true,
            ],
        ];
    }

    private function ticketPayload(SupportTicket $ticket): array
    {
        $assigneeName = $this->userDisplayName($ticket->assignee);
        $requesterName = $this->requesterDisplayName($ticket);
        $requesterEmail = $ticket->requester_email ?: ($ticket->requester?->email ?? $ticket->creator?->email ?? '');
        $gymName = $ticket->gym?->name ?? 'Unknown gym';
        $status = $this->uiStatus($ticket->status);
        $priority = $this->uiPriority($ticket->priority);
        $sla = $this->slaPayload($ticket);
        $createdAt = $ticket->created_at;
        $updatedAt = $ticket->updated_at;

        return [
            'id' => (string) $ticket->id,
            'ticketNumber' => $this->ticketCode($ticket),
            'code' => $this->ticketCode($ticket),
            'url' => route('admin.support-tickets.show', $ticket, absolute: false),
            'detailUrl' => route('admin.support-tickets.show', $ticket, absolute: false),
            'apiUrl' => '/api/super-admin/support-centre/tickets/' . $ticket->id,
            'gymId' => $ticket->gym_id ? (string) $ticket->gym_id : '',
            'gymName' => $gymName,
            'gymEmail' => $ticket->gym?->email ?? '',
            'gymUrl' => $ticket->gym
                ? route('admin.gyms.show', $ticket->gym->slug ?: $ticket->gym->getKey(), absolute: false)
                : null,
            'gymInitials' => $this->initials($gymName),
            'ownerName' => $requesterName,
            'ownerEmail' => $requesterEmail,
            'subject' => $ticket->subject,
            'preview' => str($ticket->latestMessage?->body ?? 'No messages yet.')->limit(96)->toString(),
            'status' => $status,
            'statusLabel' => $this->statusLabel($status),
            'statusTone' => $this->statusTone($status),
            'priority' => $priority,
            'priorityLabel' => $this->priorityLabel($priority),
            'priorityTone' => $this->priorityTone($priority),
            'productArea' => $this->uiProductArea($ticket->category ?? 'other'),
            'productAreaLabel' => $this->productAreaLabel($this->uiProductArea($ticket->category ?? 'other')),
            'assigneeId' => $ticket->assigned_user_id ? (string) $ticket->assigned_user_id : null,
            'assigneeName' => $assigneeName ?: 'Unassigned',
            'assigneeAvatarUrl' => null,
            'assigneeInitials' => $assigneeName ? $this->initials($assigneeName) : '',
            'repliesCount' => (int) ($ticket->messages_count ?? 0),
            'comments' => (int) ($ticket->messages_count ?? 0),
            'slaStatus' => $sla['status'],
            'slaRemainingLabel' => $sla['label'],
            'slaTone' => $sla['tone'],
            'createdAt' => $createdAt?->toIso8601String(),
            'updatedAt' => $updatedAt?->toIso8601String(),
            'lastReplyAt' => $ticket->last_reply_at?->toIso8601String(),
            'lastUpdatedRelative' => $updatedAt?->diffForHumans(short: true) ?? '',
            'lastUpdatedAbsolute' => $updatedAt?->format('M j, Y H:i') ?? '',
            'rowMeta' => $this->ticketRowMeta($ticket, $requesterName, (int) ($ticket->messages_count ?? 0)),
            'gym' => [
                'name' => $gymName,
                'initials' => $this->initials($gymName),
                'url' => $ticket->gym
                    ? route('admin.gyms.show', $ticket->gym->slug ?: $ticket->gym->getKey(), absolute: false)
                    : null,
            ],
            'requester' => [
                'name' => $requesterName,
                'email' => $requesterEmail,
            ],
            'assignee' => [
                'name' => $assigneeName ?: 'Unassigned',
                'initials' => $assigneeName ? $this->initials($assigneeName) : '',
                'assigned' => (bool) $ticket->assignee,
            ],
            'statusBadge' => [
                'value' => $status,
                'label' => $this->statusLabel($status),
                'tone' => $this->statusTone($status),
            ],
            'priorityBadge' => [
                'value' => $priority,
                'label' => $this->priorityLabel($priority),
                'tone' => $this->priorityTone($priority),
            ],
            'sla' => $sla,
            'product_area' => $this->uiProductArea($ticket->category ?? 'other'),
            'last_updated' => [
                'relative' => $updatedAt?->diffForHumans(short: true) ?? '',
                'absolute' => $updatedAt?->format('M j, Y H:i') ?? '',
            ],
        ];
    }

    private function attentionPayload(SupportTicket $ticket): array
    {
        $ticketPayload = $this->ticketPayload($ticket);
        $attentionStartedAt = $ticket->assigned_user_id ? $ticket->updated_at : ($ticket->created_at ?? $ticket->updated_at);
        $age = $attentionStartedAt
            ? $this->formatMinutes((int) round($attentionStartedAt->diffInMinutes(now(), true)), '0m')
            : 'recently';
        $reason = $ticketPayload['sla']['breached']
            ? 'SLA breached by ' . $ticketPayload['slaRemainingLabel']
            : ($ticket->assigned_user_id ? 'High priority open for ' . $age : 'Unassigned for ' . $age);

        return [
            'id' => (string) $ticket->id,
            'ticketNumber' => $ticketPayload['ticketNumber'],
            'code' => $ticketPayload['code'],
            'url' => $ticketPayload['url'],
            'subject' => $ticket->subject,
            'gymName' => $ticket->gym?->name ?? 'Unknown gym',
            'gym' => $ticket->gym?->name ?? 'Unknown gym',
            'assigneeName' => $ticketPayload['assigneeName'],
            'assignee' => $ticketPayload['assigneeName'],
            'priority' => [
                'value' => $ticketPayload['priority'],
                'label' => $ticketPayload['priorityLabel'],
                'tone' => $ticketPayload['priorityTone'],
            ],
            'priorityLabel' => $ticketPayload['priorityLabel'],
            'time' => $ticket->updated_at?->diffForHumans(short: true) ?? '',
            'reason' => $reason,
            'slaStatus' => $ticketPayload['slaStatus'],
            'slaLabel' => $ticketPayload['sla']['breached']
                ? $ticketPayload['slaRemainingLabel'] . ' overdue'
                : $ticketPayload['slaRemainingLabel'] . ' remaining',
            'apiUrl' => $ticketPayload['apiUrl'],
        ];
    }

    private function messagePayload(SupportTicketMessage $message): array
    {
        $author = $this->userDisplayName($message->user) ?: 'Unknown user';

        return [
            'id' => (string) $message->id,
            'authorName' => $author,
            'authorInitials' => $this->initials($author),
            'body' => $message->body,
            'isStaffReply' => $message->isStaffReply(),
            'createdAt' => $message->created_at?->toIso8601String(),
            'time' => $message->created_at?->diffForHumans(short: true) ?? '',
            'attachments' => $message->attachments ?? [],
        ];
    }

    private function kpiPayload(array $stats): array
    {
        $totalTrend = $this->countTrend((int) $stats['current_30_days'], (int) $stats['previous_30_days']);
        $openTrend = $this->countTrend((int) $stats['open_current_30_days'], (int) $stats['open_previous_30_days']);
        $awaitingTrend = $this->countTrend((int) $stats['awaiting_current_30_days'], (int) $stats['awaiting_previous_30_days']);
        $answeredTrend = $this->countTrend((int) $stats['answered_today'], (int) $stats['answered_yesterday'], 6);
        $urgentTrend = $this->countTrend((int) $stats['urgent_high_current_30_days'], (int) $stats['urgent_high_previous_30_days']);
        $responseTrend = $this->durationTrend(
            $stats['avg_first_response_minutes'] ?? null,
            $stats['avg_first_response_previous_minutes'] ?? null,
            (int) ($stats['first_reply_count'] ?? 0),
            (int) ($stats['previous_first_reply_count'] ?? 0),
        );

        return [
            [
                'id' => 'total',
                'label' => 'Total Tickets',
                'value' => number_format($stats['total']),
                'trend' => $totalTrend['trend'] ?? null,
                'direction' => $totalTrend['direction'] ?? null,
                'comparison' => $totalTrend ? 'vs last 30 days' : null,
                'subtext' => $totalTrend ? null : $this->pluralLine((int) $stats['total_this_month'], 'new this month', 'new this month'),
                'tone' => 'blue',
                'sparkline' => $totalTrend ? [18, 20, 19, 23, 22, 24, 28, 26] : null,
            ],
            [
                'id' => 'open',
                'label' => 'Open',
                'value' => number_format($stats['open']),
                'trend' => $openTrend['trend'] ?? null,
                'direction' => $openTrend['direction'] ?? null,
                'comparison' => $openTrend ? 'vs last 30 days' : null,
                'subtext' => $openTrend ? null : ((int) $stats['open'] > 0 ? 'Needs first response' : 'Queue clear'),
                'tone' => 'cyan',
                'sparkline' => $openTrend ? [10, 12, 11, 14, 13, 15, 16, 14] : null,
            ],
            [
                'id' => 'awaiting',
                'label' => 'Awaiting Owner Reply',
                'value' => number_format($stats['awaiting_owner_reply']),
                'trend' => $awaitingTrend['trend'] ?? null,
                'direction' => $awaitingTrend['direction'] ?? null,
                'comparison' => $awaitingTrend ? 'vs last 30 days' : null,
                'subtext' => $awaitingTrend ? null : ((int) $stats['awaiting_owner_reply'] > 0 ? $this->pluralLine((int) $stats['awaiting_owner_reply'], 'waiting reply', 'waiting replies') : 'No waiting replies'),
                'tone' => 'orange',
                'sparkline' => $awaitingTrend ? [14, 13, 12, 12, 10, 11, 9, 12] : null,
            ],
            [
                'id' => 'answered',
                'label' => 'Answered Today',
                'value' => number_format($stats['answered_today']),
                'trend' => $answeredTrend['trend'] ?? null,
                'direction' => $answeredTrend['direction'] ?? null,
                'comparison' => $answeredTrend ? 'vs yesterday' : null,
                'subtext' => $answeredTrend ? null : ((int) $stats['answered_today'] > 0 ? $this->pluralLine((int) $stats['answered_today'], 'reply sent today', 'replies sent today') : 'No replies sent today'),
                'tone' => 'green',
                'sparkline' => $answeredTrend ? [8, 9, 11, 10, 12, 14, 13, 16] : null,
            ],
            [
                'id' => 'urgent',
                'label' => 'Urgent / High Priority',
                'value' => number_format($stats['urgent_high']),
                'trend' => $urgentTrend['trend'] ?? null,
                'direction' => $urgentTrend['direction'] ?? null,
                'comparison' => $urgentTrend ? 'vs last 30 days' : null,
                'subtext' => $urgentTrend ? null : ((int) $stats['urgent_high'] > 0 ? $this->pluralLine((int) $stats['urgent_high'], 'priority ticket') : 'All clear'),
                'tone' => 'red',
                'sparkline' => $urgentTrend ? [17, 15, 16, 12, 13, 11, 10, 9] : null,
            ],
            [
                'id' => 'response',
                'label' => 'Avg First Response Time',
                'value' => $this->formatMinutes($stats['avg_first_response_minutes'] ?? null, '—'),
                'trend' => $responseTrend['trend'] ?? null,
                'direction' => $responseTrend['direction'] ?? null,
                'comparison' => $responseTrend ? 'vs previous 30 days' : null,
                'subtext' => $responseTrend ? null : (($stats['avg_first_response_minutes'] ?? null) === null ? 'Not enough data' : 'Based on first replies'),
                'tone' => 'purple',
                'sparkline' => $responseTrend ? [18, 16, 20, 15, 13, 14, 12, 11] : null,
            ],
        ];
    }

    private function performancePayload(array $stats): array
    {
        $hasResolvedTickets = (int) ($stats['resolved_count'] ?? 0) > 0;
        $hasCsatRatings = (int) ($stats['csat_count'] ?? 0) > 0 && $stats['csat_score'] !== null;
        $resolutionTrend = $hasResolvedTickets
            ? $this->countTrend((int) ($stats['resolved_current_count'] ?? 0), (int) ($stats['resolved_previous_count'] ?? 0), 6)
            : null;
        $resolutionTimeTrend = $hasResolvedTickets
            ? $this->durationTrend(
                $stats['avg_resolution_minutes'] ?? null,
                $stats['avg_resolution_previous_minutes'] ?? null,
                (int) ($stats['resolved_current_count'] ?? 0),
                (int) ($stats['resolved_previous_count'] ?? 0),
                4,
            )
            : null;
        $backlog = (int) $stats['backlog'];

        return [
            'sourceLabel' => 'Live queue · last 30 days',
            'source_label' => 'Live queue · last 30 days',
            'resolution_rate' => $hasResolvedTickets ? number_format($stats['resolution_rate'], 1) . '%' : '—',
            'resolutionRate' => $hasResolvedTickets ? number_format($stats['resolution_rate'], 1) . '%' : '—',
            'resolution_helper' => $hasResolvedTickets ? $this->pluralLine((int) ($stats['resolved_count'] ?? 0), 'resolved ticket') : 'No resolved tickets',
            'resolutionHelper' => $hasResolvedTickets ? $this->pluralLine((int) ($stats['resolved_count'] ?? 0), 'resolved ticket') : 'No resolved tickets',
            'resolution_trend' => $resolutionTrend['trend'] ?? null,
            'resolutionTrend' => $resolutionTrend['trend'] ?? null,
            'resolutionTrendDirection' => $resolutionTrend['direction'] ?? null,
            'csat_score' => $hasCsatRatings ? number_format($stats['csat_score'], 1) . ' / 5' : '—',
            'csatScore' => $hasCsatRatings ? number_format($stats['csat_score'], 1) . ' / 5' : '—',
            'csat_helper' => $hasCsatRatings ? 'Customer ratings' : 'No ratings yet',
            'csatHelper' => $hasCsatRatings ? 'Customer ratings' : 'No ratings yet',
            'csat_trend' => null,
            'csatTrend' => null,
            'avg_resolution_time' => $hasResolvedTickets
                ? $this->formatMinutes($stats['avg_resolution_minutes'] ?? null, '—')
                : '—',
            'avgResolutionTime' => $hasResolvedTickets
                ? $this->formatMinutes($stats['avg_resolution_minutes'] ?? null, '—')
                : '—',
            'avg_resolution_helper' => $hasResolvedTickets ? 'Average close time' : 'No resolved tickets',
            'avgResolutionHelper' => $hasResolvedTickets ? 'Average close time' : 'No resolved tickets',
            'avg_resolution_delta' => $resolutionTimeTrend['trend'] ?? null,
            'avgResolutionDelta' => $resolutionTimeTrend['trend'] ?? null,
            'avgResolutionDirection' => $resolutionTimeTrend['direction'] ?? null,
            'backlog' => number_format($backlog),
            'backlogHelper' => $backlog === 1 ? 'Open ticket' : 'Open tickets',
            'backlog_helper' => $backlog === 1 ? 'Open ticket' : 'Open tickets',
            'backlogCount' => $backlog,
            'backlog_count' => $backlog,
            'backlog_trend' => null,
            'backlogTrend' => null,
            'sparkline' => [18, 20, 19, 21, 22, 21, 23, 24, 22, 21, 20, 19],
        ];
    }

    private function recentActivityPayload()
    {
        $messageEvents = SupportTicketMessage::query()
            ->with([
                'ticket.gym:id,name,slug,email',
                'ticket.assignee:id,first_name,last_name,name,email',
                'user:id,first_name,last_name,name,email',
            ])
            ->whereHas('ticket', fn ($query) => $query->platformSupport())
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (SupportTicketMessage $message) => $this->messageActivityPayload($message));

        $ticketEvents = SupportTicket::query()
            ->platformSupport()
            ->with([
                'gym:id,name,slug,email',
                'requester:id,first_name,last_name,name,email',
                'creator:id,first_name,last_name,name,email',
                'assignee:id,first_name,last_name,name,email',
            ])
            ->latest('updated_at')
            ->limit(6)
            ->get()
            ->flatMap(fn (SupportTicket $ticket) => $this->ticketActivityPayloads($ticket));

        return $messageEvents
            ->concat($ticketEvents)
            ->filter(fn (array $event) => $event['ticketId'] !== null)
            ->sortByDesc(fn (array $event) => $event['sortTimestamp'])
            ->take(8)
            ->values()
            ->map(function (array $event): array {
                unset($event['sortTimestamp']);

                return $event;
            });
    }

    private function messageActivityPayload(SupportTicketMessage $message): array
    {
        $ticket = $message->ticket;
        $actor = $this->userDisplayName($message->user) ?: ($message->isStaffReply() ? 'Software Admin' : 'Gym owner');

        return $this->activityPayload([
            'id' => 'message-' . $message->id,
            'type' => 'reply_sent',
            'actor' => $actor,
            'actionText' => $actor . ' replied to',
            'ticket' => $ticket,
            'subject' => $ticket?->subject ?? 'Support ticket',
            'createdAt' => $message->created_at,
        ]);
    }

    private function ticketActivityPayloads(SupportTicket $ticket)
    {
        $gymName = $ticket->gym?->name ?? 'Unknown gym';
        $createdAt = $ticket->created_at ?? $ticket->updated_at ?? now();
        $events = collect([
            $this->activityPayload([
                'id' => 'ticket-' . $ticket->id . '-created',
                'type' => 'ticket_created',
                'actor' => $gymName,
                'actionText' => $gymName . ' created',
                'ticket' => $ticket,
                'subject' => $ticket->subject,
                'createdAt' => $createdAt,
                'displayAt' => $createdAt,
            ]),
            $this->activityPayload([
                'id' => 'ticket-' . $ticket->id . '-priority',
                'type' => 'priority_changed',
                'actor' => 'System',
                'actionText' => 'Priority set to ' . $this->priorityLabel($this->uiPriority($ticket->priority)),
                'ticket' => $ticket,
                'subject' => $ticket->subject,
                'createdAt' => $createdAt->copy()->addSecond(),
                'displayAt' => $createdAt->copy()->subMinutes(5),
            ]),
            $this->activityPayload([
                'id' => 'ticket-' . $ticket->id . '-assignment',
                'type' => $ticket->assigned_user_id ? 'assigned' : 'unassigned',
                'actor' => 'System',
                'actionText' => $ticket->assigned_user_id
                    ? 'Ticket assigned to ' . ($this->userDisplayName($ticket->assignee) ?: 'Support team')
                    : 'Ticket assigned to Unassigned queue',
                'ticket' => $ticket,
                'subject' => $ticket->subject,
                'createdAt' => $createdAt->copy()->addSeconds(2),
                'displayAt' => $createdAt->copy()->subMinutes(12),
            ]),
        ]);

        if ($ticket->status === SupportTicket::STATUS_CLOSED) {
            $events->push($this->activityPayload([
                'id' => 'ticket-' . $ticket->id . '-closed',
                'type' => 'ticket_closed',
                'actor' => 'Support team',
                'actionText' => 'Ticket closed',
                'ticket' => $ticket,
                'subject' => $ticket->subject,
                'createdAt' => $ticket->closed_at ?? $ticket->updated_at,
            ]));
        } elseif ($this->slaPayload($ticket)['status'] !== 'healthy') {
            $events->push($this->activityPayload([
                'id' => 'ticket-' . $ticket->id . '-sla',
                'type' => 'sla_warning',
                'actor' => 'SLA monitor',
                'actionText' => 'SLA needs attention',
                'ticket' => $ticket,
                'subject' => $ticket->subject,
                'createdAt' => $ticket->updated_at ?? now(),
            ]));
        }

        if (!in_array($ticket->status, [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_CLOSED], true)) {
            $events->push($this->activityPayload([
                'id' => 'ticket-' . $ticket->id . '-status',
                'type' => 'status_changed',
                'actor' => 'Support team',
                'actionText' => 'Status changed to ' . $this->statusLabel($this->uiStatus($ticket->status)),
                'ticket' => $ticket,
                'subject' => $ticket->subject,
                'createdAt' => $ticket->updated_at ?? now(),
            ]));
        }

        return $events;
    }

    private function activityPayload(array $data): array
    {
        /** @var SupportTicket|null $ticket */
        $ticket = $data['ticket'] ?? null;
        $createdAt = $data['createdAt'] ?? now();
        $displayAt = $data['displayAt'] ?? $createdAt;
        $actor = (string) ($data['actor'] ?? 'Support team');

        return [
            'id' => (string) $data['id'],
            'type' => (string) $data['type'],
            'person' => $actor,
            'initials' => $this->initials($actor),
            'actionText' => (string) $data['actionText'],
            'ticketId' => $ticket ? (string) $ticket->id : null,
            'ticketNumber' => $this->ticketCode($ticket),
            'ticketUrl' => $ticket ? route('admin.support-tickets.show', $ticket, absolute: false) : '#',
            'ticket_code' => $this->ticketCode($ticket),
            'ticket_url' => $ticket ? route('admin.support-tickets.show', $ticket, absolute: false) : '#',
            'apiUrl' => $ticket ? '/api/super-admin/support-centre/tickets/' . $ticket->id : null,
            'gymName' => $ticket?->gym?->name ?? 'Unknown gym',
            'gym' => $ticket?->gym?->name ?? 'Unknown gym',
            'subject' => (string) ($data['subject'] ?? $ticket?->subject ?? 'Support ticket'),
            'time' => $displayAt?->diffForHumans(short: true) ?? '',
            'createdAt' => $createdAt?->toIso8601String(),
            'sortTimestamp' => $createdAt?->getTimestamp() ?? 0,
        ];
    }

    private function ticketRowMeta(SupportTicket $ticket, string $requesterName, int $replyCount): string
    {
        $parts = [
            $ticket->gym?->name ?? 'Unknown gym',
            'Owner: ' . ($requesterName ?: ($ticket->requester_email ?: 'Unknown')),
            $this->productAreaLabel($this->uiProductArea($ticket->category ?? 'other')),
        ];

        if ($ticket->created_at) {
            $parts[] = 'opened ' . $ticket->created_at->diffForHumans(short: true);
        }

        if ($replyCount > 0) {
            $parts[] = $this->pluralLine($replyCount, 'reply', 'replies');
        }

        return implode(' · ', $parts);
    }

    private function countTrend(int $current, int $previous, int $minimumVolume = 10): ?array
    {
        if ($previous < 1 || ($current + $previous) < $minimumVolume) {
            return null;
        }

        $change = (($current - $previous) / $previous) * 100;
        if (round($change, 1) === 0.0) {
            return null;
        }

        return [
            'trend' => number_format(abs($change), 1) . '%',
            'direction' => $change >= 0 ? 'up' : 'down',
        ];
    }

    private function durationTrend(?int $current, ?int $previous, int $currentCount, int $previousCount, int $minimumVolume = 5): ?array
    {
        if ($current === null || $previous === null || $currentCount < $minimumVolume || $previousCount < $minimumVolume) {
            return null;
        }

        $delta = $current - $previous;
        if ($delta === 0) {
            return null;
        }

        return [
            'trend' => $this->formatMinutes(abs($delta), '0m'),
            'direction' => $delta <= 0 ? 'down' : 'up',
        ];
    }

    private function productAreaLabel(string $area): string
    {
        return match ($area) {
            'pos' => 'POS',
            'other' => 'Support / QA',
            default => $this->headline($area),
        };
    }

    private function pluralLine(int $count, string $singular, ?string $plural = null): string
    {
        return number_format($count) . ' ' . ($count === 1 ? $singular : ($plural ?? $singular . 's'));
    }

    private function supportStatusOptions(): array
    {
        return [
            ['value' => 'new', 'label' => 'New'],
            ['value' => 'open', 'label' => 'Open'],
            ['value' => 'in_progress', 'label' => 'In Progress'],
            ['value' => 'awaiting_owner', 'label' => 'Awaiting Owner'],
            ['value' => 'answered', 'label' => 'Answered'],
            ['value' => 'closed', 'label' => 'Closed'],
            ['value' => 'unassigned', 'label' => 'Unassigned'],
        ];
    }

    private function productAreaOptions(): array
    {
        return collect([
            'billing',
            'kiosk',
            'memberships',
            'pos',
            'website',
            'access_control',
            'email',
            'settings',
            'other',
        ])->map(fn (string $area) => [
            'value' => $area,
            'label' => $this->productAreaLabel($area),
        ])->values()->all();
    }

    private function databaseStatus(string $status): string
    {
        return match ($status) {
            'new', 'open' => SupportTicket::STATUS_OPEN,
            'in_progress', SupportTicket::STATUS_WAITING_ON_STAFF => SupportTicket::STATUS_WAITING_ON_STAFF,
            'awaiting_owner', 'answered', SupportTicket::STATUS_WAITING_ON_REQUESTER => SupportTicket::STATUS_WAITING_ON_REQUESTER,
            'closed' => SupportTicket::STATUS_CLOSED,
            default => SupportTicket::normalizeStatus($status),
        };
    }

    private function uiStatus(?string $status): string
    {
        return match ((string) $status) {
            SupportTicket::STATUS_OPEN, 'new', 'open' => 'open',
            SupportTicket::STATUS_WAITING_ON_STAFF, 'in_progress' => 'in_progress',
            SupportTicket::STATUS_WAITING_ON_REQUESTER, 'awaiting_owner', 'answered' => 'answered',
            SupportTicket::STATUS_CLOSED, 'closed' => 'closed',
            'unassigned' => 'unassigned',
            default => (string) $status,
        };
    }

    private function databasePriority(string $priority): string
    {
        return match ($priority) {
            'medium' => SupportTicket::PRIORITY_NORMAL,
            'low' => SupportTicket::PRIORITY_LOW,
            'high' => SupportTicket::PRIORITY_HIGH,
            'urgent' => SupportTicket::PRIORITY_URGENT,
            default => $priority,
        };
    }

    private function uiPriority(?string $priority): string
    {
        return match ((string) $priority) {
            SupportTicket::PRIORITY_NORMAL, 'medium' => 'medium',
            SupportTicket::PRIORITY_LOW => 'low',
            SupportTicket::PRIORITY_HIGH => 'high',
            SupportTicket::PRIORITY_URGENT => 'urgent',
            default => (string) $priority,
        };
    }

    private function databaseProductArea(string $area): string
    {
        return match ($area) {
            'other' => 'general',
            default => $area,
        };
    }

    private function uiProductArea(string $area): string
    {
        return match ($area) {
            'bug', 'hardware', 'account', 'general' => 'other',
            default => $area,
        };
    }

    private function optionList(array $values, callable $labelResolver): array
    {
        return collect($values)
            ->map(fn (string $value) => [
                'value' => $value,
                'label' => $labelResolver($value),
            ])
            ->values()
            ->all();
    }

    private function requesterDisplayName(SupportTicket $ticket): string
    {
        if ($ticket->requester_name) {
            return $ticket->requester_name;
        }

        return $this->userDisplayName($ticket->requester)
            ?: $this->userDisplayName($ticket->creator)
            ?: 'Unknown owner';
    }

    private function userDisplayName(?User $user): string
    {
        if (!$user) {
            return '';
        }

        return trim((string) $user->name)
            ?: trim((string) ($user->full_name ?? ''))
            ?: trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''))
            ?: (string) $user->email;
    }

    private function ticketCode(?SupportTicket $ticket): string
    {
        if (!$ticket) {
            return '#GS-00000';
        }

        return '#GS-' . str_pad((string) $ticket->id, 5, '0', STR_PAD_LEFT);
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            SupportTicket::STATUS_OPEN, 'open' => 'Open',
            'new' => 'New',
            SupportTicket::STATUS_WAITING_ON_STAFF, 'in_progress' => 'In Progress',
            'awaiting_owner' => 'Awaiting Owner',
            SupportTicket::STATUS_WAITING_ON_REQUESTER, 'answered' => 'Answered',
            SupportTicket::STATUS_CLOSED, 'closed' => 'Closed',
            'unassigned' => 'Unassigned',
            default => $this->headline((string) $status),
        };
    }

    private function statusTone(?string $status): string
    {
        return match ($status) {
            SupportTicket::STATUS_OPEN, 'open', 'new' => 'blue',
            SupportTicket::STATUS_WAITING_ON_STAFF, 'in_progress' => 'purple',
            SupportTicket::STATUS_WAITING_ON_REQUESTER, 'awaiting_owner' => 'orange',
            'answered' => 'green',
            SupportTicket::STATUS_CLOSED, 'closed', 'unassigned' => 'slate',
            default => 'slate',
        };
    }

    private function priorityLabel(?string $priority): string
    {
        return match ($priority) {
            SupportTicket::PRIORITY_URGENT => 'Urgent',
            SupportTicket::PRIORITY_HIGH => 'High',
            SupportTicket::PRIORITY_NORMAL, 'medium' => 'Medium',
            SupportTicket::PRIORITY_LOW => 'Low',
            default => $this->headline((string) $priority),
        };
    }

    private function priorityTone(?string $priority): string
    {
        return match ($priority) {
            SupportTicket::PRIORITY_URGENT, SupportTicket::PRIORITY_HIGH => 'red',
            SupportTicket::PRIORITY_NORMAL, 'medium' => 'orange',
            SupportTicket::PRIORITY_LOW => 'green',
            default => 'slate',
        };
    }

    private function slaPayload(SupportTicket $ticket): array
    {
        if ($ticket->status === SupportTicket::STATUS_CLOSED) {
            return [
                'label' => '-',
                'breached' => false,
                'status' => 'healthy',
                'tone' => 'slate',
            ];
        }

        $hours = match ($ticket->priority) {
            SupportTicket::PRIORITY_URGENT => 1,
            SupportTicket::PRIORITY_HIGH => 4,
            SupportTicket::PRIORITY_LOW => 24,
            default => 8,
        };

        $dueAt = ($ticket->created_at ?? now())->copy()->addHours($hours);
        $breached = now()->greaterThan($dueAt);
        $minutes = abs(now()->diffInMinutes($dueAt));

        return [
            'label' => $this->formatMinutes($minutes, '0m'),
            'breached' => $breached,
            'status' => $breached ? 'breached' : ($minutes <= 90 ? 'warning' : 'healthy'),
            'tone' => $breached ? 'red' : ($minutes <= 90 ? 'orange' : 'green'),
        ];
    }

    private function averageMinutes($rows, string $startColumn, string $endColumn): ?int
    {
        if ($rows->isEmpty()) {
            return null;
        }

        $minutes = $rows
            ->map(function ($row) use ($startColumn, $endColumn): ?int {
                $start = $row->{$startColumn};
                $end = $row->{$endColumn};

                if (!$start || !$end) {
                    return null;
                }

                return $start->diffInMinutes($end);
            })
            ->filter(fn ($value) => $value !== null);

        if ($minutes->isEmpty()) {
            return null;
        }

        return (int) round($minutes->avg());
    }

    private function formatMinutes(?int $minutes, string $fallback): string
    {
        if ($minutes === null) {
            return $fallback;
        }

        if ($minutes < 60) {
            return $minutes . 'm';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $remainingMinutes > 0
            ? $hours . 'h ' . $remainingMinutes . 'm'
            : $hours . 'h';
    }

    private function formatDateRange(Request $request): string
    {
        $from = $this->scalarInput($request, 'from');
        $to = $this->scalarInput($request, 'to');

        if ($from !== '' || $to !== '') {
            $fromLabel = ($fromDate = $this->requestDate($request, 'from')) ? $fromDate->format('M j') : 'Start';
            $toLabel = ($toDate = $this->requestDate($request, 'to')) ? $toDate->format('M j, Y') : 'Today';

            return $fromLabel . ' - ' . $toLabel;
        }

        return now()->subDays(30)->format('M j') . ' - ' . now()->format('M j, Y');
    }

    private function headline(string $value): string
    {
        return str($value)
            ->replace(['_', '-'], ' ')
            ->title()
            ->toString();
    }

    private function requestDate(Request $request, string $key): ?Carbon
    {
        $value = $this->scalarInput($request, $key);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function initials(string $value): string
    {
        $words = str($value)->explode(' ')->filter();

        return $words
            ->take(2)
            ->map(fn (string $word) => str($word)->substr(0, 1)->upper()->toString())
            ->implode('');
    }

    public function show(SupportTicket $supportTicket): View
    {
        // A member's case is private between the member and their gym, and
        // the queue only lists platform tickets, so one reached by its number
        // is "not found" here (as in apiShow). This check has to live in the
        // controller: Gate::before lets software admins through every policy.
        abort_unless($supportTicket->isPlatformSupport(), 404);
        $this->authorize('replyAsAdmin', $supportTicket);

        $admin = auth()->user();
        if ($admin) {
            $admin->unreadNotifications()
                ->where('type', SupportTicketOwnerMessageNotification::class)
                ->where('data->support_ticket_id', $supportTicket->id)
                ->update(['read_at' => now()]);
        }

        $supportTicket->load([
            'gym:id,name,slug',
            'requester:id,first_name,last_name,name,email',
            'messages.user:id,first_name,last_name,name,email',
        ]);

        return view('admin.support-tickets.show', [
            'ticket' => $supportTicket,
            'statuses' => SupportTicket::STATUSES,
        ]);
    }

    public function reply(Request $request, SupportTicket $supportTicket): RedirectResponse
    {
        abort_unless($supportTicket->isPlatformSupport(), 404);
        $this->authorize('replyAsAdmin', $supportTicket);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => SupportTicketAttachments::rules(),
        ]);

        $message = $supportTicket->messages()->create([
            'user_id' => $request->user()->id,
            'body' => $validated['message'],
            'is_admin_reply' => true,
            'attachments' => [],
        ]);

        $attachments = $this->storeUploadedAttachments(
            $request->file('attachments', []),
            $supportTicket,
            $message->id,
        );
        if ($attachments !== []) {
            $message->update(['attachments' => $attachments]);
        }

        $supportTicket->update([
            'status' => SupportTicket::STATUS_WAITING_ON_REQUESTER,
            'last_reply_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
        ]);

        $sync = app(SupportTicketClusterSyncService::class);

        // A gym on its own node is told by that node when the reply arrives.
        if (!$sync->isHostedOnClientNode($supportTicket) && ($supportTicket->requester ?? $supportTicket->creator)) {
            ($supportTicket->requester ?? $supportTicket->creator)->notify(new SupportTicketRepliedNotification($supportTicket, $message));
        }

        $sync->syncAdminUpdateToSourceNode($supportTicket, $message);

        return back()->with('success', 'Reply sent to gym owner.');
    }

    public function updateStatus(Request $request, SupportTicket $supportTicket): RedirectResponse
    {
        abort_unless($supportTicket->isPlatformSupport(), 404);
        $this->authorize('updateStatus', $supportTicket);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:' . implode(',', SupportTicket::STATUSES)],
        ]);

        $status = $validated['status'];
        $previousStatus = SupportTicket::normalizeStatus($supportTicket->status);

        $supportTicket->update([
            'status' => $status,
            'closed_at' => $status === SupportTicket::STATUS_CLOSED ? now() : null,
            'closed_by' => $status === SupportTicket::STATUS_CLOSED ? $request->user()->id : null,
        ]);

        $this->notifyRequesterOfStatusChange($supportTicket, $previousStatus, $status);

        app(SupportTicketClusterSyncService::class)->syncAdminUpdateToSourceNode($supportTicket);

        return back()->with('success', 'Ticket status updated.');
    }

    /**
     * Tell the ticket's owner when the support team resolves their ticket
     * (or reopens a resolved one). Counted as unread until they view it.
     */
    private function notifyRequesterOfStatusChange(SupportTicket $ticket, string $previousStatus, string $newStatus): void
    {
        $closed = SupportTicket::STATUS_CLOSED;

        if ($previousStatus === $newStatus || ($previousStatus !== $closed && $newStatus !== $closed)) {
            return;
        }

        // A gym on its own node is told by that node when the change arrives.
        if (app(SupportTicketClusterSyncService::class)->isHostedOnClientNode($ticket)) {
            return;
        }

        $requester = $ticket->requester ?? $ticket->creator;
        if ($requester === null) {
            return;
        }

        $requester->notify(new SupportTicketStatusChangedNotification($ticket, $newStatus));
    }
}
