<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the JSON payload for the gym-staff member support case detail page
 * (/gym/support/members/{supportTicket}). The blade view embeds the initial
 * payload and every case action returns a fresh one so the page stays live.
 */
class MemberSupportCaseShowPayload
{
    private const STATUS_TONES = [
        SupportTicket::STATUS_OPEN => 'bad',
        SupportTicket::STATUS_WAITING_ON_STAFF => 'warn',
        SupportTicket::STATUS_WAITING_ON_REQUESTER => 'info',
        SupportTicket::STATUS_CLOSED => 'muted',
    ];

    private const PRIORITY_TONES = [
        SupportTicket::PRIORITY_LOW => 'muted',
        SupportTicket::PRIORITY_NORMAL => 'info',
        SupportTicket::PRIORITY_HIGH => 'warn',
        SupportTicket::PRIORITY_URGENT => 'bad',
    ];

    /**
     * Column presence on support_tickets, cached per request. Nodes that have
     * not run the shared-case migrations miss the requester/assignee columns.
     *
     * @var array<string, bool>
     */
    private array $columnPresence = [];

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, SupportTicket $ticket): array
    {
        $ticket->loadMissing([
            'gym:id,name',
            'messages.user:id,first_name,last_name,name,email,role',
            'requester',
            'assignee:id,first_name,last_name,name,email,role',
            'closer:id,first_name,last_name,name,email',
        ]);

        $status = SupportTicket::normalizeStatus($ticket->status);
        $isClosed = $status === SupportTicket::STATUS_CLOSED;
        $member = $ticket->requester;

        $conversation = $ticket->messages
            ->reject(fn (SupportTicketMessage $message): bool => $message->isInternalNote())
            ->values();
        $notes = $ticket->messages
            ->filter(fn (SupportTicketMessage $message): bool => $message->isInternalNote())
            ->values();

        $memberName = $this->userName($member)
            ?? (filled($ticket->requester_name) ? trim((string) $ticket->requester_name) : null)
            ?? (filled($ticket->requester_email) ? trim((string) $ticket->requester_email) : null)
            ?? 'Website enquiry';

        return [
            'meta' => [
                'id' => (int) $ticket->id,
                'reference' => 'Case #'.$ticket->id,
                'subject' => (string) $ticket->subject,
                'account' => $memberName.($member?->member_number ? ' ('.$member->member_number.')' : ''),
                'last_updated' => $this->stamp($ticket->last_reply_at ?? $ticket->updated_at),
                'is_closed' => $isClosed,
                'status' => $this->badge($status, MemberSupportCasesPayload::STATUS_LABELS, self::STATUS_TONES),
                'priority' => $this->badge((string) $ticket->priority, MemberSupportCasesPayload::PRIORITY_LABELS, self::PRIORITY_TONES),
                'category' => $this->badge(
                    (string) ($ticket->category ?? 'general'),
                    MemberSupportCasesPayload::CATEGORY_LABELS,
                    [],
                    'info',
                ),
            ],
            'routes' => [
                'index' => route('gym.support.members.index'),
                'reply' => route('gym.support.members.reply', $ticket),
                'close' => route('gym.support.members.close', $ticket),
                'reopen' => route('gym.support.members.reopen', $ticket),
                'assign' => route('gym.support.members.assign', $ticket),
            ],
            'csrf' => csrf_token(),
            'conversation' => $conversation
                ->map(fn (SupportTicketMessage $message): array => $this->message($message, $memberName, $ticket))
                ->all(),
            'internal_notes' => $notes
                ->map(fn (SupportTicketMessage $message): array => $this->message($message, $memberName, $ticket))
                ->all(),
            'activity' => $this->activity($ticket, $memberName),
            'details' => $this->details($ticket, $memberName),
            'reply' => [
                'can' => !$isClosed,
                'closed_note' => $isClosed
                    ? 'This case is closed. Reopen it to reply to the member.'
                    : null,
                'member_name' => $memberName,
                'notes_supported' => SupportTicketMessage::supportsInternalNotes(),
                'max_message_length' => 5000,
                'max_file_mb' => 10,
            ],
            'assign' => $this->assign($viewer, $ticket),
            'member' => $member instanceof User
                ? $this->memberSnapshot($member, $ticket, $conversation)
                : null,
            'external_requester' => $member instanceof User ? null : [
                'name' => filled($ticket->requester_name) ? trim((string) $ticket->requester_name) : null,
                'email' => filled($ticket->requester_email) ? trim((string) $ticket->requester_email) : null,
                'phone' => filled($ticket->requester_phone) ? trim((string) $ticket->requester_phone) : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function message(SupportTicketMessage $message, string $memberName, SupportTicket $ticket): array
    {
        $isStaff = $message->isStaffReply();
        $name = $isStaff
            ? ($this->userName($message->user) ?? trim((string) $ticket->gym?->name).' Team')
            : ($this->userName($message->user) ?? $memberName);

        return [
            'id' => (int) $message->id,
            'is_staff' => $isStaff,
            'is_internal' => $message->isInternalNote(),
            'author' => [
                'name' => $name,
                'initials' => $this->initials($name),
                'role' => $isStaff ? 'Staff' : 'Member',
            ],
            'body' => (string) $message->body,
            'sent' => $this->stamp($message->created_at),
            'sent_relative' => $message->created_at?->diffForHumans(),
            'attachments' => $this->attachments($message),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function attachments(SupportTicketMessage $message): array
    {
        $files = [];

        foreach ($message->attachments ?? [] as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }

            $url = $attachment['url'] ?? $attachment['download_url'] ?? null;
            $name = $attachment['original_name']
                ?? $attachment['filename']
                ?? basename((string) ($attachment['path'] ?? 'attachment'));

            $files[] = [
                'name' => (string) $name,
                'size' => $attachment['human_size'] ?? null,
                'url' => is_string($url) && $url !== '' ? $url : null,
            ];
        }

        return $files;
    }

    /**
     * Real events only: the case opening, every reply and note, the current
     * assignment, and the close if there is one. Newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function activity(SupportTicket $ticket, string $memberName): array
    {
        $events = [[
            'key' => 'created',
            'title' => 'Case opened',
            'by' => $this->userName($ticket->requester) ?? $this->userName($ticket->creator) ?? $memberName,
            'when' => $this->stamp($ticket->created_at),
            'tone' => 'info',
            '_at' => $ticket->created_at?->getTimestamp() ?? 0,
        ]];

        foreach ($ticket->messages as $index => $message) {
            if ($index === 0 && !$message->isStaffReply()) {
                // The opening message is the case itself.
                continue;
            }

            $isStaff = $message->isStaffReply();
            $isNote = $message->isInternalNote();
            $events[] = [
                'key' => 'message-'.$message->id,
                'title' => $isNote ? 'Internal note added' : ($isStaff ? 'Staff replied' : 'Member replied'),
                'by' => $this->userName($message->user)
                    ?? ($isStaff ? trim((string) $ticket->gym?->name).' Team' : $memberName),
                'when' => $this->stamp($message->created_at),
                'tone' => $isNote ? 'warn' : ($isStaff ? 'good' : 'muted'),
                '_at' => $message->created_at?->getTimestamp() ?? 0,
            ];
        }

        if ($ticket->closed_at) {
            $events[] = [
                'key' => 'closed',
                'title' => 'Case closed',
                'by' => $this->userName($ticket->closer),
                'when' => $this->stamp($ticket->closed_at),
                'tone' => 'muted',
                '_at' => $ticket->closed_at->getTimestamp(),
            ];
        }

        usort($events, static fn (array $a, array $b): int => $b['_at'] <=> $a['_at']);

        return array_map(static function (array $event): array {
            unset($event['_at']);

            return $event;
        }, $events);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function details(SupportTicket $ticket, string $memberName): array
    {
        $status = SupportTicket::normalizeStatus($ticket->status);

        $rows = [
            ['label' => 'Case ID', 'value' => 'MS-'.$ticket->id],
            ['label' => 'Status', 'badge' => $this->badge($status, MemberSupportCasesPayload::STATUS_LABELS, self::STATUS_TONES)],
            ['label' => 'Priority', 'badge' => $this->badge((string) $ticket->priority, MemberSupportCasesPayload::PRIORITY_LABELS, self::PRIORITY_TONES)],
            [
                'label' => 'Category',
                'value' => MemberSupportCasesPayload::CATEGORY_LABELS[(string) $ticket->category]
                    ?? ucfirst((string) $ticket->category),
            ],
            ['label' => 'Opened by', 'value' => $memberName],
            ['label' => 'Opened', 'value' => $this->stamp($ticket->created_at)],
            ['label' => 'Last updated', 'value' => $this->stamp($ticket->last_reply_at ?? $ticket->updated_at)],
            [
                'label' => 'Assigned to',
                'value' => $this->userName($ticket->assignee) ?? 'Unassigned',
            ],
            ['label' => 'Email updates', 'value' => $ticket->notify_via_email ? 'On' : 'Off'],
        ];

        if ($ticket->closed_at) {
            $closer = $this->userName($ticket->closer);
            $rows[] = [
                'label' => 'Closed',
                'value' => trim($this->stamp($ticket->closed_at).($closer ? ' by '.$closer : '')),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function assign(User $viewer, SupportTicket $ticket): array
    {
        if (!$this->hasColumn('assigned_user_id')) {
            return ['available' => false, 'current' => null, 'options' => []];
        }

        $options = User::query()
            ->where('gym_id', $ticket->gym_id)
            ->whereIn('role', [
                User::ROLE_GYM_OWNER,
                User::ROLE_GYM_MANAGER,
                User::ROLE_GYM_FRONT_DESK,
            ])
            ->orderBy('first_name')
            ->orderBy('name')
            ->get(['id', 'first_name', 'last_name', 'name', 'email', 'role'])
            ->map(fn (User $staff): array => [
                'id' => (int) $staff->id,
                'name' => ($this->userName($staff) ?? 'Staff #'.$staff->id)
                    .($staff->id === $viewer->id ? ' (you)' : ''),
                'role' => User::roleLabel((string) $staff->role),
            ])
            ->values()
            ->all();

        return [
            'available' => true,
            'current' => $ticket->assigned_user_id ? (int) $ticket->assigned_user_id : null,
            'options' => $options,
        ];
    }

    /**
     * The right-hand member snapshot: identity, membership, recent visits,
     * assignment/response info, and the emergency contact on file.
     *
     * @param  Collection<int, SupportTicketMessage>  $conversation
     * @return array<string, mixed>
     */
    private function memberSnapshot(User $member, SupportTicket $ticket, Collection $conversation): array
    {
        $membership = $member->activeMembership()->with('membershipPlan')->first();
        $membership = $membership instanceof Membership
            ? $membership
            : $member->latestMembership()->with('membershipPlan')->first();

        $billingProfile = MemberBillingProfile::findForGymMember($ticket->gym_id, $member->id);
        $nextBilling = $billingProfile?->next_billing_date ?: $membership?->next_billing_date;

        $name = $this->userName($member) ?? 'Member';

        return [
            'name' => $name,
            'initials' => $this->initials($name),
            'member_number' => $member->member_number,
            'email' => $member->email,
            'phone' => filled($member->phone) ? trim((string) $member->phone) : null,
            'status' => $this->memberStatus($member, $membership),
            'profile_url' => route('members.show', $member),
            'membership' => [
                'plan' => $membership?->membershipPlan?->name ?? 'No plan on file',
                'status' => ucfirst((string) ($membership?->status ?? 'unknown')),
                'status_tone' => ($membership?->status ?? '') === 'active' ? 'good' : 'muted',
                'next_billing' => $nextBilling?->format('D j M Y'),
                'freeze' => $this->freezeEligibility($membership),
                'billing_cycle' => $this->billingCycle($membership, $nextBilling),
            ],
            'visits' => $member->checkIns()
                ->orderByDesc('checked_in_at')
                ->limit(3)
                ->get()
                ->map(fn (CheckIn $checkIn): array => [
                    'when' => $checkIn->checked_in_at?->format('D j M, H:i'),
                    'location' => $checkIn->location ?: 'Gym floor',
                    'method' => ucfirst(str_replace('_', ' ', (string) ($checkIn->check_in_method ?: 'check in'))),
                ])
                ->all(),
            'sla' => [
                'assignee' => $ticket->assignee === null ? null : [
                    'name' => $this->userName($ticket->assignee) ?? 'Staff #'.$ticket->assignee->id,
                    'initials' => $this->initials($this->userName($ticket->assignee) ?? '?'),
                    'role' => User::roleLabel((string) $ticket->assignee->role),
                ],
                'first_response' => $this->firstResponse($ticket, $conversation),
                'last_activity' => ($ticket->last_reply_at ?? $ticket->updated_at)?->diffForHumans(),
            ],
            'emergency_contact' => filled($member->emergency_contact_name) || filled($member->emergency_contact_phone)
                ? [
                    'name' => trim(
                        trim((string) $member->emergency_contact_name)
                        .(filled($member->emergency_contact_relationship)
                            ? ' ('.trim((string) $member->emergency_contact_relationship).')'
                            : ''),
                    ) ?: null,
                    'phone' => filled($member->emergency_contact_phone)
                        ? trim((string) $member->emergency_contact_phone)
                        : null,
                ]
                : null,
        ];
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function memberStatus(User $member, ?Membership $membership): array
    {
        if (($membership?->status ?? null) === 'active') {
            return ['label' => 'Active Member', 'tone' => 'good'];
        }

        if ($membership !== null) {
            return ['label' => ucfirst((string) $membership->status).' Member', 'tone' => 'muted'];
        }

        return ['label' => $member->is_active ? 'Member' : 'Inactive Member', 'tone' => 'muted'];
    }

    /**
     * Whether the member still has pause days available on the plan.
     */
    private function freezeEligibility(?Membership $membership): ?array
    {
        if ($membership === null || (int) $membership->pause_days_allowed <= 0) {
            return null;
        }

        $remaining = max(0, (int) $membership->pause_days_allowed - (int) $membership->pause_days_used);

        return [
            'label' => $remaining > 0 ? 'Eligible' : 'Used up',
            'tone' => $remaining > 0 ? 'good' : 'muted',
            'sub' => $remaining.' of '.(int) $membership->pause_days_allowed.' pause days left',
        ];
    }

    /**
     * Progress through the current billing cycle, when both ends are known.
     *
     * @return array{label: string, elapsed: string, percent: int}|null
     */
    private function billingCycle(?Membership $membership, ?CarbonInterface $nextBilling): ?array
    {
        $start = $membership?->last_billing_date ?? $membership?->start_date;

        if ($membership === null || $start === null || $nextBilling === null || !$nextBilling->isAfter($start)) {
            return null;
        }

        $total = $start->diffInDays($nextBilling);
        $elapsed = min($total, max(0, (int) $start->diffInDays(now())));

        return [
            'label' => $start->format('j M').' – '.$nextBilling->format('j M'),
            'elapsed' => $elapsed.($elapsed === 1 ? ' day' : ' days').' elapsed',
            'percent' => (int) round(($elapsed / max(1, $total)) * 100),
        ];
    }

    /**
     * Time from the case opening to the first staff reply in the thread.
     *
     * @param  Collection<int, SupportTicketMessage>  $conversation
     */
    private function firstResponse(SupportTicket $ticket, Collection $conversation): ?string
    {
        $firstStaffReply = $conversation->first(
            fn (SupportTicketMessage $message): bool => $message->isStaffReply(),
        );

        if ($firstStaffReply?->created_at === null || $ticket->created_at === null) {
            return null;
        }

        return $this->humanDuration(
            max(0, $firstStaffReply->created_at->getTimestamp() - $ticket->created_at->getTimestamp()),
        );
    }

    private function humanDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return 'Under a minute';
        }

        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return $minutes.'m';
        }

        $hours = intdiv($minutes, 60);
        if ($hours < 24) {
            $rest = $minutes % 60;

            return $rest > 0 ? $hours.'h '.$rest.'m' : $hours.'h';
        }

        $days = intdiv($hours, 24);
        $restHours = $hours % 24;

        return $restHours > 0 ? $days.'d '.$restHours.'h' : $days.'d';
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $tones
     * @return array{key: string, label: string, tone: string}
     */
    private function badge(string $key, array $labels, array $tones, string $fallbackTone = 'muted'): array
    {
        return [
            'key' => $key,
            'label' => $labels[$key] ?? ucfirst(str_replace('_', ' ', $key)),
            'tone' => $tones[$key] ?? $fallbackTone,
        ];
    }

    private function userName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $name = trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));
        if ($name !== '') {
            return $name;
        }

        $fallback = trim((string) $user->name);
        if ($fallback !== '') {
            return $fallback;
        }

        return trim((string) $user->email) !== '' ? (string) $user->email : null;
    }

    private function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));
        if ($parts === []) {
            return '?';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
        $initials = mb_strtoupper($first.$last);

        return $initials !== '' ? $initials : '?';
    }

    private function stamp(?CarbonInterface $at): ?string
    {
        return $at?->format('D j M Y, H:i');
    }

    private function hasColumn(string $column): bool
    {
        return $this->columnPresence[$column]
            ??= Schema::hasColumn('support_tickets', $column);
    }
}
