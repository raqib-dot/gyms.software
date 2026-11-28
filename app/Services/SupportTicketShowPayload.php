<?php

namespace App\Services;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Builds the payload for the React support ticket detail page
 * (/support-tickets/{supportTicket}) — the gym owner's view of one
 * platform-support conversation with the software team.
 */
class SupportTicketShowPayload
{
    private const STATUS_LABELS = [
        SupportTicket::STATUS_OPEN => 'Open',
        SupportTicket::STATUS_WAITING_ON_STAFF => 'Waiting on Support',
        SupportTicket::STATUS_WAITING_ON_REQUESTER => 'Awaiting Your Reply',
        SupportTicket::STATUS_CLOSED => 'Closed',
    ];

    private const STATUS_TONES = [
        SupportTicket::STATUS_OPEN => 'bad',
        SupportTicket::STATUS_WAITING_ON_STAFF => 'warn',
        SupportTicket::STATUS_WAITING_ON_REQUESTER => 'good',
        SupportTicket::STATUS_CLOSED => 'muted',
    ];

    private const PRIORITY_TONES = [
        SupportTicket::PRIORITY_LOW => 'muted',
        SupportTicket::PRIORITY_NORMAL => 'info',
        SupportTicket::PRIORITY_HIGH => 'bad',
        SupportTicket::PRIORITY_URGENT => 'bad',
    ];

    private const CATEGORY_LABELS = [
        'billing' => 'Billing',
        'bug' => 'Bug Report',
        'hardware' => 'Hardware',
        'account' => 'Account',
        'general' => 'General',
    ];

