<?php

namespace App\Services;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Builds the JSON payload for the gym-owner support tickets page
 * (/support-tickets). The blade view embeds the initial payload and the
 * React app refetches it from /support-tickets/data on every filter change.
 */
class SupportTicketsPayload
{
    public const PER_PAGE = 10;

    public const STATUS_LABELS = [
        SupportTicket::STATUS_OPEN => 'Open',
        SupportTicket::STATUS_WAITING_ON_STAFF => 'Waiting on support',
        SupportTicket::STATUS_WAITING_ON_REQUESTER => 'Waiting on you',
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

        $ticketsQuery = $this->baseQuery($user)
            ->with([
                'latestMessage.user:id,first_name,last_name,name,email',
                'requester:id,first_name,last_name,name,email',
            ])
            ->orderByDesc('updated_at');

        if ($filters['status'] !== '') {
            $ticketsQuery->where('status', $filters['status']);
        }

        if ($filters['priority'] !== '') {
            $ticketsQuery->where('priority', $filters['priority']);
        }

        if ($filters['category'] !== '') {
            $ticketsQuery->where('category', $filters['category']);
        }

        if ($filters['from'] !== '') {
            $ticketsQuery->where('created_at', '>=', CarbonImmutable::parse($filters['from'])->startOfDay());
        }

        if ($filters['to'] !== '') {
            $ticketsQuery->where('created_at', '<=', CarbonImmutable::parse($filters['to'])->endOfDay());
        }

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $ticketsQuery->where(function ($builder) use ($search): void {
                $builder->where('subject', 'like', '%' . $search . '%');

                if (is_numeric(ltrim($search, '#'))) {
                    $builder->orWhere('id', (int) ltrim($search, '#'));
                }
            });
        }

        $page = max(1, (int) ($query['page'] ?? 1));
        $tickets = $ticketsQuery->paginate(self::PER_PAGE, ['*'], 'page', $page);

