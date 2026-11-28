<?php

namespace App\Services;

use App\Models\Enquiry;
use App\Models\EnquiryMessage;
use App\Models\User;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Builds everything the admin Enquiries page renders.
 *
 * index() hands this to the Blade island and data() returns the identical
 * array as JSON, which is the house pattern for React pages in this codebase
 * (see NodeLaunchesPayload and SupportTicketsPayload).
 */
class EnquiriesPayload
{
    public const DEFAULT_PER_PAGE = 15;

    public const PER_PAGE_OPTIONS = [15, 25, 50, 100];

    public const EXPORT_LIMIT = 5000;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(array $query): array
    {
        $filters = $this->normaliseFilters($query);

        $paginator = $this->filteredQuery($filters)
            ->with(['assignee:id,first_name,last_name,name,email', 'latestMessage'])
            ->withCount(['messages as replies_count' => fn (Builder $builder) => $builder->where('is_staff_reply', true)])
            ->orderByRaw("CASE status WHEN 'new' THEN 0 WHEN 'open' THEN 1 WHEN 'answered' THEN 2 ELSE 3 END")
            ->orderByDesc('created_at')
            ->paginate($filters['perPage'], ['*'], 'page', $filters['page']);

        return [
            'meta' => [
                'title' => 'Enquiries',
                'subtitle' => 'Everything sent through the contact form and the registration waitlist on gyms.software.',
                'generatedAt' => now()->toIso8601String(),
                'timezone' => config('app.timezone', 'UTC'),
            ],
            'stats' => $this->stats(),
            'filters' => $filters,
            'options' => $this->options(),
            'enquiries' => collect($paginator->items())
                ->map(fn (Enquiry $enquiry) => $this->row($enquiry))
                ->values()
                ->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
            'urls' => [
                'index' => route('admin.enquiries.index', absolute: false),
                'data' => route('admin.enquiries.data', absolute: false),
                'export' => route('admin.enquiries.export', absolute: false),
                'detail' => route('admin.enquiries.show', ['enquiry' => 0], absolute: false),
                'reply' => route('admin.enquiries.reply', ['enquiry' => 0], absolute: false),
                'update' => route('admin.enquiries.update', ['enquiry' => 0], absolute: false),
                'bulk' => route('admin.enquiries.bulk', absolute: false),
                'contactPage' => route('contact', absolute: false),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * The thread behind one row.
     *
     * @return array<string, mixed>
     */
    public function detail(Enquiry $enquiry): array
    {
        $enquiry->loadMissing([
            'assignee:id,first_name,last_name,name,email',
            'messages.user:id,first_name,last_name,name,email',
        ]);
        $enquiry->loadCount(['messages as replies_count' => fn (Builder $builder) => $builder->where('is_staff_reply', true)]);

        $messages = $enquiry->messages;

        return [
            'enquiry' => $this->row($enquiry),
            'conversation' => $messages
                ->reject(fn (EnquiryMessage $message) => $message->isInternalNote())
                ->map(fn (EnquiryMessage $message) => $this->message($message))
                ->values()
                ->all(),
            'internalNotes' => $messages
                ->filter(fn (EnquiryMessage $message) => $message->isInternalNote())
                ->map(fn (EnquiryMessage $message) => $this->message($message))
                ->values()
                ->all(),
            'details' => $this->details($enquiry),
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, array<int, string>>
     */
    public function exportRows(array $query): array
    {
        $filters = $this->normaliseFilters($query);

        $rows = [[
            'Reference', 'Received', 'Name', 'Email', 'Phone', 'Gym / company',
            'Topic', 'Status', 'Priority', 'Assigned to', 'Replies', 'Marketing opt-in', 'Message',
        ]];

        $this->filteredQuery($filters)
            ->with(['assignee:id,first_name,last_name,name,email', 'messages'])
            ->orderByDesc('created_at')
            ->limit(self::EXPORT_LIMIT)
            ->get()
            ->each(function (Enquiry $enquiry) use (&$rows): void {
                $opening = $enquiry->messages
                    ->first(fn (EnquiryMessage $message) => ! $message->isStaffReply() && ! $message->isInternalNote());

                // Anyone can type into the public contact form, so every cell
                // goes through CsvCell before it can reach a spreadsheet.
                $rows[] = CsvCell::row([
                    $enquiry->reference(),
                    optional($enquiry->created_at)->format('Y-m-d H:i') ?? '',
                    (string) $enquiry->full_name,
                    (string) $enquiry->email,
                    (string) $enquiry->phone,
                    (string) $enquiry->gym_name,
                    Enquiry::topicLabel($enquiry->topic),
                    Enquiry::statusLabel($enquiry->status),
                    Enquiry::priorityLabel($enquiry->priority),
                    $this->userName($enquiry->assignee) ?: 'Unassigned',
                    (string) $enquiry->messages->filter(fn (EnquiryMessage $m) => $m->isStaffReply())->count(),
                    $enquiry->marketing_consent ? 'Yes' : 'No',
                    Str::of((string) ($opening->body ?? ''))->replaceMatches('/\s+/u', ' ')->trim()->toString(),
                ]);
            });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = Enquiry::query();

        if ($filters['status'] !== '') {
            if ($filters['status'] === 'unassigned') {
                $query->whereNull('assigned_user_id')->where('status', '!=', Enquiry::STATUS_CLOSED);
            } else {
                $query->where('status', $filters['status']);
            }
        }

        if ($filters['topic'] !== '') {
            $query->where('topic', $filters['topic']);
        }

        if ($filters['priority'] !== '') {
            $query->where('priority', $filters['priority']);
        }

        if ($filters['assignee'] !== '') {
            if ($filters['assignee'] === 'unassigned') {
                $query->whereNull('assigned_user_id');
            } elseif (is_numeric($filters['assignee'])) {
                $query->where('assigned_user_id', (int) $filters['assignee']);
            }
        }

        if ($from = $this->parseDate($filters['from'])) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to = $this->parseDate($filters['to'])) {
            $query->whereDate('created_at', '<=', $to);
        }

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $numeric = (string) preg_replace('/\D+/', '', $search);

            $query->where(function (Builder $builder) use ($search, $numeric): void {
                $builder->where('full_name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%')
                    ->orWhere('gym_name', 'like', '%' . $search . '%')
                    ->orWhere('phone', 'like', '%' . $search . '%')
                    ->orWhere('subject', 'like', '%' . $search . '%')
                    ->orWhereHas('messages', fn (Builder $messages) => $messages->where('body', 'like', '%' . $search . '%'));

                if ($numeric !== '') {
                    $builder->orWhere('id', (int) $numeric);
                }
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function normaliseFilters(array $query): array
    {
        // Every filter is one plain value. ?search[]=x arrives as an array and
        // used to hit a string cast and answer with a 500.
        $query = array_filter($query, static fn (mixed $value): bool => $value === null || is_scalar($value));

        $status = (string) ($query['status'] ?? '');
        if ($status !== 'unassigned' && ! in_array($status, Enquiry::STATUSES, true)) {
            $status = '';
        }

        $topic = (string) ($query['topic'] ?? '');
        if (! in_array($topic, Enquiry::QUEUE_TOPICS, true)) {
            $topic = '';
        }

        $priority = (string) ($query['priority'] ?? '');
        if (! in_array($priority, Enquiry::PRIORITIES, true)) {
            $priority = '';
        }

        $perPage = (int) ($query['per_page'] ?? $query['perPage'] ?? self::DEFAULT_PER_PAGE);
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        return [
            'search' => trim((string) ($query['search'] ?? '')),
            'status' => $status,
            'topic' => $topic,
            'priority' => $priority,
            'assignee' => trim((string) ($query['assignee'] ?? '')),
            'from' => trim((string) ($query['from'] ?? '')),
            'to' => trim((string) ($query['to'] ?? '')),
            'page' => max(1, (int) ($query['page'] ?? 1)),
            'perPage' => $perPage,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $now = now();
        $total = Enquiry::query()->count();
        $new = Enquiry::query()->where('status', Enquiry::STATUS_NEW)->count();
        $open = Enquiry::query()->where('status', Enquiry::STATUS_OPEN)->count();
        $answered = Enquiry::query()->where('status', Enquiry::STATUS_ANSWERED)->count();
        $closed = Enquiry::query()->where('status', Enquiry::STATUS_CLOSED)->count();
        $thisWeek = Enquiry::query()->where('created_at', '>=', $now->copy()->subDays(7))->count();
        $previousWeek = Enquiry::query()
            ->where('created_at', '>=', $now->copy()->subDays(14))
            ->where('created_at', '<', $now->copy()->subDays(7))
            ->count();

        $oldestWaiting = Enquiry::query()
            ->whereIn('status', [Enquiry::STATUS_NEW, Enquiry::STATUS_OPEN])
            ->orderBy('created_at')
            ->value('created_at');

        if ($oldestWaiting !== null && ! $oldestWaiting instanceof Carbon) {
            $oldestWaiting = Carbon::parse($oldestWaiting);
        }

        $awaiting = Enquiry::query()->awaitingReply()->count();

        return [
            [
                'key' => 'awaiting',
                'label' => 'Waiting on us',
                'value' => number_format($awaiting),
                'tone' => 'blue',
                'sub' => $awaiting === 0
                    ? 'Queue is clear'
                    : $this->plural($awaiting, 'enquiry', 'enquiries') . ' with nobody answering yet',
            ],
            [
                'key' => 'new',
                'label' => 'Not looked at yet',
                'value' => number_format($new),
                'tone' => 'cyan',
                'sub' => $new === 0 ? 'All opened' : 'Never been opened',
            ],
            [
                'key' => 'open',
                'label' => 'In progress',
                'value' => number_format($open),
                'tone' => 'orange',
                'sub' => $open === 0 ? 'Nothing in progress' : 'Picked up, not answered yet',
            ],
            [
                'key' => 'answered',
                'label' => 'Answered',
                'value' => number_format($answered),
                'tone' => 'green',
                'sub' => $answered === 0 ? 'No replies sent yet' : 'Replied to, waiting on them',
            ],
            [
                'key' => 'oldest',
                'label' => 'Longest wait',
                'value' => $oldestWaiting instanceof Carbon ? $this->shortAge($oldestWaiting) : '-',
                'tone' => 'red',
                'sub' => $oldestWaiting instanceof Carbon ? 'Oldest enquiry still open' : 'Nothing outstanding',
            ],
            [
                'key' => 'week',
                'label' => 'Last 7 days',
                'value' => number_format($thisWeek),
                'tone' => 'purple',
                'sub' => $previousWeek === 0
                    ? 'No comparison yet'
                    : $this->plural($previousWeek, 'in the 7 days before', 'in the 7 days before'),
            ],
            [
                'key' => 'total',
                'label' => 'All time',
                'value' => number_format($total),
                'tone' => 'slate',
                'sub' => $closed === 0 ? 'None closed yet' : number_format($closed) . ' closed',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        $assignees = User::query()
            ->withoutGlobalScope('gym')
            ->where('role', 'software_admin')
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'first_name', 'last_name', 'name', 'email']);

        return [
            'statuses' => array_merge(
                array_map(fn (string $status) => [
                    'value' => $status,
                    'label' => Enquiry::statusLabel($status),
                ], Enquiry::STATUSES),
                [['value' => 'unassigned', 'label' => 'Unassigned']],
            ),
            'topics' => array_map(fn (string $topic) => [
                'value' => $topic,
                'label' => Enquiry::topicLabel($topic),
            ], Enquiry::QUEUE_TOPICS),
            'priorities' => array_map(fn (string $priority) => [
                'value' => $priority,
                'label' => Enquiry::priorityLabel($priority),
            ], Enquiry::PRIORITIES),
            'assignees' => $assignees
                ->map(fn (User $user) => [
                    'value' => (string) $user->id,
                    'label' => $this->userName($user),
                ])
                ->prepend(['value' => 'unassigned', 'label' => 'Unassigned'])
                ->values()
                ->all(),
            'perPage' => self::PER_PAGE_OPTIONS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Enquiry $enquiry): array
    {
        $assigneeName = $this->userName($enquiry->assignee);

        // Internal notes are staff-only, so they must never become the preview
        // line. The list eager-loads latestMessage (which already excludes
        // them); the detail view loads the whole thread, so filter there too.
        $preview = (string) ($enquiry->relationLoaded('latestMessage')
            ? ($enquiry->latestMessage?->body ?? '')
            : ($enquiry->relationLoaded('messages')
                ? ($enquiry->messages->last(fn (EnquiryMessage $message) => ! $message->isInternalNote())?->body ?? '')
                : ''));

        return [
            'id' => (string) $enquiry->id,
            'reference' => $enquiry->reference(),
            'name' => (string) $enquiry->full_name,
            'initials' => $this->initials((string) $enquiry->full_name),
            'email' => (string) $enquiry->email,
            'phone' => (string) $enquiry->phone,
            'gymName' => (string) $enquiry->gym_name,
            'subject' => (string) $enquiry->subject,
            'preview' => Str::of($preview)->replaceMatches('/\s+/u', ' ')->trim()->limit(140)->toString(),
            'topic' => [
                'value' => (string) $enquiry->topic,
                'label' => Enquiry::topicLabel($enquiry->topic),
            ],
            'status' => [
                'value' => (string) $enquiry->status,
                'label' => Enquiry::statusLabel($enquiry->status),
                'tone' => Enquiry::statusTone($enquiry->status),
            ],
            'priority' => [
                'value' => (string) $enquiry->priority,
                'label' => Enquiry::priorityLabel($enquiry->priority),
                'tone' => Enquiry::priorityTone($enquiry->priority),
            ],
            'assignee' => [
                'id' => $enquiry->assigned_user_id ? (string) $enquiry->assigned_user_id : '',
                'name' => $assigneeName !== '' ? $assigneeName : 'Unassigned',
                'initials' => $assigneeName !== '' ? $this->initials($assigneeName) : '',
                'assigned' => $enquiry->assigned_user_id !== null,
            ],
            'repliesCount' => (int) ($enquiry->replies_count ?? 0),
            'awaitingReply' => $enquiry->isAwaitingReply(),
            'marketingConsent' => (bool) $enquiry->marketing_consent,
            'locale' => (string) $enquiry->locale,
            'createdAt' => optional($enquiry->created_at)->toIso8601String(),
            'createdAbsolute' => optional($enquiry->created_at)->format('j M Y, H:i') ?? '',
            'createdRelative' => $enquiry->created_at ? $this->shortAge($enquiry->created_at) . ' ago' : '',
            'lastReplyAt' => optional($enquiry->last_reply_at)->toIso8601String(),
            'lastReplyRelative' => $enquiry->last_reply_at ? $this->shortAge($enquiry->last_reply_at) . ' ago' : 'No reply yet',
            'closedAt' => optional($enquiry->closed_at)->toIso8601String(),
            'isClosed' => $enquiry->isClosed(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function message(EnquiryMessage $message): array
    {
        $author = $this->userName($message->user);

        return [
            'id' => (string) $message->id,
            'body' => (string) $message->body,
            'isStaffReply' => $message->isStaffReply(),
            'isInternalNote' => $message->isInternalNote(),
            'authorName' => $author !== '' ? $author : ($message->isStaffReply() ? 'Gyms Software' : 'Sender'),
            'authorInitials' => $this->initials($author !== '' ? $author : 'GS'),
            'createdAt' => optional($message->created_at)->toIso8601String(),
            'createdAbsolute' => optional($message->created_at)->format('j M Y, H:i') ?? '',
            'createdRelative' => $message->created_at ? $this->shortAge($message->created_at) . ' ago' : '',
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function details(Enquiry $enquiry): array
    {
        $rows = [
            ['label' => 'Email', 'value' => (string) $enquiry->email],
            ['label' => 'Subject', 'value' => Enquiry::topicLabel($enquiry->topic)],
            ['label' => 'Received', 'value' => optional($enquiry->created_at)->format('j M Y, H:i') ?? ''],
        ];

        // The contact form stopped collecting these, so only older rows have
        // them. Showing an empty row on every new enquiry would just be noise.
        if (((string) $enquiry->phone) !== '') {
            $rows[] = ['label' => 'Phone', 'value' => (string) $enquiry->phone];
        }

        if (((string) $enquiry->gym_name) !== '') {
            $rows[] = ['label' => 'Gym / company', 'value' => (string) $enquiry->gym_name];
        }

        if ($enquiry->locale) {
            $rows[] = ['label' => 'Page language', 'value' => strtoupper((string) $enquiry->locale)];
        }

        if ($enquiry->source_url) {
            $rows[] = ['label' => 'Sent from', 'value' => (string) $enquiry->source_url];
        }

        if ($enquiry->ip_address) {
            $rows[] = ['label' => 'IP address', 'value' => (string) $enquiry->ip_address];
        }

        return $rows;
    }

    private function userName(?User $user): string
    {
        if (! $user) {
            return '';
        }

        return trim((string) $user->name)
            ?: trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''))
            ?: (string) $user->email;
    }

    private function initials(string $value): string
    {
        return Str::of($value)
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $word) => Str::upper(Str::substr($word, 0, 1)))
            ->implode('');
    }

    private function parseDate(string $value): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * "3d", "6h", "12m" - short enough for a table cell.
     */
    private function shortAge(Carbon $moment): string
    {
        $minutes = (int) round($moment->diffInMinutes(now(), true));

        if ($minutes < 1) {
            return 'moments';
        }

        if ($minutes < 60) {
            return $minutes . 'm';
        }

        if ($minutes < 60 * 24) {
            return intdiv($minutes, 60) . 'h';
        }

        return intdiv($minutes, 60 * 24) . 'd';
    }

    private function plural(int $count, string $singular, ?string $plural = null): string
    {
        return number_format($count) . ' ' . ($count === 1 ? $singular : ($plural ?? $singular . 's'));
    }
}