    private const IMPACT_LABELS = [
        'single_user' => 'Single user',
        'entire_gym' => 'Entire gym',
        'blocker' => 'Blocker',
    ];

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, SupportTicket $ticket): array
    {
        $ticket->loadMissing([
            'messages.user:id,first_name,last_name,name,email',
            'requester:id,first_name,last_name,name,email',
            'creator:id,first_name,last_name,name,email',
            'assignee:id,first_name,last_name,name,email',
            'closer:id,first_name,last_name,name,email',
        ]);

        $messages = $ticket->messages;
        $status = SupportTicket::normalizeStatus($ticket->status);
        $isClosed = $status === SupportTicket::STATUS_CLOSED;

        return [
            'meta' => [
                'id' => (int) $ticket->id,
                'reference' => '#'.$ticket->id,
                'subject' => (string) $ticket->subject,
                'is_closed' => $isClosed,
                'status' => $this->badge($status, self::STATUS_LABELS, self::STATUS_TONES),
                'priority' => $this->badge((string) $ticket->priority, [], self::PRIORITY_TONES, true),
                'category' => [
                    'key' => (string) $ticket->category,
                    'label' => self::CATEGORY_LABELS[(string) $ticket->category] ?? ucfirst((string) $ticket->category),
                    'tone' => 'info',
                ],
            ],
            'routes' => [
                'index' => route('support-tickets.index'),
                'create' => route('support-tickets.create'),
                'reply' => route('support-tickets.reply', $ticket),
                'close' => route('support-tickets.close', $ticket),
                'reopen' => route('support-tickets.reopen', $ticket),
            ],
            'csrf' => csrf_token(),
            'summary' => $this->summary($ticket, $messages),
            'conversation' => $messages
                ->map(fn (SupportTicketMessage $message): array => $this->message($message, $ticket))
                ->values()
                ->all(),
            'reply' => [
                'can' => ! $isClosed,
                'closed_note' => $isClosed
                    ? 'This ticket is closed. Reopen it to reply, or open a new ticket.'
                    : null,
                'max_message_length' => 5000,
                'max_file_mb' => 10,
            ],
            'details' => $this->details($ticket),
            'activity' => $this->activity($ticket, $messages),
            'other_tickets' => $this->otherOpenTickets($viewer, $ticket),
        ];
    }

    /**
     * The stat cards along the top: created, last activity, assignee,
     * first-response speed, and how many files travel with the thread.
     *
     * @param  \Illuminate\Support\Collection<int, SupportTicketMessage>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function summary(SupportTicket $ticket, $messages): array
    {
        $attachmentCount = $messages->sum(
            fn (SupportTicketMessage $message): int => count($message->attachments ?? [])
        );

        $lastActivity = $ticket->last_reply_at ?? $ticket->updated_at;
        $response = $this->averageResponseTime($messages);
        $staffReplies = $messages->filter(
            fn (SupportTicketMessage $message): bool => $message->isStaffReply()
        )->count();

        return [
            [
                'key' => 'created',
                'label' => 'Created',
                'value' => $this->dateStamp($ticket->created_at),
                'sub' => $this->timeStamp($ticket->created_at),
            ],
            [
                'key' => 'updated',
                'label' => 'Last activity',
                'value' => $this->dateStamp($lastActivity),
                'sub' => $this->timeStamp($lastActivity),
            ],
            [
                'key' => 'assignee',
                'label' => 'Handled by',
                'value' => $this->userName($ticket->assignee) ?? 'Support Team',
                'sub' => $ticket->assignee ? 'Assigned agent' : 'gyms.software support',
            ],
            [
                'key' => 'response',
                'label' => 'Avg. response time',
                'value' => $response ?? 'Awaiting first reply',
                'sub' => $staffReplies === 1
                    ? '1 support reply'
                    : $staffReplies.' support replies',
            ],
            [
                'key' => 'attachments',
                'label' => 'Attachments',
                'value' => $attachmentCount === 1 ? '1 file' : $attachmentCount.' files',
                'sub' => 'Across the conversation',
            ],
        ];
    }

    /**
     * Average gap between a message from the gym and the support reply that
     * answered it. Null until support has replied at least once.
     *
     * @param  \Illuminate\Support\Collection<int, SupportTicketMessage>  $messages
     */
    private function averageResponseTime($messages): ?string
    {
        $gapSeconds = [];
        $pendingSince = null;

        foreach ($messages as $message) {
            if (! $message->created_at) {
                continue;
            }

            if ($message->isStaffReply()) {
                if ($pendingSince !== null) {
                    $gapSeconds[] = max(0, $message->created_at->getTimestamp() - $pendingSince->getTimestamp());
                    $pendingSince = null;
                }

                continue;
            }

            $pendingSince ??= $message->created_at;
        }

        if ($gapSeconds === []) {
            return null;
        }

        return $this->humanDuration((int) round(array_sum($gapSeconds) / count($gapSeconds)));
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
     * @return array<string, mixed>
     */
    private function message(SupportTicketMessage $message, SupportTicket $ticket): array
    {
        $isStaff = $message->isStaffReply();
        $name = $isStaff
            ? ($this->userName($message->user) ?? 'Support Team')
            : ($this->userName($message->user)
                ?? $this->userName($ticket->requester)
                ?? 'Gym Owner');

        return [
            'id' => (int) $message->id,
            'is_staff' => $isStaff,
            'author' => [
                'name' => $name,
                'initials' => $this->initials($name, $isStaff ? 'ST' : 'GO'),
                'role' => $isStaff ? 'Support' : 'Gym Owner',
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
            if (! is_array($attachment)) {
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
     * @return array<int, array<string, mixed>>
     */
    private function details(SupportTicket $ticket): array
    {
        $rows = [
            ['label' => 'Ticket ID', 'value' => '#'.$ticket->id],
            [
                'label' => 'Status',
                'badge' => $this->badge(
                    SupportTicket::normalizeStatus($ticket->status),
                    self::STATUS_LABELS,
                    self::STATUS_TONES,
                ),
            ],
            [
                'label' => 'Priority',
                'badge' => $this->badge((string) $ticket->priority, [], self::PRIORITY_TONES, true),
            ],
            [
                'label' => 'Category',
                'value' => self::CATEGORY_LABELS[(string) $ticket->category] ?? ucfirst((string) $ticket->category),
            ],
            [
                'label' => 'Impact',
                'value' => self::IMPACT_LABELS[(string) $ticket->impact_level]
                    ?? ucfirst(str_replace('_', ' ', (string) ($ticket->impact_level ?: 'Not specified'))),
            ],
            ['label' => 'Raised by', 'value' => $this->userName($ticket->requester) ?? $this->userName($ticket->creator) ?? '—'],
            ['label' => 'Email updates', 'value' => $ticket->notify_via_email ? 'On' : 'Off'],
            ['label' => 'Created', 'value' => $this->stamp($ticket->created_at)],
            ['label' => 'Last updated', 'value' => $this->stamp($ticket->last_reply_at ?? $ticket->updated_at)],
        ];

        if ($ticket->gym_location_id) {
            $rows[] = ['label' => 'Gym location', 'value' => 'Location #'.$ticket->gym_location_id];
        }

        if ($ticket->closed_at) {
            $rows[] = [
                'label' => 'Closed',
                'value' => trim($this->stamp($ticket->closed_at).($this->userName($ticket->closer) ? ' by '.$this->userName($ticket->closer) : '')),
            ];
        }

        return $rows;
    }

    /**
     * Real events only: creation, every reply, and the close if there is one.
     * Newest first, capped so the card stays a card.
     *
     * @param  \Illuminate\Support\Collection<int, SupportTicketMessage>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function activity(SupportTicket $ticket, $messages): array
    {
        $events = [[
            'key' => 'created',
            'title' => 'Ticket created',
            'by' => $this->userName($ticket->creator) ?? $this->userName($ticket->requester),
            'when' => $this->stamp($ticket->created_at),
            'tone' => 'info',
            '_at' => $ticket->created_at?->getTimestamp() ?? 0,
        ]];

        foreach ($messages as $index => $message) {
            if ($index === 0 && ! $message->isStaffReply()) {
                // The opening message is the ticket itself.
                continue;
            }

            $isStaff = $message->isStaffReply();
            $events[] = [
                'key' => 'message-'.$message->id,
                'title' => $isStaff ? 'Support replied' : 'You replied',
                'by' => $isStaff
                    ? ($this->userName($message->user) ?? 'Support Team')
                    : ($this->userName($message->user) ?? 'Gym Owner'),
                'when' => $this->stamp($message->created_at),
                'tone' => $isStaff ? 'good' : 'muted',
                '_at' => $message->created_at?->getTimestamp() ?? 0,
            ];
        }

        if ($ticket->closed_at) {
            $events[] = [
                'key' => 'closed',
                'title' => 'Ticket closed',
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
        }, array_slice($events, 0, 8));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function otherOpenTickets(User $viewer, SupportTicket $ticket): array
    {
        return SupportTicket::query()
            ->platformSupport()
            ->forOwner($viewer)
            ->whereKeyNot($ticket->id)
            ->where('status', '!=', SupportTicket::STATUS_CLOSED)
            ->orderByDesc('updated_at')
            ->limit(4)
            ->get(['id', 'subject', 'status', 'priority', 'updated_at'])
            ->map(fn (SupportTicket $other): array => [
                'id' => (int) $other->id,
                'reference' => '#'.$other->id,
                'subject' => (string) $other->subject,
                'priority' => $this->badge((string) $other->priority, [], self::PRIORITY_TONES, true),
                'updated_relative' => $other->updated_at?->diffForHumans(),
                'url' => route('support-tickets.show', $other),
            ])
            ->all();
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $tones
     * @return array<string, string>
     */
    private function badge(string $key, array $labels, array $tones, bool $ucfirstFallback = false): array
    {
        return [
            'key' => $key,
            'label' => $labels[$key] ?? ($ucfirstFallback ? ucfirst($key) : ucfirst(str_replace('_', ' ', $key))),
            'tone' => $tones[$key] ?? 'muted',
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

    private function initials(string $name, string $fallback): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));
        if ($parts === []) {
            return $fallback;
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
        $initials = mb_strtoupper($first.$last);

        return $initials !== '' ? $initials : $fallback;
    }

    private function stamp(?CarbonInterface $at): ?string
    {
        return $at?->format('d M Y, H:i');
    }

    private function dateStamp(?CarbonInterface $at): ?string
    {
        return $at?->format('d M Y');
    }

    private function timeStamp(?CarbonInterface $at): ?string
    {
        return $at?->format('H:i');
    }
}
