<?php

namespace App\Services;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\MemberSupportCaseCreatedNotification;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Builds the JSON payload for the gym-staff member support inbox
 * (/gym/support/members). The blade view embeds the initial payload and the
 * React app refetches it from /gym/support/members/data on filter changes.
 */
class MemberSupportCasesPayload
{
    public const PER_PAGE_OPTIONS = [10, 25, 50];

    /**
     * Column presence on support_tickets, cached per request. Nodes that have
     * not run the shared-case migrations miss the requester/assignee columns.
     *
     * @var array<string, bool>
     */
    private array $columnPresence = [];

    public const STATUS_LABELS = [
        SupportTicket::STATUS_OPEN => 'Open',
        SupportTicket::STATUS_WAITING_ON_STAFF => 'Waiting on Staff',
        SupportTicket::STATUS_WAITING_ON_REQUESTER => 'Waiting on Member',
        SupportTicket::STATUS_CLOSED => 'Resolved',
    ];

    public const PRIORITY_LABELS = [
        SupportTicket::PRIORITY_LOW => 'Low',
        SupportTicket::PRIORITY_NORMAL => 'Normal',
        SupportTicket::PRIORITY_HIGH => 'High',
        SupportTicket::PRIORITY_URGENT => 'Urgent',
    ];

    public const CATEGORY_LABELS = [
        'billing' => 'Billing',
        'bug' => 'Bug',
        'hardware' => 'Hardware',
        'account' => 'Account',
        'general' => 'General',
    ];

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function build(User $user, array $query = []): array
    {
        $filters = $this->filters($query);
        $unreadIds = $this->unreadTicketIds($user);

        $casesQuery = $this->baseQuery($user)
            ->with([
                'requester:id,first_name,last_name,name,email,member_number',
                'latestMessage.user:id,first_name,last_name,name,email',
                'assignee:id,first_name,last_name,name,email',
            ])
            ->orderByDesc('created_at');

        $this->applyFilters($casesQuery, $filters, $unreadIds);

        $page = max(1, (int) ($query['page'] ?? 1));
        $cases = $casesQuery->paginate($filters['per_page'], ['*'], 'page', $page);

        return [
            'meta' => [
                'title' => 'Member Support',
                'subtitle' => 'Manage member questions, reply to messages, and track unresolved conversations.',
            ],
            'stats' => $this->stats($user),
            'filters' => $filters,
            'filter_options' => [
                'statuses' => $this->options(self::STATUS_LABELS),
                'priorities' => $this->options(self::PRIORITY_LABELS),
                'categories' => $this->options(self::CATEGORY_LABELS),
                'staff' => $this->staffOptions($user),
                'per_page' => self::PER_PAGE_OPTIONS,
            ],
            'cases' => array_map(
                fn (SupportTicket $ticket) => $this->caseRow($ticket, $user, $unreadIds),
                $cases->items(),
            ),
            'pagination' => [
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'from' => $cases->firstItem(),
                'to' => $cases->lastItem(),
                'total' => $cases->total(),
                'per_page' => $cases->perPage(),
            ],
            'routes' => [
                'index' => route('gym.support.members.index'),
                'data' => route('gym.support.members.data'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    private function baseQuery(User $user): Builder
    {
        return SupportTicket::query()
            ->memberSupport()
            ->where('gym_id', $user->gym_id);
    }

    /**
     * @param array<string, mixed> $filters
     * @param Collection<int, int> $unreadIds
     */
    private function applyFilters(Builder $query, array $filters, Collection $unreadIds): void
    {
        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if ($filters['priority'] !== '') {
            $query->where('priority', $filters['priority']);
        }

        if ($filters['category'] !== '') {
            $query->where('category', $filters['category']);
        }

        if ($this->hasColumn('assigned_user_id')) {
            if ($filters['staff'] === 'unassigned') {
                $query->whereNull('assigned_user_id');
            } elseif ($filters['staff'] !== '') {
                $query->where('assigned_user_id', (int) $filters['staff']);
            }
        }

        if ($filters['from'] !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'])->startOfDay());
        }

        if ($filters['to'] !== '') {
            $query->where('created_at', '<=', CarbonImmutable::parse($filters['to'])->endOfDay());
        }

        if ($filters['unread'] === '1') {
            $query->whereIn('id', $unreadIds);
        }

        if ($filters['needs_reply'] === '1') {
            $query->whereIn('status', [
                SupportTicket::STATUS_OPEN,
                SupportTicket::STATUS_WAITING_ON_STAFF,
            ]);
        }

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('subject', 'like', '%' . $search . '%');

                if ($this->hasColumn('requester_name')) {
                    $builder->orWhere('requester_name', 'like', '%' . $search . '%')
                        ->orWhere('requester_email', 'like', '%' . $search . '%')
                        ->orWhere('requester_phone', 'like', '%' . $search . '%');
                }

                if ($this->hasColumn('requester_user_id')) {
                    $builder->orWhereHas('requester', function (Builder $requesterQuery) use ($search): void {
                        $requesterQuery
                            ->where('email', 'like', '%' . $search . '%')
                            ->orWhere('member_number', 'like', '%' . $search . '%')
                            ->orWhere('first_name', 'like', '%' . $search . '%')
                            ->orWhere('last_name', 'like', '%' . $search . '%')
                            ->orWhere('name', 'like', '%' . $search . '%');
                    });
                }

                $id = preg_replace('/^ms-?/i', '', ltrim($search, '#'));
                if (is_numeric($id)) {
                    $builder->orWhere('id', (int) $id);
                }
            });
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function filters(array $query): array
    {
        $status = SupportTicket::normalizeStatus((string) ($query['status'] ?? ''));
        $priority = (string) ($query['priority'] ?? '');
        $category = (string) ($query['category'] ?? '');
        $staff = (string) ($query['staff'] ?? '');
        $perPage = (int) ($query['per_page'] ?? self::PER_PAGE_OPTIONS[0]);

        return [
            'search' => trim((string) ($query['search'] ?? '')),
            'status' => in_array($status, SupportTicket::STATUSES, true) ? $status : '',
            'priority' => in_array($priority, SupportTicket::PRIORITIES, true) ? $priority : '',
            'category' => array_key_exists($category, self::CATEGORY_LABELS) ? $category : '',
            'staff' => $staff === 'unassigned' || ctype_digit($staff) ? $staff : '',
            'from' => $this->validDate((string) ($query['from'] ?? '')),
            'to' => $this->validDate((string) ($query['to'] ?? '')),
            'unread' => ($query['unread'] ?? '') === '1' ? '1' : '',
            'needs_reply' => ($query['needs_reply'] ?? '') === '1' ? '1' : '',
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_OPTIONS[0],
        ];
    }

    private function validDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array<string, string> $labels
     * @return list<array{value: string, label: string}>
     */
    private function options(array $labels): array
    {
        return collect($labels)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * Staff who currently have member cases assigned, plus an unassigned bucket.
     *
     * @return list<array{value: string, label: string}>
     */
    private function staffOptions(User $user): array
    {
        if (!$this->hasColumn('assigned_user_id')) {
            return [['value' => 'unassigned', 'label' => 'Unassigned']];
        }

        $assigneeIds = $this->baseQuery($user)
            ->whereNotNull('assigned_user_id')
            ->distinct()
            ->pluck('assigned_user_id');

        $options = User::query()
            ->withTrashed()
            ->whereIn('id', $assigneeIds)
            ->get(['id', 'first_name', 'last_name', 'name', 'email'])
            ->map(fn (User $staff) => [
                'value' => (string) $staff->id,
                'label' => $this->displayName($staff) ?? 'Staff #' . $staff->id,
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        $options[] = ['value' => 'unassigned', 'label' => 'Unassigned'];

        return $options;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stats(User $user): array
    {
        $counts = $this->baseQuery($user)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $open = (int) $counts->get(SupportTicket::STATUS_OPEN, 0);
        $waitingOnStaff = (int) $counts->get(SupportTicket::STATUS_WAITING_ON_STAFF, 0);
        $waitingOnMember = (int) $counts->get(SupportTicket::STATUS_WAITING_ON_REQUESTER, 0);
        $openCases = $open + $waitingOnStaff + $waitingOnMember;

        $now = CarbonImmutable::now();

        $openedSinceYesterday = (int) $this->baseQuery($user)
            ->where('created_at', '>=', $now->subDay()->startOfDay())
            ->count();

        $oldestWaiting = $this->baseQuery($user)
            ->whereIn('status', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_WAITING_ON_STAFF])
            ->min('updated_at');

        $resolvedThisWeek = (int) $this->baseQuery($user)
            ->where('status', SupportTicket::STATUS_CLOSED)
            ->whereBetween('closed_at', [$now->startOfWeek(), $now->endOfWeek()])
            ->count();

        $resolvedLastWeek = (int) $this->baseQuery($user)
            ->where('status', SupportTicket::STATUS_CLOSED)
            ->whereBetween('closed_at', [
                $now->subWeek()->startOfWeek(),
                $now->subWeek()->endOfWeek(),
            ])
            ->count();

        $resolvedDelta = $resolvedThisWeek - $resolvedLastWeek;

        [$avgCurrent, $avgPrevious] = $this->firstResponseAverages($user, $now);

        return [
            [
                'key' => 'open_cases',
                'label' => 'Open Cases',
                'value' => number_format($openCases),
                'tone' => 'blue',
                'sub' => $openedSinceYesterday === 0
                    ? 'none opened since yesterday'
                    : number_format($openedSinceYesterday) . ' opened since yesterday',
                'direction' => $openedSinceYesterday > 0 ? 'up' : null,
            ],
            [
                'key' => 'waiting_on_staff',
                'label' => 'Waiting on Staff',
                'value' => number_format($open + $waitingOnStaff),
                'tone' => 'amber',
                'sub' => $oldestWaiting === null
                    ? 'no member is waiting on a reply'
                    : 'oldest has waited ' . $this->formatDuration(
                        max(0, CarbonImmutable::parse($oldestWaiting)->diffInSeconds($now)),
                    ),
            ],
            [
                'key' => 'waiting_on_member',
                'label' => 'Waiting on Member',
                'value' => number_format($waitingOnMember),
                'tone' => 'purple',
                'sub' => 'the member replies next',
            ],
            [
                'key' => 'resolved_this_week',
                'label' => 'Resolved This Week',
                'value' => number_format($resolvedThisWeek),
                'tone' => 'green',
                'sub' => $resolvedThisWeek === 0 && $resolvedLastWeek === 0
                    ? 'none last week either'
                    : sprintf('%+d vs last week', $resolvedDelta),
                'direction' => $resolvedDelta === 0 ? null : ($resolvedDelta > 0 ? 'up' : 'down'),
            ],
            [
                'key' => 'avg_response_time',
                'label' => 'Avg Response Time',
                'value' => $avgCurrent === null ? '—' : $this->formatDuration($avgCurrent),
                'tone' => 'teal',
                'sub' => $this->responseTrend($avgCurrent, $avgPrevious),
                'direction' => $avgCurrent !== null && $avgPrevious !== null && $avgCurrent !== $avgPrevious
                    ? ($avgCurrent < $avgPrevious ? 'up' : 'down')
                    : null,
            ],
        ];
    }

    /**
     * Average seconds between a case being opened and the first staff reply,
     * for cases opened in the last 30 days and the 30 days before that.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function firstResponseAverages(User $user, CarbonImmutable $now): array
    {
        $tickets = $this->baseQuery($user)
            ->where('created_at', '>=', $now->subDays(60))
            ->get(['id', 'created_at']);

        if ($tickets->isEmpty()) {
            return [null, null];
        }

        $firstReplies = SupportTicketMessage::query()
            ->staffReplies()
            ->whereIn('support_ticket_id', $tickets->pluck('id'))
            ->selectRaw('support_ticket_id, min(created_at) as first_reply_at')
            ->groupBy('support_ticket_id')
            ->pluck('first_reply_at', 'support_ticket_id');

        $current = [];
        $previous = [];
        $splitAt = $now->subDays(30);

        foreach ($tickets as $ticket) {
            $firstReply = $firstReplies->get($ticket->id);
            if ($firstReply === null || $ticket->created_at === null) {
                continue;
            }

            $seconds = max(0, $ticket->created_at->diffInSeconds(CarbonImmutable::parse($firstReply)));

            if ($ticket->created_at->greaterThanOrEqualTo($splitAt)) {
                $current[] = $seconds;
            } else {
                $previous[] = $seconds;
            }
        }

        return [
            $current === [] ? null : (int) round(array_sum($current) / count($current)),
            $previous === [] ? null : (int) round(array_sum($previous) / count($previous)),
        ];
    }

    private function responseTrend(?int $current, ?int $previous): string
    {
        if ($current === null) {
            return 'no staff replies yet';
        }

        if ($previous === null || $previous === 0) {
            return 'cases from the last 30 days';
        }

        $change = (int) round((($previous - $current) / $previous) * 100);

        if ($change === 0) {
            return 'same as the previous 30 days';
        }

        return abs($change) . '% ' . ($change > 0 ? 'faster' : 'slower') . ' than the 30 days before';
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return $minutes . 'm';
        }

        $hours = intdiv($minutes, 60);
        $minutes %= 60;

        if ($hours < 48) {
            return $hours . 'h' . ($minutes > 0 ? ' ' . $minutes . 'm' : '');
        }

        return intdiv($hours, 24) . 'd ' . ($hours % 24) . 'h';
    }

    /**
     * @param Collection<int, int> $unreadIds
     * @return array<string, mixed>
     */
    private function caseRow(SupportTicket $ticket, User $user, Collection $unreadIds): array
    {
        $status = SupportTicket::normalizeStatus($ticket->status);
        $latest = $ticket->latestMessage;
        $lastReplyUser = $latest?->user;

        $memberName = $this->displayName($ticket->requester)
            ?? (filled($ticket->requester_name) ? trim((string) $ticket->requester_name) : null)
            ?? (filled($ticket->requester_email) ? trim((string) $ticket->requester_email) : null)
            ?? 'Website enquiry';

        $lastReplyName = null;
        if ($latest !== null) {
            if ($lastReplyUser !== null && $lastReplyUser->id === $user->id) {
                $lastReplyName = 'You';
            } elseif ($latest->isStaffReply()) {
                $lastReplyName = $this->displayName($lastReplyUser) ?? 'Gym staff';
            } else {
                $lastReplyName = $this->displayName($lastReplyUser) ?? $memberName;
            }
        }

        $lastReplyAt = $latest?->created_at ?? $ticket->last_reply_at;

        return [
            'id' => $ticket->id,
            'reference' => 'MS-' . $ticket->id,
            'member' => [
                'name' => $memberName,
                'initials' => $this->initials($memberName),
                'member_number' => $ticket->requester?->member_number,
                'email' => $ticket->requester?->email ?? $ticket->requester_email,
            ],
            'subject' => $ticket->subject,
            'preview' => $latest !== null
                ? Str::limit(trim(preg_replace('/\s+/', ' ', (string) $latest->body) ?? ''), 90)
                : null,
            'category' => [
                'value' => (string) ($ticket->category ?? 'general'),
                'label' => self::CATEGORY_LABELS[$ticket->category] ?? ucfirst((string) $ticket->category),
            ],
            'priority' => [
                'value' => (string) $ticket->priority,
                'label' => self::PRIORITY_LABELS[$ticket->priority] ?? ucfirst((string) $ticket->priority),
            ],
            'status' => [
                'value' => $status,
                'label' => self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status)),
            ],
            'last_reply' => $lastReplyName === null ? null : [
                'name' => $lastReplyName,
                'is_staff' => (bool) $latest?->isStaffReply(),
                'time_ago' => $lastReplyAt?->diffForHumans(),
            ],
            'assignee' => $ticket->assignee === null ? null : [
                'name' => $this->displayName($ticket->assignee) ?? 'Staff #' . $ticket->assignee->id,
                'initials' => $this->initials($this->displayName($ticket->assignee) ?? '?'),
            ],
            'updated' => [
                'time_ago' => $ticket->updated_at?->diffForHumans(),
                'full' => $ticket->updated_at?->format('M j, Y g:i A'),
            ],
            'unread' => $unreadIds->contains($ticket->id),
            'can_reply' => $status !== SupportTicket::STATUS_CLOSED,
            'is_closed' => $status === SupportTicket::STATUS_CLOSED,
            'urls' => [
                'show' => route('gym.support.members.show', $ticket),
                'reply' => route('gym.support.members.reply', $ticket),
                'close' => route('gym.support.members.close', $ticket),
                'reopen' => route('gym.support.members.reopen', $ticket),
            ],
        ];
    }

    /**
     * @return Collection<int, int>
     */
    public function unreadTicketIds(User $user): Collection
    {
        return $user->unreadNotifications()
            ->whereIn('type', [
                MemberSupportCaseCreatedNotification::class,
                MemberSupportCaseRepliedNotification::class,
                MemberSupportCaseStatusChangedNotification::class,
            ])
            ->get()
            ->pluck('data.support_ticket_id')
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    private function hasColumn(string $column): bool
    {
        return $this->columnPresence[$column]
            ??= Schema::hasColumn('support_tickets', $column);
    }

    private function displayName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $first = trim((string) ($user->first_name ?? ''));
        $last = trim((string) ($user->last_name ?? ''));

        if ($first !== '' || $last !== '') {
            return trim($first . ' ' . $last);
        }

        $name = trim((string) ($user->name ?? ''));

        return $name !== '' ? $name : ($user->email ?? null);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= Str::upper(Str::substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : '?';
    }
}
