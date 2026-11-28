<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;

/**
 * Builds the payload for the React payment detail page (/payments/{payment}).
 *
 * One payment, told in full: the headline figures, where the money came from,
 * who paid it, what it was for, and everything that has happened to it since.
 */
class PaymentDetailPayload
{
    private const STATUSES = [
        'succeeded' => 'Succeeded',
        'pending' => 'Pending',
        'processing' => 'Processing',
        'failed' => 'Failed',
        'refunded' => 'Refunded',
        'cancelled' => 'Cancelled',
    ];

    private const STATUS_TONES = [
        'succeeded' => 'good',
        'pending' => 'warn',
        'processing' => 'info',
        'failed' => 'bad',
        'refunded' => 'muted',
        'cancelled' => 'muted',
    ];

    private const PROVIDERS = [
        'stripe' => 'Stripe',
        'gocardless' => 'GoCardless',
        'manual' => 'Manual',
        'tide' => 'Tide',
    ];

    private const METHODS = [
        'card' => 'Card',
        'direct_debit' => 'Direct Debit',
        'cash' => 'Cash',
        'bank_transfer' => 'Bank transfer',
    ];

    /** Reasons the refund form offers. Free text still rides along as "other". */
    private const REFUND_REASONS = [
        'Requested by member',
        'Duplicate payment',
        'Billing error',
        'Membership cancelled',
        'Goodwill gesture',
    ];

