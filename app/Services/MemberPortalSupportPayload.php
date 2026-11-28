<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use App\Support\Settings\GymGeneralOptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the JSON payloads for the React member portal support pages
 * (/member/support, /member/support/create, /member/support/{ticket}).
 * Values map 1:1 onto the same support_tickets rows the gym-staff inbox
 * at /gym/support/members reads, so both sides always agree.
 */
class MemberPortalSupportPayload
{
    public const PER_PAGE = 12;

    /** Priorities a member can pick when opening a case. */
    public const SELECTABLE_PRIORITIES = [
        SupportTicket::PRIORITY_LOW,
        SupportTicket::PRIORITY_NORMAL,
        SupportTicket::PRIORITY_HIGH,
    ];

    private const STATUS_TONES = [
        SupportTicket::STATUS_OPEN => 'amber',
        SupportTicket::STATUS_WAITING_ON_STAFF => 'amber',
        SupportTicket::STATUS_WAITING_ON_REQUESTER => 'blue',
        SupportTicket::STATUS_CLOSED => 'muted',
    ];

    private const PRIORITY_TONES = [
        SupportTicket::PRIORITY_LOW => 'muted',
        SupportTicket::PRIORITY_NORMAL => 'blue',
        SupportTicket::PRIORITY_HIGH => 'amber',
        SupportTicket::PRIORITY_URGENT => 'red',
    ];

    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function index(User $member, array $query = []): array
    {
        $base = $this->builder->support($member);

        return array_merge(
            $this->shell->build($member, $base, 'support', 'member.support.index'),
            $this->indexData($member, $query),
            [
                'view' => 'index',
                'meta' => $this->meta($base, __('member_portal.support.cases_title')),
                'hero' => [
                    'title' => __('member_portal.support.title'),
                    'copy' => __('member_portal.support.cases_subtitle'),
                    'open_href' => $this->shell->routePath('member.support.create'),
                ],
                'filter_options' => [
                    'statuses' => collect(SupportTicket::STATUSES)
                        ->map(fn (string $status) => [
                            'value' => $status,
                            'label' => $this->statusLabel($status),
                        ])
                        ->all(),
                    'categories' => $this->categoryOptions(),
                ],
                'help_topics' => $this->helpTopics(),
                'reception' => $this->receptionPanel($member->gym),
                't' => array_merge($this->shell->strings(), $this->strings()),
            ],
        );
    }