        return [
            'meta' => [
                'title' => 'Support Center',
                'subtitle' => 'Raise a ticket with our support team and track the replies here.',
            ],
            'stats' => $this->stats($user),
            'filters' => $filters,
            'filter_options' => [
                'statuses' => $this->options(self::STATUS_LABELS),
                'priorities' => $this->options(self::PRIORITY_LABELS),
                'categories' => $this->options(self::CATEGORY_LABELS),
            ],
            'tickets' => array_map(
                fn (SupportTicket $ticket) => $this->ticketRow($ticket, $user),
                $tickets->items(),
            ),
            'pagination' => [
                'current_page' => $tickets->currentPage(),
                'last_page' => $tickets->lastPage(),
                'from' => $tickets->firstItem(),
                'to' => $tickets->lastItem(),
                'total' => $tickets->total(),
                'per_page' => $tickets->perPage(),
            ],
            'routes' => [
                'index' => route('support-tickets.index'),
                'data' => route('support-tickets.data'),
                'create' => route('support-tickets.create'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{search: string, status: string, priority: string, category: string, from: string, to: string}
     */
    private function filters(array $query): array
    {
        $status = SupportTicket::normalizeStatus((string) ($query['status'] ?? ''));
        $priority = (string) ($query['priority'] ?? '');
        $category = (string) ($query['category'] ?? '');

        return [
            'search' => trim((string) ($query['search'] ?? '')),
            'status' => in_array($status, SupportTicket::STATUSES, true) ? $status : '',
            'priority' => in_array($priority, SupportTicket::PRIORITIES, true) ? $priority : '',
            'category' => in_array($category, SupportTicket::CATEGORIES, true) ? $category : '',
            'from' => $this->validDate((string) ($query['from'] ?? '')),
            'to' => $this->validDate((string) ($query['to'] ?? '')),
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

    private function baseQuery(User $user)
    {
        return SupportTicket::query()->platformSupport()->forOwner($user);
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
        $waitingOnSupport = (int) $counts->get(SupportTicket::STATUS_WAITING_ON_STAFF, 0);
        $waitingOnYou = (int) $counts->get(SupportTicket::STATUS_WAITING_ON_REQUESTER, 0);
        $closed = (int) $counts->get(SupportTicket::STATUS_CLOSED, 0);
        $unresolved = $open + $waitingOnSupport + $waitingOnYou;
        $total = $unresolved + $closed;

        $now = CarbonImmutable::now();

        $resolvedThisMonth = (int) $this->baseQuery($user)
            ->where('status', SupportTicket::STATUS_CLOSED)
            ->whereBetween('closed_at', [$now->startOfMonth(), $now->endOfMonth()])
            ->count();

        $resolvedLastMonth = (int) $this->baseQuery($user)
            ->where('status', SupportTicket::STATUS_CLOSED)
            ->whereBetween('closed_at', [
                $now->subMonthNoOverflow()->startOfMonth(),
                $now->subMonthNoOverflow()->endOfMonth(),
            ])
            ->count();

        [$avgCurrent, $avgPrevious] = $this->firstResponseAverages($user, $now);

        $resolvedDelta = $resolvedThisMonth - $resolvedLastMonth;

        return [
            [
                'key' => 'open',
                'label' => 'Open tickets',
                'value' => number_format($unresolved),
                'tone' => 'blue',
                'sub' => 'of ' . number_format($total) . ' total',
            ],
            [
                'key' => 'waiting_on_support',
                'label' => 'Waiting on support',
                'value' => number_format($open + $waitingOnSupport),
                'tone' => 'purple',
                'sub' => 'our team replies next',
            ],
            [
                'key' => 'waiting_on_you',
                'label' => 'Waiting on you',
                'value' => number_format($waitingOnYou),
                'tone' => 'amber',
                'sub' => 'your reply is next',
            ],
            [
                'key' => 'resolved_this_month',
                'label' => 'Resolved this month',
                'value' => number_format($resolvedThisMonth),
                'tone' => 'green',
                'sub' => $resolvedLastMonth === 0 && $resolvedThisMonth === 0
                    ? 'none last month either'
                    : sprintf('%+d vs last month', $resolvedDelta),
                'direction' => $resolvedDelta === 0 ? null : ($resolvedDelta > 0 ? 'up' : 'down'),
            ],
            [
                'key' => 'avg_first_response',
                'label' => 'Avg. first response',
                'value' => $avgCurrent === null ? '—' : $this->formatDuration($avgCurrent),
                'tone' => 'cyan',
                'sub' => $this->responseTrend($avgCurrent, $avgPrevious),
                'direction' => $avgCurrent !== null && $avgPrevious !== null && $avgCurrent !== $avgPrevious
                    ? ($avgCurrent < $avgPrevious ? 'up' : 'down')
                    : null,
            ],
        ];
    }

    /**
     * Average seconds between a ticket being created and the first staff
     * reply, for tickets created in the last 30 days and the 30 before that.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function firstResponseAverages(User $user, CarbonImmutable $now): array
    {
        $windowStart = $now->subDays(60);

        $tickets = $this->baseQuery($user)
            ->where('created_at', '>=', $windowStart)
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
            return 'tickets from the last 30 days';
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
     * @return array<string, mixed>
     */
    private function ticketRow(SupportTicket $ticket, User $user): array
    {
        $status = SupportTicket::normalizeStatus($ticket->status);
        $latest = $ticket->latestMessage;
        $lastReplyUser = $latest?->user;

        $lastReplyName = null;
        if ($latest !== null) {
            if ($lastReplyUser !== null && $lastReplyUser->id === $user->id) {
                $lastReplyName = 'You';
            } elseif ($latest->isStaffReply()) {
                $lastReplyName = $this->displayName($lastReplyUser) ?? 'Support team';
            } else {
                $lastReplyName = $this->displayName($lastReplyUser) ?? 'You';
            }
        }

        $lastReplyAt = $latest?->created_at ?? $ticket->last_reply_at;

        return [
            'id' => $ticket->id,
            'reference' => '#' . $ticket->id,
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
                'initials' => $this->initials(
                    $lastReplyName === 'You'
                        ? ($this->displayName($lastReplyUser) ?? $this->displayName($user) ?? 'You')
                        : $lastReplyName,
                ),
                'is_staff' => (bool) $latest?->isStaffReply(),
                'time_ago' => $lastReplyAt?->diffForHumans(),
            ],
            'updated_at' => [
                'date' => $ticket->updated_at?->format('M j, Y'),
                'time' => $ticket->updated_at?->format('g:i A'),
            ],
            'can_reply' => $status !== SupportTicket::STATUS_CLOSED,
            'urls' => [
                'show' => route('support-tickets.show', $ticket),
                'reply' => route('support-tickets.reply', $ticket),
            ],
        ];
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