    private string $currency = 'GBP';

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, Payment $payment): array
    {
        $this->currency = strtoupper(trim((string) ($payment->currency ?: 'GBP')));

        $payment->loadMissing([
            'user:id,first_name,last_name,email,member_number,photo_path',
            'membership:id,membership_number,user_id,membership_plan_id,status,next_billing_date',
            'membership.membershipPlan:id,name,price,billing_period,billing_interval',
            'transaction:id,transaction_number,receipt_number,status,payment_status',
            'processedBy:id,first_name,last_name',
        ]);

        $refundEntries = $this->refundEntries($payment);
        $isRefundEntry = (bool) data_get($payment->metadata, 'refund_entry', false);
        $permissions = $this->permissions($viewer);

        return [
            'meta' => [
                'reference' => (string) ($payment->payment_reference ?: '#'.$payment->id),
                'provider' => $this->providerLabel($payment),
                'method' => $this->methodLabel($payment),
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
                'is_refund_entry' => $isRefundEntry,
            ],
            'routes' => [
                'index' => route('payments.index'),
                'provider_index' => route('payments.index', ['provider' => $payment->payment_provider]),
                'receipt' => route('payments.receipt', $payment),
                'refund' => route('payments.refund', $payment),
                'retry' => $payment->canBeRetried() ? route('payments.retry', $payment) : null,
                'note' => route('payments.note', $payment),
                'gocardless' => $payment->payment_provider === 'gocardless'
                    ? route('gym.payments.gocardless-members.index', ['search' => $payment->user?->email])
                    : null,
            ],
            'csrf' => csrf_token(),
            'permissions' => $permissions,
            'metrics' => $this->metrics($payment),
            'overview' => $this->overview($payment),
            'member' => $this->member($payment),
            'membership' => $this->membership($payment),
            'details' => $this->details($payment),
            'refund' => $this->refundPanel($payment, $permissions['refund'], $isRefundEntry),
            'refund_entries' => $refundEntries,
            'refund_source' => $this->refundSource($payment, $isRefundEntry),
            'note' => $this->note($payment),
            'timeline' => $this->timeline($payment, $refundEntries),
        ];
    }

    /**
     * @return array<string, bool>
     */
    public function permissions(User $viewer): array
    {
        $manage = $viewer->isGymOwner()
            || $viewer->isSoftwareAdmin()
            || $viewer->hasDashboardCapability('finance.process');

        return [
            'manage' => $manage,
            'refund' => in_array((string) $viewer->role, ['gym_owner', 'gym_admin'], true),
        ];
    }

    // ── Header metrics ──────────────────────────────────────────────────────

    /**
     * The four cards along the top: amount, status, refunded, still refundable.
     *
     * @return array<int, array<string, mixed>>
     */
    private function metrics(Payment $payment): array
    {
        $status = (string) $payment->status;
        $refunded = (float) ($payment->refund_amount ?? 0);
        $available = $payment->canBeRefunded() ? (float) $payment->net_amount : 0.0;

        return [
            [
                'key' => 'amount',
                'label' => 'Amount',
                'value' => $this->money((float) $payment->amount),
                'negative' => (float) $payment->amount < 0,
            ],
            [
                'key' => 'status',
                'label' => 'Status',
                'value' => self::STATUSES[$status] ?? ucfirst($status),
                'tone' => self::STATUS_TONES[$status] ?? 'muted',
                'chip' => $this->statusChip($payment),
            ],
            [
                'key' => 'refunded',
                'label' => 'Total refunded',
                'value' => $this->money($refunded),
            ],
            [
                'key' => 'available',
                'label' => 'Available to refund',
                'value' => $this->money($available),
            ],
        ];
    }

    private function statusChip(Payment $payment): ?string
    {
        return match ((string) $payment->status) {
            'succeeded' => 'Settled',
            'failed' => $payment->canBeRetried() ? 'Retryable' : 'No retries left',
            'pending' => $payment->scheduled_date?->isFuture() ? 'Scheduled' : 'Awaiting collection',
            'processing' => 'With the provider',
            default => null,
        };
    }

    // ── Overview ────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function overview(Payment $payment): array
    {
        $refunded = (float) ($payment->refund_amount ?? 0);

        $chips = [];
        if ($payment->isSuccessful()) {
            $chips[] = ['label' => 'Settled', 'tone' => 'good'];
        }
        if ((string) $payment->status === 'refunded') {
            $chips[] = ['label' => 'Refunded in full', 'tone' => 'muted'];
        } elseif ($refunded > 0) {
            $chips[] = ['label' => 'Partly refunded', 'tone' => 'warn'];
        } else {
            $chips[] = ['label' => 'No refunds', 'tone' => 'muted'];
        }
        if ($payment->is_recurring) {
            $chips[] = ['label' => 'Recurring', 'tone' => 'info'];
        }
        if ((int) $payment->retry_count > 0) {
            $chips[] = [
                'label' => 'Retried '.$payment->retry_count.($payment->retry_count === 1 ? ' time' : ' times'),
                'tone' => 'warn',
            ];
        }

        return [
            'provider_payment_id' => $payment->provider_payment_id ?: null,
            'provider_mandate_id' => $payment->provider_mandate_id ?: null,
            'method' => [
                'key' => (string) $payment->payment_method,
                'label' => $this->methodLabel($payment),
                'brand' => $payment->card_brand ?: null,
                'last_four' => $payment->card_last_four ?: null,
            ],
            'source' => $this->sourceLabel($payment),
            'created' => $this->stamp($payment->created_at),
            'processed' => $this->stamp($payment->processed_at),
            'scheduled' => $payment->scheduled_date?->format('d M Y'),
            'currency' => $this->currency.' ('.$this->symbol().')',
            'chips' => $chips,
            'gocardless' => $this->goCardlessStatus($payment),
            'failure' => $payment->isFailed() ? [
                'reason' => $payment->failure_reason ?: 'No reason given by the provider.',
                'code' => $payment->failure_code ?: null,
                'next_retry' => $this->stamp($payment->next_retry_at),
            ] : null,
        ];
    }

    /**
     * GoCardless's own view of a Direct Debit collection: where the payment
     * is with the bank, the payout it went out in, and each refund's state.
     *
     * @return array<string, mixed>|null
     */
    private function goCardlessStatus(Payment $payment): ?array
    {
        if ((string) $payment->payment_provider !== 'gocardless' || data_get($payment->metadata, 'refund_entry', false)) {
            return null;
        }

        $metadata = is_array($payment->metadata) ? $payment->metadata : [];

        $refunds = [];
        $statuses = is_array($metadata['provider_refund_statuses'] ?? null) ? $metadata['provider_refund_statuses'] : [];
        foreach ((array) ($metadata['refund_events'] ?? []) as $event) {
            $refundId = is_array($event) ? trim((string) ($event['provider_refund_id'] ?? '')) : '';
            if ($refundId === '' || isset($refunds[$refundId])) {
                continue;
            }

            $status = (string) ($statuses[$refundId] ?? ($event['provider_status'] ?? 'created'));
            $refunds[$refundId] = [
                'id' => $refundId,
                'amount' => isset($event['amount']) ? $this->money((float) $event['amount']) : null,
                'when' => $this->stamp($this->parse($event['at'] ?? null)),
                'status' => GoCardlessStatusLabels::refund($status),
            ];
        }
        // Refunds GoCardless reported that were not raised from this app.
        foreach ($statuses as $refundId => $status) {
            $refundId = trim((string) $refundId);
            if ($refundId !== '' && ! isset($refunds[$refundId])) {
                $refunds[$refundId] = [
                    'id' => $refundId,
                    'amount' => null,
                    'when' => null,
                    'status' => GoCardlessStatusLabels::refund((string) $status),
                ];
            }
        }

        $payoutId = trim((string) ($metadata['gocardless_payout_id'] ?? ''));
        $scheduleId = trim((string) ($metadata['provider_instalment_schedule_id'] ?? ''));

        return [
            'status' => GoCardlessStatusLabels::payment($payment)
                ?? ['key' => 'unknown', 'label' => 'Not reported yet', 'tone' => 'muted'],
            'status_at' => $this->stamp($this->parse($metadata['gocardless_status_at'] ?? null)),
            'payout_id' => $payoutId !== '' ? $payoutId : null,
            'instalment_schedule_id' => $scheduleId !== '' ? $scheduleId : null,
            'success_plus_retry' => (bool) ($metadata['success_plus_retry_pending'] ?? false),
            'refunds' => array_values($refunds),
        ];
    }

    private function sourceLabel(Payment $payment): string
    {
        if (data_get($payment->metadata, 'refund_entry', false)) {
            return 'Refund ledger entry';
        }

        if (data_get($payment->metadata, 'collected_at_till', false)) {
            return 'Manual entry';
        }

        return match ((string) $payment->payment_provider) {
            'manual' => 'Manual entry',
            'gocardless' => $payment->is_recurring ? 'Recurring collection' : 'Direct Debit collection',
            'stripe' => 'Online payment',
            default => $payment->transaction_id ? 'Till sale' : 'Payment',
        };
    }

    // ── Member and membership ───────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    private function member(Payment $payment): ?array
    {
        $member = $payment->user;
        if ($member === null) {
            return null;
        }

        $name = trim($member->first_name.' '.$member->last_name);

        return [
            'name' => $name !== '' ? $name : 'Member',
            'email' => $member->email,
            'member_number' => $member->member_number ?: null,
            'initials' => $this->initials($name),
            'photo_url' => trim((string) ($member->photo_path ?? '')) !== ''
                ? route('members.photo', $member)
                : null,
            'url' => route('members.show', $member),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function membership(Payment $payment): ?array
    {
        $membership = $payment->membership;
        if ($membership === null) {
            return null;
        }

        $status = (string) $membership->status;
        $plan = $membership->membershipPlan;

        return [
            'number' => $membership->membership_number ?: '#'.$membership->id,
            'plan' => $plan?->name ?: (data_get($payment->metadata, 'plan_name') ?: 'Membership plan'),
            'status' => [
                'key' => $status,
                'label' => ucfirst($status),
                'tone' => match ($status) {
                    'active' => 'good',
                    'paused' => 'warn',
                    default => 'muted',
                },
            ],
            'next_billing' => $membership->next_billing_date?->format('d M Y'),
            'url' => route('memberships.show', $membership),
        ];
    }

    // ── Metadata card ───────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function details(Payment $payment): array
    {
        $recorder = $payment->processedBy;
        $recorderName = $recorder ? trim($recorder->first_name.' '.$recorder->last_name) : '';
        $transaction = $payment->transaction;

        return [
            'recorded_by' => $recorderName !== ''
                ? $recorderName
                : 'System ('.$this->providerLabel($payment).')',
            'location' => data_get($payment->metadata, 'collected_at_till', false)
                ? 'Front desk'
                : match ((string) $payment->payment_provider) {
                    'manual' => 'In person',
                    'stripe', 'gocardless' => 'Online',
                    default => $this->providerLabel($payment),
                },
            'transaction_number' => $transaction?->transaction_number ?: null,
            'receipt_number' => $transaction?->receipt_number
                ?: ($transaction?->transaction_number ?: 'R-'.$payment->uuid),
            'idempotency_key' => $payment->idempotency_key ?: null,
        ];
    }

    // ── Refunds ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function refundPanel(Payment $payment, bool $canRefund, bool $isRefundEntry): array
    {
        $isGoCardless = (string) $payment->payment_provider === 'gocardless';
        $available = $payment->canBeRefunded() ? round((float) $payment->net_amount, 2) : 0.0;

        $blocked = null;
        if ($isRefundEntry) {
            $blocked = 'This row is a refund ledger entry, so there is nothing further to refund.';
        } elseif (! $isGoCardless) {
            $blocked = 'Refunds from this screen are currently enabled for GoCardless payments.';
        } elseif (! $payment->canBeRefunded()) {
            $blocked = 'This payment is not refundable from this screen.';
        } elseif (! $canRefund) {
            $blocked = 'Only gym owners and gym admins can process refunds.';
        } elseif ($available <= 0) {
            $blocked = 'The full amount has already been refunded.';
        }

        return [
            'can' => $blocked === null,
            'blocked_reason' => $blocked,
            'blocked_tone' => $isRefundEntry || $isGoCardless ? 'muted' : 'warn',
            'available' => $available,
            'available_formatted' => $this->money($available),
            'reasons' => self::REFUND_REASONS,
            'provider_refund_ids' => $this->providerRefundIds($payment),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function refundEntries(Payment $payment): array
    {
        return Payment::query()
            ->where('gym_id', (int) $payment->gym_id)
            ->where('metadata->refund_entry', true)
            ->where('metadata->refund_for_payment_id', (int) $payment->id)
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Payment $entry): array => [
                'id' => (int) $entry->id,
                'reference' => (string) $entry->payment_reference,
                'amount' => $this->money((float) $entry->amount),
                'reason' => $entry->refund_reason ?: null,
                'processed' => $this->stamp($entry->processed_at),
                'processed_at' => $entry->processed_at?->toIso8601String(),
                'url' => route('payments.show', $entry),
            ])
            ->all();
    }

    /**
     * Where a refund ledger entry points back to.
     *
     * @return array<string, string>|null
     */
    private function refundSource(Payment $payment, bool $isRefundEntry): ?array
    {
        if (! $isRefundEntry) {
            return null;
        }

        $sourceId = (int) data_get($payment->metadata, 'refund_for_payment_id', 0);
        if ($sourceId <= 0) {
            return null;
        }

        $source = Payment::query()
            ->where('gym_id', (int) $payment->gym_id)
            ->where('id', $sourceId)
            ->first();

        if ($source === null) {
            return null;
        }

        return [
            'reference' => (string) ($source->payment_reference ?: '#'.$source->id),
            'url' => route('payments.show', $source),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function providerRefundIds(Payment $payment): array
    {
        $ids = data_get($payment->metadata, 'provider_refund_ids', []);
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($value): string => trim((string) $value),
            $ids
        ))));
    }

    // ── Note ────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function note(Payment $payment): array
    {
        $updatedById = (int) data_get($payment->metadata, 'note_updated_by', 0);
        $updatedBy = $updatedById > 0
            ? User::query()->where('id', $updatedById)->first(['id', 'first_name', 'last_name'])
            : null;
        $updatedAt = data_get($payment->metadata, 'note_updated_at');

        return [
            'text' => is_string($payment->notes) && trim($payment->notes) !== '' ? $payment->notes : null,
            'updated_by' => $updatedBy ? trim($updatedBy->first_name.' '.$updatedBy->last_name) : null,
            'updated_at' => is_string($updatedAt) ? $this->stamp($this->parse($updatedAt)) : null,
        ];
    }

    // ── Timeline ────────────────────────────────────────────────────────────

    /**
     * Everything that has happened to this payment, oldest first, built from
     * the fields the row actually carries — nothing is invented.
     *
     * @param  array<int, array<string, mixed>>  $refundEntries
     * @return array<int, array<string, mixed>>
     */
    private function timeline(Payment $payment, array $refundEntries): array
    {
        $events = [];
        $created = $payment->created_at;

        $events[] = $this->event($created, 0, 'created', 'Payment created', match (true) {
            (bool) data_get($payment->metadata, 'refund_entry', false) => 'Refund ledger entry was created.',
            (string) $payment->payment_method === 'cash' => 'Manual cash payment was created.',
            (string) $payment->payment_method === 'direct_debit' => 'Direct Debit collection was created.',
            default => ucfirst($this->methodLabel($payment)).' payment was created.',
        }, 'info');

        if ($payment->scheduled_date) {
            $events[] = $this->event($created, 1, 'scheduled', 'Collection scheduled',
                'Due to be collected on '.$payment->scheduled_date->format('d M Y').'.', 'info');
        }

        if ($payment->membership_id && $payment->membership) {
            $number = $payment->membership->membership_number ?: '#'.$payment->membership->id;
            $plan = $payment->membership->membershipPlan?->name;
            $events[] = $this->event($created, 2, 'membership', 'Membership linked',
                'Linked to membership '.$number.($plan ? ' ('.$plan.')' : '').'.', 'link');
        }

        if ($payment->processed_at && in_array((string) $payment->status, ['succeeded', 'refunded'], true)) {
            $events[] = $this->event($payment->processed_at, 3, 'succeeded', 'Payment marked as succeeded',
                'Payment was recorded as successful and settled.', 'good');
        }

        if ($payment->isFailed()) {
            $events[] = $this->event($payment->updated_at, 3, 'failed', 'Payment failed',
                $payment->failure_reason ?: 'The provider did not give a reason.', 'bad');

            if ($payment->next_retry_at) {
                $events[] = $this->event($payment->next_retry_at, 4, 'retry', 'Retry scheduled',
                    'Attempt '.((int) $payment->retry_count + 1).' is due on '.$payment->next_retry_at->format('d M Y').'.', 'warn');
            }
        }

        if ((string) $payment->status === 'cancelled') {
            $events[] = $this->event($payment->updated_at, 3, 'cancelled', 'Payment cancelled', null, 'muted');
        }

        if (is_string($payment->notes) && trim($payment->notes) !== '') {
            $noteAt = $this->parse(data_get($payment->metadata, 'note_updated_at')) ?? $created;
            $events[] = $this->event($noteAt, 5, 'note', 'Note added',
                'An internal note was recorded on this payment.', 'note');
        }

        foreach (array_reverse($refundEntries) as $entry) {
            $at = $this->parse($entry['processed_at'] ?? null) ?? $payment->refunded_at ?? $payment->updated_at;
            $events[] = $this->event($at, 6, 'refund', 'Refund processed',
                $entry['amount'].' was refunded'.($entry['reason'] ? ' — '.$entry['reason'] : '').'.', 'refund');
        }

        if ($payment->isRefunded() && $payment->refunded_at) {
            $events[] = $this->event($payment->refunded_at, 7, 'refunded', 'Refunded in full',
                'The full amount has been returned to the member.', 'muted');
        }

        usort($events, static function (array $a, array $b): int {
            return [$a['_sort'], $a['_order']] <=> [$b['_sort'], $b['_order']];
        });

        return array_map(static function (array $event): array {
            unset($event['_sort'], $event['_order']);

            return $event;
        }, $events);
    }

    /**
     * @return array<string, mixed>
     */
    private function event(?Carbon $at, int $order, string $key, string $title, ?string $detail, string $tone): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'detail' => $detail,
            'when' => $this->stamp($at),
            'tone' => $tone,
            '_sort' => $at?->getTimestamp() ?? 0,
            '_order' => $order,
        ];
    }

    // ── Small helpers ───────────────────────────────────────────────────────

    private function providerLabel(Payment $payment): string
    {
        $provider = (string) $payment->payment_provider;

        return self::PROVIDERS[$provider] ?? ucfirst($provider);
    }

    private function methodLabel(Payment $payment): string
    {
        $method = (string) $payment->payment_method;

        return self::METHODS[$method] ?? ucfirst(str_replace('_', ' ', $method));
    }

    private function stamp(?Carbon $at): ?string
    {
        return $at?->format('d M Y, H:i:s');
    }

    private function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function money(float $amount): string
    {
        $formatted = $this->symbol().number_format(abs($amount), 2);

        return $amount < 0 ? '-'.$formatted : $formatted;
    }

    private function symbol(): string
    {
        return match ($this->currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $this->currency.' ',
        };
    }

    private function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));

        if ($parts === []) {
            return '—';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