    /**
     * The refreshable part of the index page: stats, filtered case rows and
     * pagination. Served by the JSON data endpoint on filter changes.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function indexData(User $member, array $query = []): array
    {
        $filters = $this->indexFilters($query);
        $unreadIds = $this->unreadTicketIds($member);

        $caseQuery = SupportTicket::query()
            ->memberSupport()
            ->forRequester($member)
            ->with(['latestMessage.user:id,first_name,last_name,name,email'])
            ->orderByRaw('FIELD(status, ?, ?, ?, ?) asc', [
                SupportTicket::STATUS_WAITING_ON_REQUESTER,
                SupportTicket::STATUS_WAITING_ON_STAFF,
                SupportTicket::STATUS_OPEN,
                SupportTicket::STATUS_CLOSED,
            ])
            ->orderByDesc('updated_at');

        if ($filters['status'] !== '') {
            $caseQuery->where('status', $filters['status']);
        }

        if ($filters['category'] !== '') {
            $caseQuery->where('category', $filters['category']);
        }

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $caseQuery->where(function ($builder) use ($search): void {
                $builder->where('subject', 'like', '%' . $search . '%');

                $id = preg_replace('/^ms-?/i', '', ltrim($search, '#'));
                if (is_numeric($id)) {
                    $builder->orWhere('id', (int) $id);
                }
            });
        }

        $page = max(1, (int) ($query['page'] ?? 1));
        $cases = $caseQuery->paginate(self::PER_PAGE, ['*'], 'page', $page);

        return [
            'stats' => $this->indexStats($member),
            'filters' => $filters,
            'cases' => collect($cases->items())
                ->map(fn (SupportTicket $ticket) => $this->caseRow($ticket, $member, $unreadIds))
                ->all(),
            'pagination' => [
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'from' => $cases->firstItem(),
                'to' => $cases->lastItem(),
                'total' => $cases->total(),
                'data_path' => $this->shell->routePath('member.support.data'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{search: string, status: string, category: string}
     */
    private function indexFilters(array $query): array
    {
        $status = SupportTicket::normalizeStatus((string) ($query['status'] ?? ''));
        $category = (string) ($query['category'] ?? '');

        return [
            'search' => trim((string) ($query['search'] ?? '')),
            'status' => in_array($status, SupportTicket::STATUSES, true) ? $status : '',
            'category' => in_array($category, SupportTicket::CATEGORIES, true) ? $category : '',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function indexStats(User $member): array
    {
        $statsBase = SupportTicket::query()->memberSupport()->forRequester($member);

        $counts = (clone $statsBase)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $open = (int) $counts->get(SupportTicket::STATUS_OPEN, 0);
        $waitingOnGym = (int) $counts->get(SupportTicket::STATUS_WAITING_ON_STAFF, 0);
        $waitingOnYou = (int) $counts->get(SupportTicket::STATUS_WAITING_ON_REQUESTER, 0);

        $resolvedThisMonth = (int) (clone $statsBase)
            ->where('status', SupportTicket::STATUS_CLOSED)
            ->whereBetween('closed_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->count();

        return [
            [
                'key' => 'open_cases',
                'label' => __('member_portal.support.open_cases'),
                'value' => $open + $waitingOnGym + $waitingOnYou,
                'icon' => 'headset',
                'tone' => 'green',
                'link_label' => __('member_portal.support.view_all_cases'),
            ],
            [
                'key' => 'waiting_on_gym',
                'label' => __('member_portal.support.waiting_on_gym'),
                'value' => $open + $waitingOnGym,
                'icon' => 'clock',
                'tone' => 'blue',
                'sub' => __('member_portal.support.awaiting_gym_reply'),
            ],
            [
                'key' => 'waiting_on_you',
                'label' => __('member_portal.support.waiting_on_you'),
                'value' => $waitingOnYou,
                'icon' => 'user',
                'tone' => 'amber',
                'sub' => __('member_portal.support.awaiting_your_reply'),
            ],
            [
                'key' => 'resolved_month',
                'label' => __('member_portal.support.resolved_this_month'),
                'value' => $resolvedThisMonth,
                'icon' => 'badgeCheck',
                'tone' => 'green',
                'sub' => __('member_portal.support.closed_in_month', [
                    'month' => now()->translatedFormat('F'),
                ]),
            ],
        ];
    }

    /**
     * Rail topics; each opens the create form with a real category preselected.
     *
     * @return list<array<string, mixed>>
     */
    private function helpTopics(): array
    {
        $subs = [
            'billing' => __('member_portal.support.topic_sub_billing'),
            'account' => __('member_portal.support.topic_sub_account'),
            'bug' => __('member_portal.support.topic_sub_bug'),
            'hardware' => __('member_portal.support.topic_sub_hardware'),
            'general' => __('member_portal.support.topic_sub_general'),
        ];

        $icons = [
            'billing' => 'invoice',
            'account' => 'card',
            'bug' => 'calendar',
            'hardware' => 'dumbbell',
            'general' => 'user',
        ];

        $createPath = $this->shell->routePath('member.support.create');

        return collect(SupportTicket::CATEGORIES)
            ->map(fn (string $category) => [
                'category' => $category,
                'title' => $this->categoryLabel($category),
                'sub' => $subs[$category] ?? '',
                'icon' => $icons[$category] ?? 'chevronRight',
                'href' => $createPath !== null ? $createPath . '?category=' . $category : null,
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function receptionPanel(?Gym $gym): ?array
    {
        if (!$gym instanceof Gym) {
            return null;
        }

        $phone = trim((string) ($gym->phone ?? ''));

        if ($phone === '') {
            return null;
        }

        return [
            'phone' => $phone,
            'hours_label' => $this->groupedHoursLabel($gym),
        ];
    }

    /**
     * Compact hours summary, grouping consecutive days that share the same
     * times: "Mon – Fri: 06:00 – 22:00 · Sat – Sun: 08:00 – 20:00".
     */
    private function groupedHoursLabel(Gym $gym): ?string
    {
        if ($this->isOpen24Hours($gym)) {
            return __('website.opening_hours.open_24_hours');
        }

        if (!is_array($gym->opening_hours) || $gym->opening_hours === []) {
            return null;
        }

        $hours = GymGeneralSettingsPayload::openingHours($gym);

        $groups = [];
        foreach (GymGeneralOptions::DAYS as $index => $day) {
            $entry = $hours[$day];
            $span = $entry['closed']
                ? __('member_portal.support.closed')
                : $entry['open'] . ' – ' . $entry['close'];

            $last = $groups !== [] ? array_key_last($groups) : null;
            if ($last !== null && $groups[$last]['span'] === $span) {
                $groups[$last]['to'] = $index;
            } else {
                $groups[] = ['from' => $index, 'to' => $index, 'span' => $span];
            }
        }

        $labels = array_map(function (array $group): string {
            $from = now()->startOfWeek()->addDays($group['from'])->translatedFormat('D');
            $to = now()->startOfWeek()->addDays($group['to'])->translatedFormat('D');
            $days = $group['from'] === $group['to'] ? $from : $from . ' – ' . $to;

            return $days . ': ' . $group['span'];
        }, $groups);

        return implode(' · ', $labels);
    }

    /**
     * @return array<string, mixed>
     */
    public function create(User $member, ?string $presetCategory = null): array
    {
        $base = $this->builder->support($member);

        return array_merge(
            $this->shell->build($member, $base, 'support', 'member.support.create'),
            [
                'view' => 'create',
                'meta' => $this->meta($base, __('member_portal.support.open_case_title')),
                'hero' => [
                    'title' => __('member_portal.support.title'),
                    'copy' => __('member_portal.support.hero_copy'),
                ],
                'strip' => [
                    'avg_reply_label' => $this->averageReplyLabel($member),
                    'hours_label' => $this->gymHoursLabel($member->gym),
                ],
                'form' => [
                    'subject_max' => 180,
                    'message_max' => 5000,
                    'categories' => $this->categoryOptions(),
                    'priorities' => collect(self::SELECTABLE_PRIORITIES)
                        ->map(fn (string $priority) => [
                            'value' => $priority,
                            'label' => $this->priorityLabel($priority),
                            'tone' => self::PRIORITY_TONES[$priority] ?? 'muted',
                        ])
                        ->all(),
                    'default_priority' => SupportTicket::PRIORITY_NORMAL,
                    'default_category' => in_array($presetCategory, SupportTicket::CATEGORIES, true)
                        ? $presetCategory
                        : 'general',
                    'max_file_mb' => 10,
                    'notify_default' => true,
                ],
                'topics' => $this->topics(),
                'account' => $this->accountPanel($member, $base),
                'next_steps' => [
                    ['title' => __('member_portal.support.step_created'), 'copy' => __('member_portal.support.step_created_copy')],
                    ['title' => __('member_portal.support.step_assigned'), 'copy' => __('member_portal.support.step_assigned_copy')],
                    ['title' => __('member_portal.support.step_reply'), 'copy' => __('member_portal.support.step_reply_copy')],
                    ['title' => __('member_portal.support.step_resolved'), 'copy' => __('member_portal.support.step_resolved_copy')],
                ],
                'help' => $this->helpPanel($member->gym),
                // Page action endpoints. The shell already owns the `routes`
                // key (profile/logout), so these live under `actions`.
                'actions' => [
                    'store' => $this->shell->routePath('member.support.store'),
                    'index' => $this->shell->routePath('member.support.index'),
                ],
                't' => array_merge($this->shell->strings(), $this->strings()),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function show(User $member, SupportTicket $ticket): array
    {
        $base = $this->builder->support($member);

        return array_merge(
            $this->shell->build($member, $base, 'support', 'member.support.index'),
            $this->showData($member, $ticket),
            [
                'view' => 'show',
                'meta' => $this->meta($base, 'MS-' . $ticket->id . ' · ' . $ticket->subject),
                'account' => $this->accountPanel($member, $base),
                'actions' => [
                    'index' => $this->shell->routePath('member.support.index'),
                    'reply' => $this->shell->routePath('member.support.reply', ['supportTicket' => $ticket->id]),
                    'close' => $this->shell->routePath('member.support.close', ['supportTicket' => $ticket->id]),
                    'reopen' => $this->shell->routePath('member.support.reopen', ['supportTicket' => $ticket->id]),
                ],
                't' => array_merge($this->shell->strings(), $this->strings()),
            ],
        );
    }

    /**
     * The refreshable part of the case detail page. Returned by the JSON
     * branches of reply/close/reopen so the thread re-renders in place.
     *
     * @return array<string, mixed>
     */
    public function showData(User $member, SupportTicket $ticket): array
    {
        $ticket->refresh();
        $ticket->load([
            // Staff-only internal notes never reach the member portal.
            'messages' => fn ($query) => $query->conversation()
                ->with('user:id,first_name,last_name,name,email'),
        ]);

        $status = SupportTicket::normalizeStatus($ticket->status);
        $isClosed = $status === SupportTicket::STATUS_CLOSED;
        $gymTeamName = trim((string) ($member->gym?->name ?? '')) !== ''
            ? __('member_portal.support.gym_team_named', ['gym' => trim((string) $member->gym->name)])
            : __('member_portal.support.gym_support');

        return [
            'case' => [
                'id' => (int) $ticket->id,
                'reference' => 'MS-' . $ticket->id,
                'subject' => (string) $ticket->subject,
                'status' => $this->statusBadge($status),
                'priority' => [
                    'value' => (string) $ticket->priority,
                    'label' => $this->priorityLabel((string) $ticket->priority),
                    'tone' => self::PRIORITY_TONES[$ticket->priority] ?? 'muted',
                ],
                'category' => [
                    'value' => (string) ($ticket->category ?? 'general'),
                    'label' => $this->categoryLabel((string) ($ticket->category ?? 'general')),
                ],
                'opened_label' => $ticket->created_at?->translatedFormat('D j M Y, H:i'),
                'updated_label' => ($ticket->last_reply_at ?? $ticket->updated_at)?->translatedFormat('D j M Y, H:i'),
                'updated_relative' => ($ticket->last_reply_at ?? $ticket->updated_at)?->diffForHumans(),
                'notify_via_email' => (bool) $ticket->notify_via_email,
                'is_closed' => $isClosed,
            ],
            'conversation' => $ticket->messages
                ->map(fn (SupportTicketMessage $message) => $this->message($message, $member, $gymTeamName))
                ->values()
                ->all(),
            'composer' => [
                'can_reply' => !$isClosed,
                'closed_note' => $isClosed ? __('member_portal.support.case_closed_copy') : null,
                'message_max' => 5000,
                'max_file_mb' => 10,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function message(SupportTicketMessage $message, User $member, string $gymTeamName): array
    {
        $isStaff = $message->isStaffReply();
        $isOwn = !$isStaff && $message->user_id === $member->id;

        $name = $isStaff
            ? ($this->displayName($message->user) ?? $gymTeamName)
            : ($isOwn ? __('member_portal.support.you') : ($this->displayName($message->user) ?? __('member_portal.defaults.member')));

        return [
            'id' => (int) $message->id,
            'is_staff' => $isStaff,
            'is_own' => $isOwn,
            'author' => [
                'name' => $name,
                'initials' => $this->initials($isStaff ? ($this->displayName($message->user) ?? $gymTeamName) : ($this->displayName($message->user) ?? $name)),
                'role_label' => $isStaff
                    ? __('member_portal.support.gym_team')
                    : __('member_portal.support.member_role'),
            ],
            'body' => (string) $message->body,
            'sent_label' => $message->created_at?->translatedFormat('D j M Y, H:i'),
            'sent_relative' => $message->created_at?->diffForHumans(),
            'attachments' => collect($message->attachments ?? [])
                ->filter(fn ($attachment) => is_array($attachment))
                ->map(fn (array $attachment) => [
                    'name' => (string) ($attachment['original_name']
                        ?? $attachment['filename']
                        ?? basename((string) ($attachment['path'] ?? 'attachment'))),
                    'size' => $attachment['human_size'] ?? null,
                    'url' => is_string($attachment['url'] ?? null) && ($attachment['url'] ?? '') !== ''
                        ? $attachment['url']
                        : null,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param Collection<int, int> $unreadIds
     * @return array<string, mixed>
     */
    private function caseRow(SupportTicket $ticket, User $member, Collection $unreadIds): array
    {
        $status = SupportTicket::normalizeStatus($ticket->status);
        $latest = $ticket->latestMessage;

        $lastReplyName = null;
        if ($latest !== null) {
            $lastReplyName = $latest->isStaffReply()
                ? ($this->displayName($latest->user) ?? __('member_portal.support.gym_support'))
                : __('member_portal.support.you');
        }

        return [
            'id' => (int) $ticket->id,
            'reference' => 'MS-' . $ticket->id,
            'subject' => (string) $ticket->subject,
            'preview' => $latest !== null
                ? Str::limit(trim(preg_replace('/\s+/', ' ', (string) $latest->body) ?? ''), 110)
                : null,
            'status' => $this->statusBadge($status),
            'priority' => [
                'value' => (string) $ticket->priority,
                'label' => $this->priorityLabel((string) $ticket->priority),
                'tone' => self::PRIORITY_TONES[$ticket->priority] ?? 'muted',
            ],
            'category' => [
                'value' => (string) ($ticket->category ?? 'general'),
                'label' => $this->categoryLabel((string) ($ticket->category ?? 'general')),
            ],
            'unread' => $unreadIds->contains((int) $ticket->id),
            'last_reply' => $lastReplyName !== null ? [
                'name' => $lastReplyName,
                'is_staff' => (bool) $latest?->isStaffReply(),
            ] : null,
            'updated_relative' => ($ticket->last_reply_at ?? $ticket->updated_at)?->diffForHumans(),
            'updated_label' => ($ticket->last_reply_at ?? $ticket->updated_at)?->translatedFormat('j M Y, H:i'),
            'href' => $this->shell->routePath('member.support.show', ['supportTicket' => $ticket->id]),
        ];
    }

    /**
     * @return array{key: string, label: string, tone: string}
     */
    private function statusBadge(string $status): array
    {
        return [
            'key' => $status,
            'label' => $this->statusLabel($status),
            'tone' => self::STATUS_TONES[$status] ?? 'muted',
        ];
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            SupportTicket::STATUS_OPEN => __('member_portal.support.status_open'),
            SupportTicket::STATUS_WAITING_ON_STAFF => __('member_portal.support.status_waiting_on_gym'),
            SupportTicket::STATUS_WAITING_ON_REQUESTER => __('member_portal.support.status_waiting_on_you'),
            SupportTicket::STATUS_CLOSED => __('member_portal.support.status_resolved'),
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private function priorityLabel(string $priority): string
    {
        return match ($priority) {
            SupportTicket::PRIORITY_LOW => __('member_portal.support.priority_low'),
            SupportTicket::PRIORITY_NORMAL => __('member_portal.support.priority_normal'),
            SupportTicket::PRIORITY_HIGH => __('member_portal.support.priority_high'),
            SupportTicket::PRIORITY_URGENT => __('member_portal.support.priority_urgent'),
            default => ucfirst($priority),
        };
    }

    private function categoryLabel(string $category): string
    {
        return match ($category) {
            'billing' => __('member_portal.support.category_billing'),
            'account' => __('member_portal.support.category_account'),
            'bug' => __('member_portal.support.category_bug'),
            'hardware' => __('member_portal.support.category_hardware'),
            'general' => __('member_portal.support.category_general'),
            default => ucfirst($category),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function categoryOptions(): array
    {
        return collect(SupportTicket::CATEGORIES)
            ->map(fn (string $category) => [
                'value' => $category,
                'label' => $this->categoryLabel($category),
            ])
            ->all();
    }

    /**
     * Quick-pick chips that prefill the form with a real category.
     *
     * @return list<array{label: string, category: string, subject: string}>
     */
    private function topics(): array
    {
        return [
            [
                'label' => __('member_portal.support.topic_billing'),
                'category' => 'billing',
                'subject' => __('member_portal.support.topic_billing_subject'),
            ],
            [
                'label' => __('member_portal.support.topic_membership'),
                'category' => 'account',
                'subject' => __('member_portal.support.topic_membership_subject'),
            ],
            [
                'label' => __('member_portal.support.topic_booking'),
                'category' => 'bug',
                'subject' => __('member_portal.support.topic_booking_subject'),
            ],
            [
                'label' => __('member_portal.support.topic_equipment'),
                'category' => 'hardware',
                'subject' => __('member_portal.support.topic_equipment_subject'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function accountPanel(User $member, array $base): array
    {
        $memberName = trim((string) data_get($base, 'member.name', ''));
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));
        $hasActiveMembership = (bool) data_get($base, 'flags.has_active_membership', false);

        return [
            'name' => $memberName !== '' ? $memberName : __('member_portal.defaults.member'),
            'initials' => $this->initials($memberName !== '' ? $memberName : __('member_portal.defaults.member')),
            'member_number' => data_get($base, 'member.member_number'),
            'membership_plan' => $planName !== '' ? $planName : null,
            'membership_active' => $hasActiveMembership,
            'gym_name' => (string) data_get($base, 'gym.name', __('member_portal.defaults.gym')),
            'profile_href' => $this->shell->routePath('member.profile'),
        ];
    }

    /**
     * Average time between a member case being opened at this gym and the
     * first staff reply, over the last 30 days. Null when there is no data.
     */
    private function averageReplyLabel(User $member): ?string
    {
        $since = CarbonImmutable::now()->subDays(30);

        $tickets = SupportTicket::query()
            ->memberSupport()
            ->where('gym_id', $member->gym_id)
            ->where('created_at', '>=', $since)
            ->get(['id', 'created_at']);

        if ($tickets->isEmpty()) {
            return null;
        }

        $firstReplies = SupportTicketMessage::query()
            ->staffReplies()
            ->whereIn('support_ticket_id', $tickets->pluck('id'))
            ->selectRaw('support_ticket_id, min(created_at) as first_reply_at')
            ->groupBy('support_ticket_id')
            ->pluck('first_reply_at', 'support_ticket_id');

        $samples = [];
        foreach ($tickets as $ticket) {
            $firstReply = $firstReplies->get($ticket->id);
            if ($firstReply === null || $ticket->created_at === null) {
                continue;
            }

            $samples[] = max(0, $ticket->created_at->diffInSeconds(CarbonImmutable::parse($firstReply)));
        }

        if ($samples === []) {
            return null;
        }

        return $this->formatDuration((int) round(array_sum($samples) / count($samples)));
    }

    /**
     * "Mon – Sun, 06:00 – 22:00" when every open day shares the same times,
     * otherwise today's hours. Null when the gym has no stored hours.
     */
    private function gymHoursLabel(?Gym $gym): ?string
    {
        if ($gym instanceof Gym && $this->isOpen24Hours($gym)) {
            return __('website.opening_hours.open_24_hours');
        }

        if (!$gym instanceof Gym || !is_array($gym->opening_hours) || $gym->opening_hours === []) {
            return null;
        }

        $hours = GymGeneralSettingsPayload::openingHours($gym);
        $openDays = collect($hours)->filter(fn (array $day) => !$day['closed']);

        if ($openDays->isEmpty()) {
            return null;
        }

        $spans = $openDays->map(fn (array $day) => $day['open'] . ' – ' . $day['close'])->unique();

        if ($openDays->count() === 7 && $spans->count() === 1) {
            return __('member_portal.support.hours_every_day', ['hours' => $spans->first()]);
        }

        $todayKey = GymGeneralOptions::DAYS[now()->dayOfWeekIso - 1] ?? 'monday';
        $today = $hours[$todayKey] ?? null;

        if ($today === null || $today['closed']) {
            return __('member_portal.support.hours_closed_today');
        }

        return __('member_portal.support.hours_today', ['hours' => $today['open'] . ' – ' . $today['close']]);
    }

    /**
     * "Open 24 hours" in General settings wins over the per-day rows, which
     * are still stored while the switch is on. Reading only the rows told
     * members a round-the-clock gym was closed, as the public website
     * already knows not to.
     */
    private function isOpen24Hours(Gym $gym): bool
    {
        return (bool) (GymGeneralSettingsPayload::general($gym)['open_24_hours'] ?? false);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function helpPanel(?Gym $gym): ?array
    {
        if (!$gym instanceof Gym) {
            return null;
        }

        $phone = trim((string) ($gym->phone ?? ''));
        $email = trim((string) ($gym->email ?? ''));

        if ($phone === '' && $email === '') {
            return null;
        }

        return [
            'phone' => $phone !== '' ? $phone : null,
            'email' => $email !== '' ? $email : null,
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function meta(array $base, string $title): array
    {
        return [
            'title' => data_get($base, 'gym.name', __('member_portal.defaults.gym')) . ' · ' . $title,
            'locale' => app()->getLocale(),
        ];
    }

    /**
     * @return Collection<int, int>
     */
    private function unreadTicketIds(User $member): Collection
    {
        return $member->unreadNotifications()
            ->whereIn('type', [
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

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return __('member_portal.support.under_a_minute');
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

    private function displayName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $name = trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));
        if ($name !== '') {
            return $name;
        }

        $fallback = trim((string) $user->name);

        return $fallback !== '' ? $fallback : null;
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= Str::upper(Str::substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : 'M';
    }

    /**
     * Static UI strings, translated server-side so the React app stays
     * locale-agnostic.
     *
     * @return array<string, string>
     */
    private function strings(): array
    {
        return [
            'open_new_case' => __('member_portal.support.open_new_case'),
            'open_case_title' => __('member_portal.support.open_case_title'),
            'case_history' => __('member_portal.support.case_history'),
            'no_cases' => __('member_portal.support.no_cases'),
            'no_cases_cta' => __('member_portal.support.no_cases_cta'),
            'you_replied' => __('member_portal.support.you_replied'),
            'gym_replied' => __('member_portal.support.gym_replied'),
            'page_of' => __('member_portal.support.page_of'),
            'previous' => __('member_portal.support.previous'),
            'next' => __('member_portal.support.next'),
            'your_cases' => __('member_portal.support.your_cases'),
            'search_cases' => __('member_portal.support.search_cases'),
            'status_all' => __('member_portal.support.status_all'),
            'category_all' => __('member_portal.support.category_all'),
            'reset' => __('member_portal.support.reset'),
            'case_id' => __('member_portal.support.case_id'),
            'last_updated' => __('member_portal.support.last_updated'),
            'action' => __('member_portal.support.action'),
            'view' => __('member_portal.support.view'),
            'showing_range' => __('member_portal.support.showing_range'),
            'no_matches' => __('member_portal.support.no_matches'),
            'clear_filters' => __('member_portal.support.clear_filters'),
            'popular_topics' => __('member_portal.support.popular_topics'),
            'need_help_fast' => __('member_portal.support.help_title'),
            'reception_copy' => __('member_portal.support.reception_copy'),
            'contact_reception' => __('member_portal.support.contact_reception'),
            'avg_reply_time' => __('member_portal.support.avg_reply_time'),
            'gym_hours' => __('member_portal.support.gym_hours'),
            'section_issue' => __('member_portal.support.section_issue'),
            'section_describe' => __('member_portal.support.section_describe'),
            'section_describe_copy' => __('member_portal.support.section_describe_copy'),
            'section_attachments' => __('member_portal.support.section_attachments'),
            'section_attachments_optional' => __('member_portal.support.section_attachments_optional'),
            'section_attachments_copy' => __('member_portal.support.section_attachments_copy'),
            'section_contact' => __('member_portal.support.section_contact'),
            'section_contact_copy' => __('member_portal.support.section_contact_copy'),
            'subject' => __('member_portal.support.subject'),
            'subject_placeholder' => __('member_portal.support.subject_placeholder'),
            'priority' => __('member_portal.support.priority'),
            'category' => __('member_portal.support.category'),
            'message_placeholder' => __('member_portal.support.message_placeholder'),
            'hint_what_happened' => __('member_portal.support.hint_what_happened'),
            'hint_when' => __('member_portal.support.hint_when'),
            'hint_expected' => __('member_portal.support.hint_expected'),
            'hint_errors' => __('member_portal.support.hint_errors'),
            'drop_files' => __('member_portal.support.drop_files'),
            'drop_files_types' => __('member_portal.support.drop_files_types'),
            'remove_file' => __('member_portal.support.remove_file'),
            'file_too_large' => __('member_portal.support.file_too_large'),
            'email_me_updates' => __('member_portal.support.email_me_updates'),
            'email_me_updates_copy' => __('member_portal.support.email_me_updates_copy'),
            'inapp_updates' => __('member_portal.support.inapp_updates'),
            'inapp_updates_copy' => __('member_portal.support.inapp_updates_copy'),
            'always_on' => __('member_portal.support.always_on'),
            'save_draft' => __('member_portal.support.save_draft'),
            'draft_saved' => __('member_portal.support.draft_saved'),
            'draft_restored' => __('member_portal.support.draft_restored'),
            'cancel' => __('member_portal.support.cancel'),
            'submit_case' => __('member_portal.support.submit_case'),
            'submitting' => __('member_portal.support.submitting'),
            'subject_required' => __('member_portal.support.subject_required'),
            'message_required' => __('member_portal.support.message_required'),
            'error_generic' => __('member_portal.support.error_generic'),
            'your_account' => __('member_portal.support.your_account'),
            'member_role' => __('member_portal.support.member_role'),
            'member_number' => __('member_portal.support.member_number'),
            'active_membership' => __('member_portal.support.active_membership'),
            'home_gym' => __('member_portal.support.home_gym'),
            'view_account' => __('member_portal.support.view_account'),
            'before_title' => __('member_portal.support.before_title'),
            'tip_details' => __('member_portal.support.tip_details'),
            'tip_screenshots' => __('member_portal.support.tip_screenshots'),
            'tip_dates' => __('member_portal.support.tip_dates'),
            'topics_title' => __('member_portal.support.topics_title'),
            'next_title' => __('member_portal.support.next_title'),
            'help_title' => __('member_portal.support.help_title'),
            'help_copy' => __('member_portal.support.help_copy'),
            'call_gym' => __('member_portal.support.call_gym'),
            'email_gym' => __('member_portal.support.email_gym'),
            'back_to_cases' => __('member_portal.support.back_to_cases'),
            'conversation' => __('member_portal.support.conversation'),
            'reply_placeholder' => __('member_portal.support.reply_placeholder'),
            'send_reply' => __('member_portal.support.send_reply'),
            'sending' => __('member_portal.support.sending'),
            'attach_files' => __('member_portal.support.attach_files'),
            'close_case' => __('member_portal.support.close_case'),
            'reopen_case' => __('member_portal.support.reopen_case'),
            'case_details' => __('member_portal.support.case_details'),
            'status' => __('member_portal.support.status'),
            'opened' => __('member_portal.support.opened'),
            'latest_update' => __('member_portal.support.latest_update'),
            'email_updates' => __('member_portal.support.email_updates'),
            'on' => __('member_portal.support.on'),
            'off' => __('member_portal.support.off'),
            'gym_team' => __('member_portal.support.gym_team'),
        ];
    }
}
