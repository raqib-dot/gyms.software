<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Builds the payload for the React GoCardless member detail page
 * (/gym/payments/gocardless/{profile}).
 *
 * Everything the page shows comes from here: the header, the summary cards,
 * the payments table (filtered server-side), the sidebar details, and which
 * actions are currently possible for this member.
 */
class GoCardlessMemberDetailPayload
{
    private const PER_PAGE_OPTIONS = [10, 25, 50];

    private const STATUS_FILTERS = ['succeeded', 'pending', 'failed', 'refunded'];

    private const RANGES = ['3m', '12m', 'all'];

    private string $currency = 'GBP';

    public function __construct(
        private readonly GoCardlessAdvancedFeaturesService $advancedFeatures,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function build(MemberBillingProfile $profile, array $query): array
    {
        $gym = Gym::find((int) $profile->gym_id);
        $this->currency = strtoupper(trim((string) ($gym?->currency ?: 'GBP')));

        $profile->loadMissing('user:id,gym_id,name,first_name,last_name,email,member_number,photo_path,created_at');

        $membership = Membership::query()
            ->with('membershipPlan:id,name,price,billing_period,billing_interval')
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->latest('start_date')
            ->first();

        $member = $profile->user;
        $state = $this->normalizeQuery($query);
        $latestSettled = $this->latestSettledPayment($profile, $gym);
        $connected = GymPaymentConnection::findForGym((int) $profile->gym_id, 'gocardless', 'connected', latest: true) !== null;

        return [
            'meta' => [
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
                'synced_at' => Carbon::now()->format('H:i'),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'back' => route('gym.payments.gocardless-members.index'),
                'data' => route('gym.payments.gocardless-members.show.data', $profile),
                'export' => route('gym.payments.gocardless-members.show.export', $profile),
                'refund' => route('gym.payments.gocardless-members.refund', $profile),
                'pause_subscription' => route('gym.payments.gocardless-members.subscription.pause', $profile),
                'resume_subscription' => route('gym.payments.gocardless-members.subscription.resume', $profile),
                'cancel_mandate' => route('gym.payments.gocardless-members.mandate.cancel', $profile),
                'create_instalment_schedule' => route('gym.payments.gocardless-members.instalment-schedules.store', $profile),
                'send_outbound_payment' => route('gym.payments.gocardless-members.outbound-payments.store', $profile),
            ],
            'member' => $this->member($profile, $membership),
            'cards' => $this->cards($profile, $membership),
            'details' => $this->details($profile, $membership, $latestSettled),
            'payments' => $this->payments($profile, $state),
            'actions' => $this->actions($profile, $member?->email, $connected),
            'instalment_schedules' => $this->instalmentSchedules($profile),
            'outbound_payments' => $this->outboundPayments($profile),
            'risk' => $this->risk($profile, $latestSettled),
            'query' => $state,
        ];
    }

    /**
     * Rows for the CSV export, honouring the same filters as the table.
     *
     * @param array<string, mixed> $query
     * @return array{header: array<int, string>, rows: array<int, array<int, string>>}
     */
    public function exportRows(MemberBillingProfile $profile, array $query): array
    {
        $gym = Gym::find((int) $profile->gym_id);
        $this->currency = strtoupper(trim((string) ($gym?->currency ?: 'GBP')));

        $state = $this->normalizeQuery($query);

        $rows = $this->filteredPayments($profile, $state)
            ->get()
            ->map(fn (Payment $payment): array => [
                (string) $payment->payment_reference,
                number_format((float) $payment->amount, 2),
                (string) $payment->status,
                (string) ($payment->processed_at?->format('Y-m-d H:i') ?? $payment->scheduled_date?->format('Y-m-d') ?? ''),
                (string) $payment->payment_method_display,
                number_format((float) ($payment->refund_amount ?? 0), 2),
            ])
            ->all();

        return [
            'header' => ['Reference', 'Amount', 'Status', 'Processed', 'Method', 'Refunded amount'],
            'rows' => $rows,
        ];
    }

    // ── Header ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function member(MemberBillingProfile $profile, ?Membership $membership): array
    {
        $member = $profile->user;
        $name = $this->memberName($profile) ?: 'Member';
        $since = $membership?->start_date ?? $member?->created_at;

        return [
            'name' => $name,
            'initials' => $this->initials($name),
            'photo_url' => $member !== null && trim((string) ($member->photo_path ?? '')) !== ''
                ? route('members.photo', $member)
                : null,
            'email' => (string) ($member?->email ?? ''),
            'member_number' => (string) ($member?->member_number ?? ''),
            'member_since' => $since?->format('d M Y'),
            'url' => $member !== null ? route('members.show', $member) : null,
            'edit_url' => $member !== null ? route('members.edit', $member) : null,
        ];
    }

    // ── Summary cards ───────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function cards(MemberBillingProfile $profile, ?Membership $membership): array
    {
        $plan = $membership?->membershipPlan;
        $mandate = $this->mandateBadge($profile);
        $subscription = $this->subscriptionBadge($profile);
        $billedFromMandate = $this->billedFromMandate($profile, $membership);
        $subscriptionCancelled = ! $billedFromMandate
            && ((string) $profile->subscription_status === 'cancelled'
                || in_array((string) $profile->mandate_status, GoCardlessStatusLabels::DEAD_MANDATE_STATUSES, true));
        [$rate, $collections] = $this->successRate($profile);

        return [
            [
                'key' => 'plan',
                'label' => 'Plan',
                'icon' => 'plan',
                'tone' => 'info',
                'value' => $plan?->name ?? 'No plan',
                'sub' => $plan !== null ? $this->money((float) $plan->price).' / '.$this->periodNoun($plan) : null,
                'link' => $membership !== null
                    ? ['label' => 'View plan', 'href' => route('memberships.show', $membership)]
                    : null,
            ],
            [
                'key' => 'mandate',
                'label' => 'Mandate status',
                'icon' => 'shield',
                'tone' => $mandate['tone'],
                'value' => $mandate['label'],
                'badge' => $mandate,
                'link' => ['label' => 'View mandate', 'href' => '#gcs-mandate'],
            ],
            [
                'key' => 'subscription',
                'label' => 'Subscription',
                'icon' => 'repeat',
                'tone' => $billedFromMandate ? 'muted' : $subscription['tone'],
                'value' => $subscription['label'],
                'sub' => $billedFromMandate ? 'Payments are taken from the mandate on each due date' : null,
                'link' => $membership !== null
                    ? ['label' => 'View membership', 'href' => route('memberships.show', $membership)]
                    : null,
            ],
            $this->nextBillingCard(
                $billedFromMandate ? $membership->next_billing_date : $profile->next_billing_date,
                $subscriptionCancelled,
            ),
            [
                'key' => 'amount',
                'label' => trim($this->periodAdjective($plan).' amount'),
                'icon' => 'amount',
                'tone' => 'info',
                'value' => $subscriptionCancelled || $plan === null ? '—' : $this->money((float) $plan->price),
                'sub' => $subscriptionCancelled
                    ? 'Subscription cancelled'
                    : $this->paymentMethodLabel($membership),
            ],
            $this->healthCard($rate, $collections),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nextBillingCard(?Carbon $date, bool $subscriptionCancelled): array
    {
        $card = [
            'key' => 'next-billing',
            'label' => 'Next billing',
            'icon' => 'calendar',
            'tone' => 'info',
        ];

        if ($date === null) {
            return $card + [
                'value' => '—',
                'sub' => $subscriptionCancelled ? 'No upcoming billing' : 'Not scheduled',
            ];
        }

        $days = (int) Carbon::today()->diffInDays($date->copy()->startOfDay(), false);

        return $card + [
            'value' => $date->format('d M Y'),
            'sub' => match (true) {
                $days < 0 => abs($days).($days === -1 ? ' day' : ' days').' overdue',
                $days === 0 => 'Today',
                $days === 1 => 'Tomorrow',
                default => 'In '.$days.' days',
            },
            'sub_tone' => $days < 0 ? 'bad' : null,
        ];
    }

    /**
     * The GoCardless subscription has stopped (the app cancels it when a
     * member moves to a plan with another price or cycle) and the nightly
     * run charges the mandate on the membership's own due date instead. The
     * profile keeps the old subscription as cancelled with no next date, so
     * the page showed no amount and "No upcoming billing" for a member who
     * is charged every period.
     */
    private function billedFromMandate(MemberBillingProfile $profile, ?Membership $membership): bool
    {
        return $membership !== null
            && $membership->status === Membership::STATUS_ACTIVE
            && (bool) $membership->auto_renew
            && trim((string) $profile->provider_subscription_id) !== ''
            && in_array(strtolower(trim((string) $profile->subscription_status)), GoCardlessStatusLabels::ENDED_SUBSCRIPTION_STATUSES, true)
            && in_array((string) $profile->mandate_status, GoCardlessStatusLabels::COLLECTABLE_MANDATE_STATUSES, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function healthCard(?float $rate, int $collections): array
    {
        $card = [
            'key' => 'health',
            'label' => 'Billing health',
            'icon' => 'health',
            'link' => ['label' => 'View payments', 'href' => '#gcs-payments'],
        ];

        if ($rate === null) {
            return $card + ['tone' => 'muted', 'value' => 'No collections yet', 'sub' => null];
        }

        $tone = $rate >= 95 ? 'good' : ($rate >= 80 ? 'warn' : 'bad');

        return $card + [
            'tone' => $tone,
            'value' => $rate >= 95 ? 'Healthy' : 'Needs attention',
            'badge' => ['label' => rtrim(rtrim(number_format($rate, 1), '0'), '.').'% success', 'tone' => $tone],
            'sub' => $collections.($collections === 1 ? ' collection' : ' collections').' in 12 months',
        ];
    }

    // ── Sidebar details ─────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function details(MemberBillingProfile $profile, ?Membership $membership, ?Payment $latestSettled): array
    {
        $plan = $membership?->membershipPlan;
        $start = $membership?->start_date ?? $profile->created_at;

        return [
            'mandate_reference' => trim((string) $profile->provider_mandate_id) !== ''
                ? (string) $profile->provider_mandate_id
                : null,
            'mandate_status' => GoCardlessStatusLabels::mandate($profile->mandate_status),
            'billing_cycle' => $plan !== null ? $this->periodAdjective($plan) : null,
            'start_date' => $start?->format('d M Y'),
            'last_successful_payment' => $profile->last_successful_payment_at?->format('d M Y'),
            'last_failed_payment' => $profile->last_failed_payment_at?->format('d M Y'),
            'retry_status' => $this->retryStatus($latestSettled),
            'payment_method' => $this->paymentMethodLabel($membership),
            'action_required' => (bool) $profile->action_required,
            'action_reason' => $profile->action_required
                ? ucfirst(str_replace('_', ' ', (string) ($profile->action_reason ?: 'Follow up needed')))
                : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function retryStatus(?Payment $latestSettled): array
    {
        if ($latestSettled === null) {
            return ['label' => 'No retries', 'tone' => 'good'];
        }

        $retries = (int) ($latestSettled->retry_count ?? 0);

        if ($latestSettled->isFailed()) {
            return $latestSettled->canBeRetried()
                ? ['label' => 'Retry available', 'tone' => 'warn']
                : ['label' => $retries > 0 ? 'Retries used up' : 'No retry allowed', 'tone' => 'bad'];
        }

        if ($retries > 0) {
            return ['label' => 'Paid after '.$retries.($retries === 1 ? ' retry' : ' retries'), 'tone' => 'warn'];
        }

        return ['label' => 'No retries', 'tone' => 'good'];
    }

    // ── Payments table ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function payments(MemberBillingProfile $profile, array $state): array
    {
        $payments = $this->filteredPayments($profile, $state)
            ->paginate($state['per_page'], ['*'], 'page', $state['page']);

        return [
            'rows' => $payments->getCollection()
                ->map(fn (Payment $payment): array => $this->paymentRow($payment))
                ->all(),
            'pagination' => [
                'page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'total' => $payments->total(),
                'from' => (int) ($payments->firstItem() ?? 0),
                'to' => (int) ($payments->lastItem() ?? 0),
                'per_page' => $payments->perPage(),
                'per_page_options' => self::PER_PAGE_OPTIONS,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function filteredPayments(MemberBillingProfile $profile, array $state): Builder
    {
        $query = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless');

        if ($state['range'] !== 'all') {
            $cutoff = Carbon::today()->subMonths($state['range'] === '3m' ? 3 : 12);
            $query->whereRaw('COALESCE(processed_at, scheduled_date, created_at) >= ?', [$cutoff->toDateTimeString()]);
        }

        if ($state['search'] !== '') {
            $search = $state['search'];
            $query->where(function (Builder $inner) use ($search): void {
                $inner->where('payment_reference', 'like', '%'.$search.'%')
                    ->orWhere('provider_payment_id', 'like', '%'.$search.'%');
            });
        }

        if ($state['statuses'] !== []) {
            $query->whereIn('status', $state['statuses']);
        }

        return $query
            ->orderByRaw('COALESCE(processed_at, scheduled_date, created_at) DESC')
            ->orderByDesc('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentRow(Payment $payment): array
    {
        $status = (string) $payment->status;
        $refunded = (float) ($payment->refund_amount ?? 0);

        return [
            'id' => (int) $payment->id,
            'reference' => (string) $payment->payment_reference,
            'amount' => $this->money((float) $payment->amount),
            'amount_note' => $status === 'succeeded' && $refunded > 0
                ? $this->money($refunded).' refunded'
                : null,
            'status' => [
                'label' => match ($status) {
                    'succeeded' => 'Succeeded',
                    'failed' => 'Failed',
                    'refunded' => 'Refunded',
                    'pending' => 'Pending',
                    default => ucfirst(str_replace('_', ' ', $status)),
                },
                'tone' => match ($status) {
                    'succeeded' => 'good',
                    'failed' => 'bad',
                    'pending' => 'warn',
                    default => 'muted',
                },
            ],
            // GoCardless's own view of the collection, next to ours.
            'gocardless_status' => GoCardlessStatusLabels::payment($payment),
            'instalment_schedule_id' => data_get($payment->metadata, 'provider_instalment_schedule_id') ?: null,
            'processed' => $payment->processed_at?->format('d M Y, H:i')
                ?? ($payment->scheduled_date !== null ? 'Scheduled '.$payment->scheduled_date->format('d M Y') : 'Pending'),
            'method' => (string) $payment->payment_method_display,
            'url' => route('payments.show', $payment),
        ];
    }

    // ── Instalment plans & outbound payments ────────────────────────────────

    /**
     * Instalment plans kept on the profile, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function instalmentSchedules(MemberBillingProfile $profile): array
    {
        $schedules = data_get($profile->metadata, 'instalment_schedules', []);
        if (! is_array($schedules)) {
            return [];
        }

        return collect($schedules)
            ->filter(fn ($entry): bool => is_array($entry) && trim((string) ($entry['id'] ?? '')) !== '')
            ->sortByDesc(fn (array $entry): string => (string) ($entry['created_at'] ?? ''))
            ->map(function (array $entry) use ($profile): array {
                $count = (int) ($entry['instalment_count'] ?? 0);
                $interval = max(1, (int) ($entry['interval'] ?? 1));
                $unit = (string) ($entry['interval_unit'] ?? 'monthly') === 'weekly' ? 'week' : 'month';

                return [
                    'id' => (string) $entry['id'],
                    'name' => (string) ($entry['name'] ?? 'Instalment plan'),
                    'status' => GoCardlessStatusLabels::instalmentSchedule($entry['status'] ?? null),
                    'status_reason' => ($entry['status_reason'] ?? null) ?: null,
                    'total' => $this->scheduleTotal($entry),
                    'count' => $count,
                    'cadence' => $interval === 1
                        ? 'Every '.$unit
                        : 'Every '.$interval.' '.str($unit)->plural(),
                    'start_date' => $this->dateLabel($entry['start_date'] ?? null),
                    'created_by' => ($entry['created_by_name'] ?? null) ?: null,
                    'created_at' => $this->dateLabel($entry['created_at'] ?? null),
                    'can_cancel' => GoCardlessInstalmentScheduleService::isCancellable($entry),
                    'cancel_url' => route('gym.payments.gocardless-members.instalment-schedules.cancel', [
                        'profile' => $profile,
                        'schedule' => (string) $entry['id'],
                    ]),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * A plan's total in the currency it collects in. For a while plans were
     * set up in the mandate's currency when it differed from the gym's, and
     * showing them with the gym's symbol hid that from staff.
     *
     * @param array<string, mixed> $entry
     */
    private function scheduleTotal(array $entry): string
    {
        $minor = (int) ($entry['total_amount_minor'] ?? 0);
        $currency = strtoupper(trim((string) ($entry['currency'] ?? '')));

        if (preg_match('/^[A-Z]{3}$/', $currency) === 1 && $currency !== $this->currency) {
            return PlatformCurrency::formatMinor($minor, $currency);
        }

        return $this->money($minor / 100);
    }

    /**
     * Money sent to the member through GoCardless Outbound Payments, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function outboundPayments(MemberBillingProfile $profile): array
    {
        $payments = data_get($profile->metadata, 'outbound_payments', []);
        if (! is_array($payments)) {
            return [];
        }

        return collect($payments)
            ->filter(fn ($entry): bool => is_array($entry) && trim((string) ($entry['id'] ?? '')) !== '')
            ->sortByDesc(fn (array $entry): string => (string) ($entry['created_at'] ?? ''))
            ->map(fn (array $entry): array => [
                'id' => (string) $entry['id'],
                'amount' => $this->outboundAmount($entry),
                'description' => (string) ($entry['description'] ?? ''),
                'reference' => ($entry['reference'] ?? null) ?: null,
                'status' => GoCardlessStatusLabels::outboundPayment($entry['status'] ?? null),
                'awaiting_approval' => (string) ($entry['status'] ?? '') === 'pending_approval',
                'status_reason' => ($entry['status_reason'] ?? null) ?: null,
                'created_by' => ($entry['created_by_name'] ?? null) ?: null,
                'created_at' => $this->dateLabel($entry['created_at'] ?? null),
                'can_cancel' => GoCardlessMemberOutboundPaymentService::isCancellable($entry),
                'cancel_url' => route('gym.payments.gocardless-members.outbound-payments.cancel', [
                    'profile' => $profile,
                    'outbound' => (string) $entry['id'],
                ]),
            ])
            ->values()
            ->all();
    }

    /**
     * An outbound payment in the currency it was sent in. They always leave
     * in pounds, so the gym's own symbol is wrong at a gym in another currency.
     *
     * @param array<string, mixed> $entry
     */
    private function outboundAmount(array $entry): string
    {
        $minor = (int) ($entry['amount_minor'] ?? 0);
        $currency = strtoupper(trim((string) ($entry['currency'] ?? '')));

        if (preg_match('/^[A-Z]{3}$/', $currency) === 1 && $currency !== $this->currency) {
            return PlatformCurrency::formatMinor($minor, $currency);
        }

        return $this->money($minor / 100);
    }

    private function dateLabel(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('d M Y');
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Actions & risk ──────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function actions(MemberBillingProfile $profile, ?string $email, bool $connected): array
    {
        $subscriptionStatus = strtolower(trim((string) $profile->subscription_status));
        $mandateStatus = strtolower(trim((string) $profile->mandate_status));
        $hasSubscription = trim((string) $profile->provider_subscription_id) !== '';
        $hasMandate = trim((string) $profile->provider_mandate_id) !== '';
        $outboundEnabled = $this->advancedFeatures->isOutboundPaymentsEnabled();
        $outboundBlockedReason = GoCardlessMemberOutboundPaymentService::blockedReasonForCurrency($this->currency);

        return [
            'history_url' => route('payments.index', array_filter([
                'search' => $email,
                'provider' => 'gocardless',
            ])),
            'refundable' => $this->refundablePayments($profile),
            'connected' => $connected,
            'subscription' => [
                'can_pause' => $connected && $hasSubscription && $subscriptionStatus === 'active',
                'can_resume' => $connected && $hasSubscription && $subscriptionStatus === 'paused',
            ],
            'mandate' => [
                'can_cancel' => $connected && $hasMandate
                    && ! in_array($mandateStatus, GoCardlessStatusLabels::DEAD_MANDATE_STATUSES, true),
            ],
            'instalments' => [
                'can_create' => $connected && $hasMandate
                    && in_array($mandateStatus, GoCardlessStatusLabels::COLLECTABLE_MANDATE_STATUSES, true),
                'min_count' => GoCardlessInstalmentScheduleService::MIN_INSTALMENTS,
                'max_count' => GoCardlessInstalmentScheduleService::MAX_INSTALMENTS,
                'min_start_date' => Carbon::today()->toDateString(),
            ],
            'outbound' => [
                'enabled' => $outboundEnabled,
                'can_send' => $outboundEnabled && $connected && $hasMandate && $outboundBlockedReason === null,
                'blocked_reason' => $outboundBlockedReason,
                'max_reference_length' => GoCardlessMemberOutboundPaymentService::MAX_REFERENCE_LENGTH,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function refundablePayments(MemberBillingProfile $profile): array
    {
        return Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->where('status', 'succeeded')
            ->whereNotNull('provider_payment_id')
            ->where('provider_payment_id', '!=', '')
            ->orderByRaw('COALESCE(processed_at, scheduled_date, created_at) DESC')
            ->orderByDesc('id')
            ->limit(24)
            ->get()
            ->filter(fn (Payment $payment): bool => $payment->canBeRefunded() && (float) $payment->net_amount > 0)
            ->map(fn (Payment $payment): array => [
                'id' => (int) $payment->id,
                'reference' => (string) $payment->payment_reference,
                'available' => $this->money((float) $payment->net_amount),
                'max' => round((float) $payment->net_amount, 2),
                'date' => ($payment->processed_at ?? $payment->scheduled_date ?? $payment->created_at)?->format('d M Y'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function risk(MemberBillingProfile $profile, ?Payment $latestSettled): array
    {
        $mandateStatus = strtolower(trim((string) $profile->mandate_status));

        if ($mandateStatus === 'cancelled') {
            return [
                'tone' => 'bad',
                'title' => 'Mandate cancelled',
                'message' => 'Payments cannot be collected until the member sets up a new mandate.',
            ];
        }

        if (in_array($mandateStatus, GoCardlessStatusLabels::DEAD_MANDATE_STATUSES, true)) {
            return [
                'tone' => 'bad',
                'title' => 'Mandate '.strtolower(GoCardlessStatusLabels::mandate($mandateStatus)['label']),
                'message' => 'Payments cannot be collected until the member sets up a new mandate.',
            ];
        }

        if ($mandateStatus === 'suspended_by_payer') {
            return [
                'tone' => 'warn',
                'title' => 'Mandate suspended by payer',
                'message' => 'The member has asked their bank to pause this mandate. No payments are collected until they lift it.',
            ];
        }

        $currentlyFailing = $profile->last_failed_payment_at !== null
            && ($profile->last_successful_payment_at === null
                || $profile->last_failed_payment_at->gte($profile->last_successful_payment_at));

        if ($currentlyFailing) {
            $retryUrl = $latestSettled !== null && $latestSettled->isFailed() && $latestSettled->canBeRetried()
                ? route('payments.retry', $latestSettled)
                : null;

            return [
                'tone' => 'warn',
                'title' => 'Last collection failed',
                'message' => 'The last payment failed on '.$profile->last_failed_payment_at->format('d M Y').'.',
                'retry_url' => $retryUrl,
            ];
        }

        if ($profile->action_required) {
            return [
                'tone' => 'warn',
                'title' => 'Follow-up needed',
                'message' => ucfirst(str_replace('_', ' ', (string) ($profile->action_reason ?: 'This member needs a manual follow-up.'))),
            ];
        }

        return [
            'tone' => 'good',
            'title' => 'All good',
            'message' => 'No issues detected. No manual follow-up needed.',
        ];
    }

    // ── Shared lookups ──────────────────────────────────────────────────────

    private function latestSettledPayment(MemberBillingProfile $profile, ?Gym $gym): ?Payment
    {
        $payment = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->whereIn('status', ['succeeded', 'failed', 'refunded'])
            ->orderByRaw('COALESCE(processed_at, scheduled_date, created_at) DESC')
            ->orderByDesc('id')
            ->first();

        if ($payment !== null && $gym !== null) {
            $payment->setRelation('gym', $gym);
        }

        return $payment;
    }

    /**
     * Success rate over the last 12 months of settled collections.
     *
     * @return array{0: float|null, 1: int}
     */
    private function successRate(MemberBillingProfile $profile): array
    {
        $counts = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->whereIn('status', ['succeeded', 'refunded', 'failed'])
            ->where('created_at', '>=', Carbon::now()->subMonths(12))
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed, COUNT(*) as total")
            ->first();

        $total = (int) ($counts->total ?? 0);
        if ($total === 0) {
            return [null, 0];
        }

        $failed = (int) ($counts->failed ?? 0);

        return [round((($total - $failed) / $total) * 100, 1), $total];
    }

    // ── Query handling ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function normalizeQuery(array $query): array
    {
        $statuses = $query['statuses'] ?? [];
        if (is_string($statuses)) {
            $statuses = explode(',', $statuses);
        }
        $statuses = array_values(array_intersect(
            array_map(static fn ($value): string => strtolower(trim((string) $value)), array_filter((array) $statuses, 'is_scalar')),
            self::STATUS_FILTERS
        ));

        // Every other filter is a single value. One sent as an array
        // (?search[]=x) is treated as not sent; casting it answered with a 500.
        $query = array_filter($query, 'is_scalar');

        $perPage = (int) ($query['per_page'] ?? 10);

        return [
            'search' => trim((string) ($query['search'] ?? '')),
            'range' => in_array((string) ($query['range'] ?? ''), self::RANGES, true) ? (string) $query['range'] : '12m',
            'statuses' => $statuses,
            'page' => max(1, (int) ($query['page'] ?? 1)),
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 10,
        ];
    }

    // ── Badges & small helpers ──────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    private function mandateBadge(MemberBillingProfile $profile): array
    {
        return GoCardlessStatusLabels::mandate($profile->mandate_status, (bool) $profile->action_required);
    }

    /**
     * @return array<string, string>
     */
    private function subscriptionBadge(MemberBillingProfile $profile): array
    {
        $status = strtolower(trim((string) $profile->subscription_status));

        return match ($status) {
            'active' => ['label' => 'Active', 'tone' => 'good'],
            'paused' => ['label' => 'Paused', 'tone' => 'warn'],
            'cancelled' => ['label' => 'Cancelled', 'tone' => 'bad'],
            'finished' => ['label' => 'Finished', 'tone' => 'muted'],
            '' => ['label' => 'Not set', 'tone' => 'muted'],
            default => ['label' => ucfirst(str_replace('_', ' ', $status)), 'tone' => 'muted'],
        };
    }

    private function paymentMethodLabel(?Membership $membership): string
    {
        $method = strtolower(trim((string) ($membership?->payment_method ?? '')));

        return match ($method) {
            'direct_debit', '' => 'Direct debit',
            'card' => 'Card',
            'cash' => 'Cash',
            'bank_transfer' => 'Bank transfer',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function memberName(MemberBillingProfile $profile): string
    {
        $member = $profile->user;
        if ($member === null) {
            return '';
        }

        $name = trim(trim((string) $member->first_name).' '.trim((string) $member->last_name));

        return $name !== '' ? $name : trim((string) $member->name);
    }

    private function periodNoun(?object $plan): string
    {
        $period = strtolower(trim((string) ($plan?->billing_period ?? '')));
        $interval = max(1, (int) ($plan?->billing_interval ?? 1));

        $noun = match ($period) {
            'monthly', 'month' => 'month',
            'yearly', 'annual', 'annually', 'year' => 'year',
            'weekly', 'week' => 'week',
            'quarterly', 'quarter' => 'quarter',
            'daily', 'day' => 'day',
            default => $period !== '' ? $period : 'month',
        };

        return $interval > 1 ? $interval.' '.str($noun)->plural() : $noun;
    }

    private function periodAdjective(?object $plan): string
    {
        $period = strtolower(trim((string) ($plan?->billing_period ?? '')));

        return match ($period) {
            'monthly', 'month' => 'Monthly',
            'yearly', 'annual', 'annually', 'year' => 'Yearly',
            'weekly', 'week' => 'Weekly',
            'quarterly', 'quarter' => 'Quarterly',
            'daily', 'day' => 'Daily',
            default => 'Monthly',
        };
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
