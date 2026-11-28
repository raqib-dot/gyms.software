<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Payment;
use App\Models\User;
use App\Support\Payments\GymPaymentMethods;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds the payload for the React payments ledger (/payments).
 *
 * Everything is scoped to one gym. The controller applies the gym timezone
 * before calling in, so "Today" here means today at the front desk.
 */
class PaymentsLedgerPayload
{
    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    /** Statuses a payment can sit on, in the order the dropdown lists them. */
    private const STATUSES = [
        'succeeded' => 'Succeeded',
        'pending' => 'Pending',
        'processing' => 'Processing',
        'failed' => 'Failed',
        'refunded' => 'Refunded',
        'cancelled' => 'Cancelled',
    ];

    /** How each status reads on the row, and which colour it takes. */
    private const STATUS_TONES = [
        'succeeded' => 'good',
        'pending' => 'warn',
        'processing' => 'info',
        'failed' => 'bad',
        'refunded' => 'muted',
        'cancelled' => 'muted',
    ];

    /** Providers that can appear on a row. */
    private const PROVIDERS = [
        'stripe' => 'Stripe',
        'gocardless' => 'GoCardless',
        'manual' => 'Cash at the till',
        'tide' => 'Tide',
    ];

    /** Ways the money actually arrived. */
    private const METHODS = [
        'card' => 'Card',
        'direct_debit' => 'Direct Debit',
        'cash' => 'Cash',
        'bank_transfer' => 'Bank transfer',
    ];

    private const SORTS = [
        'newest' => 'Newest first',
        'oldest' => 'Oldest first',
        'amount_desc' => 'Largest amount',
        'amount_asc' => 'Smallest amount',
        'due_asc' => 'Due soonest',
    ];

    /**
     * Failure buckets, matched against the provider's reason text in order.
     * The first hit wins, so put the specific words above the loose ones.
     *
     * @var array<string, array<int, string>>
     */
    private const FAILURE_BUCKETS = [
        'Insufficient funds' => ['insufficient', 'no funds', 'not enough'],
        'Card declined' => ['declined', 'do not honour', 'do not honor', 'card_declined', 'generic_decline'],
        'Expired card' => ['expired'],
        'Incorrect details' => ['incorrect', 'invalid', 'wrong', 'cvc', 'postcode', 'zip'],
        'Mandate cancelled' => ['mandate', 'cancelled by', 'revoked'],
        'Account closed' => ['closed', 'account not found', 'no account'],
    ];

    /** Ranges the health and failure cards offer. */
    private const LOOKBACK_RANGES = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

    /** Ranges the upcoming collections card offers. */
    private const LOOKAHEAD_RANGES = [7 => 'Next 7 days', 14 => 'Next 14 days', 30 => 'Next 30 days'];

    private const DEFAULT_LOOKBACK = 30;

    private const DEFAULT_LOOKAHEAD = 7;

    /** Rows on the recent activity card. */
    private const ACTIVITY_LIMIT = 8;

    /** Success rate at or above this counts as a healthy provider. */
    private const HEALTHY_RATE = 90.0;

    /** Below this a provider is called out as having trouble. */
    private const WATCH_RATE = 75.0;

    private string $currency = 'GBP';

    public function __construct(
        private readonly GymPaymentMethods $paymentMethods,
    ) {}

    /**
     * The full first-paint payload.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(User $viewer, array $query = []): array
    {
        $gym = $this->gym($viewer);
        $gymId = (int) $gym->id;

        return [
            'meta' => [
                'title' => 'Payments',
                'subtitle' => 'Membership billing, card payments and Direct Debit collections in one ledger.',
                'gym_name' => $gym->name,
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
            ],
            'routes' => [
                'index' => route('payments.index'),
                'data' => route('payments.data'),
                'insights' => route('payments.insights'),
                'collect' => route('payments.collect'),
                'collectable_members' => route('payments.collectable-members'),
                'methods' => route('payments.methods'),
                'members' => route('members.index'),
                'gocardless' => route('gym.payments.gocardless-members.index'),
                'stripe_settings' => route('settings.payments'),
            ],
            'csrf' => csrf_token(),
            'permissions' => $this->permissions($viewer),
            'options' => [
                'statuses' => $this->options(self::STATUSES),
                'providers' => $this->options(self::PROVIDERS),
                'methods' => $this->options(self::METHODS),
                'sorts' => $this->options(self::SORTS),
                'per_page' => self::PER_PAGE_OPTIONS,
                'views' => $this->views(),
                'lookback' => $this->rangeOptions(self::LOOKBACK_RANGES),
                'lookahead' => $this->rangeOptions(self::LOOKAHEAD_RANGES),
            ],
            'methods' => $this->methods($gym),
            'metrics' => $this->metrics($gymId),
            'providers' => $this->providerPerformance($gym),
            'board' => $this->table($viewer, $query),
            'insights' => $this->insights($viewer, $query),
        ];
    }

    /**
     * The slice a filter, sort or page change needs. The metric tiles and the
     * provider strip are gym-wide and do not move with the filters, so they are
     * deliberately left out.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function table(User $viewer, array $query = []): array
    {
        $gym = $this->gym($viewer);
        $filters = $this->normalizeFilters($query);
        $page = $this->paginate((int) $gym->id, $filters);

        return [
            'filters' => $filters,
            'payments' => $this->rows($page, $viewer),
            'pagination' => $this->pagination($page),
            'totals' => $this->filteredTotals((int) $gym->id, $filters),
        ];
    }

    /**
     * The four cards along the bottom. Each carries its own range, so changing
     * one dropdown does not disturb the others.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function insights(User $viewer, array $query = []): array
    {
        $gym = $this->gym($viewer);
        $gymId = (int) $gym->id;

        $healthDays = $this->pickRange($query['health_range'] ?? null, self::LOOKBACK_RANGES, self::DEFAULT_LOOKBACK);
        $failureDays = $this->pickRange($query['failure_range'] ?? null, self::LOOKBACK_RANGES, self::DEFAULT_LOOKBACK);
        $upcomingDays = $this->pickRange($query['upcoming_range'] ?? null, self::LOOKAHEAD_RANGES, self::DEFAULT_LOOKAHEAD);

        return [
            'health' => $this->health($gymId, $healthDays),
            'failures' => $this->failureReasons($gymId, $failureDays),
            'upcoming' => $this->upcomingCollections($gymId, $upcomingDays),
            'activity' => $this->recentActivity($gymId),
            'ranges' => [
                'health' => $healthDays,
                'failure' => $failureDays,
                'upcoming' => $upcomingDays,
            ],
        ];
    }

    // ── Payment methods ─────────────────────────────────────────────────────

    /**
     * The three methods with their on/off state, plus whether the provider is
     * actually connected — enabling Stripe with no Stripe account attached is
     * worth saying out loud rather than quietly failing at collection time.
     *
     * @return array<int, array<string, mixed>>
     */
    public function methods(Gym $gym): array
    {
        $connections = $this->connectionStatuses((int) $gym->id);

        return array_map(function (array $method) use ($connections): array {
            $provider = $method['provider'];
            $needsConnection = in_array($method['key'], [GymPaymentMethods::STRIPE, GymPaymentMethods::GOCARDLESS], true);
            $connected = ! $needsConnection || ($connections[$provider] ?? null) === 'active';

            return $method + [
                'requires_connection' => $needsConnection,
                'connected' => $connected,
                'connection_note' => $needsConnection && ! $connected
                    ? sprintf('No %s account is attached to this gym yet.', $method['label'])
                    : null,
            ];
        }, $this->paymentMethods->describe($gym));
    }

    /**
     * @return array<string, string>
     */
    private function connectionStatuses(int $gymId): array
    {
        if (! GymPaymentConnection::storageReady()) {
            return [];
        }

        return GymPaymentConnection::query()
            ->where('gym_id', $gymId)
            ->orderBy('id')
            ->pluck('status', 'provider')
            ->all();
    }

    // ── Metrics ─────────────────────────────────────────────────────────────

    /**
     * The six tiles for this viewer's gym, in the gym's currency.
     *
     * Taking or retrying a payment sends these back with its answer. The page
     * only got them on first load, so the headline totals left out the money
     * staff had just recorded until somebody reloaded.
     *
     * @return array<int, array<string, mixed>>
     */
    public function metricsFor(User $viewer): array
    {
        return $this->metrics((int) $this->gym($viewer)->id);
    }

    /**
     * The six tiles across the top.
     *
     * @return array<int, array<string, mixed>>
     */
    public function metrics(int $gymId): array
    {
        $now = CarbonImmutable::now();
        $base = fn (): Builder => Payment::query()->where('gym_id', $gymId);

        $counts = $base()
            ->selectRaw('status, COUNT(*) as row_count')
            ->groupBy('status')
            ->pluck('row_count', 'status');

        $total = (int) $counts->sum();
        $pending = (int) ($counts['pending'] ?? 0) + (int) ($counts['processing'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $succeeded = (int) ($counts['succeeded'] ?? 0);
        $settled = $succeeded + $failed;

        $collected = $this->netCollected($base()->where('status', 'succeeded'));

        $thisMonth = $this->collectedBetween($gymId, $now->startOfMonth(), $now);
        $lastMonthStart = $now->subMonthNoOverflow()->startOfMonth();
        $lastMonth = $this->collectedBetween($gymId, $lastMonthStart, $lastMonthStart->endOfMonth());

        $recoveryNow = $this->recoveryRate($gymId, $now->startOfMonth(), $now);
        $recoveryBefore = $this->recoveryRate($gymId, $lastMonthStart, $lastMonthStart->endOfMonth());

        return [
            [
                'key' => 'total',
                'label' => 'Total payments',
                'value' => number_format($total),
                'foot' => 'All time',
            ],
            [
                'key' => 'pending',
                'label' => 'Pending',
                'value' => number_format($pending),
                'foot' => $total > 0
                    ? $this->percent($pending / $total * 100).' of all payments'
                    : 'Nothing waiting',
            ],
            [
                'key' => 'failed',
                'label' => 'Failed',
                'value' => number_format($failed),
                'foot' => $total > 0
                    ? $this->percent($failed / $total * 100).' of all payments'
                    : 'Nothing failed',
            ],
            [
                'key' => 'collected',
                'label' => 'Collected',
                'value' => $this->money($collected),
                'foot' => $settled > 0
                    ? $this->percent($succeeded / $settled * 100).' of attempts went through'
                    : 'No attempts yet',
            ],
            [
                'key' => 'month_revenue',
                'label' => 'This month',
                'value' => $this->money($thisMonth),
                'foot' => 'Collected since '.$now->startOfMonth()->format('j M'),
                'delta' => $this->delta($thisMonth, $lastMonth, 'vs last month'),
            ],
            [
                'key' => 'recovery',
                'label' => 'Recovery rate',
                'value' => $recoveryNow['total'] > 0 ? $this->percent($recoveryNow['rate']) : '—',
                'foot' => $recoveryNow['total'] > 0
                    ? sprintf(
                        '%d of %d retried payments went through',
                        $recoveryNow['recovered'],
                        $recoveryNow['total']
                    )
                    : 'Nothing needed retrying',
                'delta' => $recoveryNow['total'] > 0 && $recoveryBefore['total'] > 0
                    ? $this->pointDelta($recoveryNow['rate'], $recoveryBefore['rate'], 'vs last month')
                    : null,
            ],
        ];
    }

    /**
     * How much of what failed at least once has since gone through.
     *
     * @return array{rate: float, recovered: int, total: int}
     */
    private function recoveryRate(int $gymId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $retried = Payment::query()
            ->where('gym_id', $gymId)
            ->where('retry_count', '>', 0)
            ->whereBetween('created_at', [$from, $to]);

        $total = (clone $retried)->count();
        $recovered = (clone $retried)->where('status', 'succeeded')->count();

        return [
            'rate' => $total > 0 ? $recovered / $total * 100 : 0.0,
            'recovered' => $recovered,
            'total' => $total,
        ];
    }

    private function collectedBetween(int $gymId, CarbonImmutable $from, CarbonImmutable $to): float
    {
        return $this->netCollected(
            Payment::query()
                ->where('gym_id', $gymId)
                ->where('status', 'succeeded')
                ->whereBetween('processed_at', [$from, $to])
        );
    }

    /**
     * Money in, less anything given back.
     */
    private function netCollected(Builder $query): float
    {
        $row = $query
            ->selectRaw('COALESCE(SUM(amount), 0) as gross, COALESCE(SUM(refund_amount), 0) as returned')
            ->first();

        return round((float) ($row->gross ?? 0) - (float) ($row->returned ?? 0), 2);
    }

    // ── Provider performance ────────────────────────────────────────────────

    /**
     * Today's takings per method, so a provider having a bad morning is visible
     * before members start ringing up about it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function providerPerformance(Gym $gym): array
    {
        $gymId = (int) $gym->id;
        $today = CarbonImmutable::now()->startOfDay();
        $enabled = $this->paymentMethods->enabledMap($gym);
        $connections = $this->connectionStatuses($gymId);

        $rows = Payment::query()
            ->where('gym_id', $gymId)
            ->where('created_at', '>=', $today)
            ->selectRaw('payment_provider, status, COUNT(*) as row_count, COALESCE(SUM(amount), 0) as gross')
            ->groupBy('payment_provider', 'status')
            ->get();

        $map = [
            GymPaymentMethods::STRIPE => 'stripe',
            GymPaymentMethods::GOCARDLESS => 'gocardless',
            GymPaymentMethods::CASH => 'manual',
        ];

        $labels = [
            GymPaymentMethods::STRIPE => ['Stripe', 'Transactions'],
            GymPaymentMethods::GOCARDLESS => ['GoCardless', 'Collections'],
            GymPaymentMethods::CASH => ['Cash at the till', 'Payments taken'],
        ];

        $performance = [];

        foreach ($map as $methodKey => $provider) {
            $forProvider = $rows->where('payment_provider', $provider);
            $succeededCount = (int) $forProvider->where('status', 'succeeded')->sum('row_count');
            $failedCount = (int) $forProvider->where('status', 'failed')->sum('row_count');
            $volume = (float) $forProvider->where('status', 'succeeded')->sum('gross');
            $settled = $succeededCount + $failedCount;
            $rate = $settled > 0 ? $succeededCount / $settled * 100 : null;

            $performance[] = [
                'key' => $methodKey,
                'provider' => $provider,
                'label' => $labels[$methodKey][0],
                'count_label' => $labels[$methodKey][1],
                'enabled' => (bool) $enabled[$methodKey],
                'connected' => $methodKey === GymPaymentMethods::CASH
                    || ($connections[$provider] ?? null) === 'active',
                'volume' => $this->money($volume),
                'transactions' => $succeededCount + $failedCount,
                'success_rate' => $rate === null ? null : round($rate, 1),
                'success_rate_label' => $rate === null ? '—' : $this->percent($rate),
                'health' => $this->providerHealth($enabled[$methodKey], $rate, $settled),
            ];
        }

        return $performance;
    }

    /**
     * @return array{key: string, label: string}
     */
    private function providerHealth(bool $enabled, ?float $rate, int $settled): array
    {
        if (! $enabled) {
            return ['key' => 'off', 'label' => 'Off'];
        }

        if ($settled === 0 || $rate === null) {
            return ['key' => 'quiet', 'label' => 'Nothing yet today'];
        }

        if ($rate >= self::HEALTHY_RATE) {
            return ['key' => 'healthy', 'label' => 'Healthy'];
        }

        if ($rate >= self::WATCH_RATE) {
            return ['key' => 'watch', 'label' => 'Worth a look'];
        }

        return ['key' => 'poor', 'label' => 'Failing often'];
    }

    // ── Filters and rows ────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeFilters(array $input): array
    {
        $perPage = (int) ($input['per_page'] ?? self::PER_PAGE_OPTIONS[0]);

        return [
            'search' => trim((string) ($input['search'] ?? '')),
            'status' => $this->pick($input['status'] ?? '', array_keys(self::STATUSES)),
            'provider' => $this->pick($input['provider'] ?? '', array_keys(self::PROVIDERS)),
            'method' => $this->pick($input['method'] ?? '', array_keys(self::METHODS)),
            'from' => $this->date($input['from'] ?? ''),
            'to' => $this->date($input['to'] ?? ''),
            'min' => $this->amount($input['min'] ?? ''),
            'max' => $this->amount($input['max'] ?? ''),
            'sort' => $this->pick($input['sort'] ?? '', array_keys(self::SORTS), 'newest'),
            'page' => max(1, (int) ($input['page'] ?? 1)),
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_OPTIONS[0],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(int $gymId, array $filters): Builder
    {
        $query = Payment::query()
            ->where('gym_id', $gymId)
            ->with([
                'user:id,first_name,last_name,email,member_number',
                'membership:id,membership_number,user_id,membership_plan_id',
                'membership.membershipPlan:id,name',
            ]);

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if ($filters['provider'] !== '') {
            $query->where('payment_provider', $filters['provider']);
        }

        if ($filters['method'] !== '') {
            $query->where('payment_method', $filters['method']);
        }

        if ($filters['min'] !== null) {
            $query->where('amount', '>=', $filters['min']);
        }

        if ($filters['max'] !== null) {
            $query->where('amount', '<=', $filters['max']);
        }

        // The date range reads against the day the money was meant to move —
        // the scheduled date when there is one, otherwise when the row was made.
        if ($filters['from'] !== '') {
            $query->whereRaw('COALESCE(scheduled_date, DATE(created_at)) >= ?', [$filters['from']]);
        }

        if ($filters['to'] !== '') {
            $query->whereRaw('COALESCE(scheduled_date, DATE(created_at)) <= ?', [$filters['to']]);
        }

        if ($filters['search'] !== '') {
            $term = '%'.$filters['search'].'%';

            $query->where(function (Builder $scoped) use ($term): void {
                $scoped->where('payment_reference', 'like', $term)
                    ->orWhere('provider_payment_id', 'like', $term)
                    ->orWhere('provider_customer_id', 'like', $term)
                    ->orWhere('provider_mandate_id', 'like', $term)
                    ->orWhereHas('user', function (Builder $user) use ($term): void {
                        $user->where('first_name', 'like', $term)
                            ->orWhere('last_name', 'like', $term)
                            ->orWhere('email', 'like', $term)
                            ->orWhere('member_number', 'like', $term)
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$term]);
                    })
                    ->orWhereHas('membership', function (Builder $membership) use ($term): void {
                        $membership->where('membership_number', 'like', $term);
                    });
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function paginate(int $gymId, array $filters): LengthAwarePaginator
    {
        $query = $this->query($gymId, $filters);

        match ($filters['sort']) {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'amount_desc' => $query->orderByDesc('amount')->orderByDesc('id'),
            'amount_asc' => $query->orderBy('amount')->orderByDesc('id'),
            'due_asc' => $query->orderByRaw('COALESCE(scheduled_date, DATE(created_at)) ASC')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        return $query->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
    }

    /**
     * What the current filter actually adds up to, shown under the table.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, string>
     */
    private function filteredTotals(int $gymId, array $filters): array
    {
        $row = $this->query($gymId, $filters)
            ->selectRaw('COALESCE(SUM(amount), 0) as gross, COALESCE(SUM(refund_amount), 0) as returned')
            ->first();

        $gross = (float) ($row->gross ?? 0);
        $returned = (float) ($row->returned ?? 0);

        return [
            'gross' => $this->money($gross),
            'refunded' => $this->money($returned),
            'net' => $this->money($gross - $returned),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows(LengthAwarePaginator $page, User $viewer): array
    {
        $canRefund = $this->permissions($viewer)['refund'];

        return collect($page->items())
            ->map(fn (Payment $payment): array => $this->row($payment, $canRefund))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Payment $payment, bool $canRefund): array
    {
        $member = $payment->user;
        $name = $member ? trim($member->first_name.' '.$member->last_name) : '';
        $isWalkIn = $member === null;
        $refunded = (float) ($payment->refund_amount ?? 0);
        $status = (string) $payment->status;

        return [
            'id' => (int) $payment->id,
            'reference' => (string) $payment->payment_reference,
            'member_reference' => $member?->member_number ? '#'.$member->member_number : null,
            'member' => [
                'name' => $isWalkIn ? 'Walk-in payment' : ($name !== '' ? $name : 'Member'),
                'email' => $member?->email,
                'initials' => $isWalkIn ? '—' : $this->initials($name),
                'is_walk_in' => $isWalkIn,
            ],
            'plan' => $this->planLabel($payment),
            'amount' => [
                'raw' => round((float) $payment->amount, 2),
                'formatted' => $this->money((float) $payment->amount),
                'refunded' => $refunded > 0 ? $this->money($refunded) : null,
            ],
            'method' => $this->methodCell($payment),
            'provider' => [
                'key' => (string) $payment->payment_provider,
                'label' => self::PROVIDERS[(string) $payment->payment_provider]
                    ?? ucfirst((string) $payment->payment_provider),
            ],
            'status' => [
                'key' => $status,
                'label' => self::STATUSES[$status] ?? ucfirst($status),
                'tone' => self::STATUS_TONES[$status] ?? 'muted',
                'detail' => $this->statusDetail($payment),
            ],
            'dates' => [
                'due' => $payment->scheduled_date?->format('j M Y') ?? $payment->created_at?->format('j M Y'),
                'paid' => $payment->processed_at?->format('j M Y'),
            ],
            'is_recurring' => (bool) $payment->is_recurring,
            'urls' => [
                'view' => route('payments.show', $payment),
                'retry' => $payment->canBeRetried() ? route('payments.retry', $payment) : null,
                'refund' => $canRefund && $payment->canBeRefunded() ? route('payments.show', $payment) : null,
            ],
        ];
    }

    private function planLabel(Payment $payment): string
    {
        $plan = $payment->membership?->membershipPlan?->name;
        if (is_string($plan) && trim($plan) !== '') {
            return $plan;
        }

        $fromMetadata = data_get($payment->metadata, 'plan_name');
        if (is_string($fromMetadata) && trim($fromMetadata) !== '') {
            return $fromMetadata;
        }

        return $payment->transaction_id ? 'Till sale' : '—';
    }

    /**
     * @return array<string, mixed>
     */
    private function methodCell(Payment $payment): array
    {
        $method = (string) $payment->payment_method;
        $lastFour = $payment->card_last_four ? (string) $payment->card_last_four : null;

        if ($lastFour === null && $method === 'direct_debit') {
            $lastFour = $this->mandateTail($payment);
        }

        return [
            'key' => $method,
            'label' => self::METHODS[$method] ?? ucfirst(str_replace('_', ' ', $method)),
            'brand' => $payment->card_brand ? (string) $payment->card_brand : null,
            'last_four' => $lastFour,
        ];
    }

    /**
     * A mandate id is not an account number, but its tail is what staff quote
     * back to a member when checking which Direct Debit is which.
     */
    private function mandateTail(Payment $payment): ?string
    {
        $mandate = (string) ($payment->provider_mandate_id ?? '');

        return strlen($mandate) >= 4 ? substr($mandate, -4) : null;
    }

    /**
     * The small grey line under the status pill.
     */
    private function statusDetail(Payment $payment): ?string
    {
        return match ((string) $payment->status) {
            'failed' => $payment->next_retry_at
                ? 'Retry '.$payment->next_retry_at->format('j M')
                : ($payment->failure_reason ? (string) $payment->failure_reason : 'No retries left'),
            'pending' => $payment->scheduled_date && $payment->scheduled_date->isFuture()
                ? 'Scheduled'
                : 'Awaiting collection',
            'processing' => 'With the provider',
            'succeeded' => (float) ($payment->refund_amount ?? 0) > 0 ? 'Partly refunded' : 'Paid',
            'refunded' => $payment->refunded_at ? 'Refunded '.$payment->refunded_at->format('j M') : 'Refunded',
            default => null,
        };
    }

    // ── Insight cards ───────────────────────────────────────────────────────

    /**
     * The donut: what share of the last N days settled, and what it was worth.
     *
     * @return array<string, mixed>
     */
    private function health(int $gymId, int $days): array
    {
        $from = CarbonImmutable::now()->subDays($days)->startOfDay();

        $rows = Payment::query()
            ->where('gym_id', $gymId)
            ->where('created_at', '>=', $from)
            ->selectRaw('status, COUNT(*) as row_count, COALESCE(SUM(amount), 0) as gross')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $slices = [
            ['key' => 'succeeded', 'label' => 'Succeeded', 'tone' => 'good'],
            ['key' => 'pending', 'label' => 'Pending', 'tone' => 'warn'],
            ['key' => 'failed', 'label' => 'Failed', 'tone' => 'bad'],
        ];

        $totalCount = (int) $rows->sum('row_count');
        $succeeded = (int) ($rows['succeeded']->row_count ?? 0);
        $failed = (int) ($rows['failed']->row_count ?? 0);
        $settled = $succeeded + $failed;

        return [
            'range_days' => $days,
            'range_label' => self::LOOKBACK_RANGES[$days],
            'rate' => $settled > 0 ? round($succeeded / $settled * 100, 1) : null,
            'rate_label' => $settled > 0 ? $this->percent($succeeded / $settled * 100) : '—',
            'total' => $totalCount,
            'slices' => array_map(function (array $slice) use ($rows, $totalCount): array {
                $count = (int) ($rows[$slice['key']]->row_count ?? 0);

                return $slice + [
                    'count' => $count,
                    'amount' => $this->money((float) ($rows[$slice['key']]->gross ?? 0)),
                    'share' => $totalCount > 0 ? round($count / $totalCount * 100, 1) : 0.0,
                ];
            }, $slices),
        ];
    }

    /**
     * Why payments bounced, grouped into buckets staff can act on.
     *
     * @return array<string, mixed>
     */
    private function failureReasons(int $gymId, int $days): array
    {
        $from = CarbonImmutable::now()->subDays($days)->startOfDay();

        $failures = Payment::query()
            ->where('gym_id', $gymId)
            ->where('status', 'failed')
            ->where('created_at', '>=', $from)
            ->get(['failure_reason', 'failure_code', 'amount']);

        $buckets = [];

        foreach ($failures as $failure) {
            $label = $this->bucketFor(
                (string) ($failure->failure_reason ?? ''),
                (string) ($failure->failure_code ?? '')
            );

            $buckets[$label] ??= ['count' => 0, 'amount' => 0.0];
            $buckets[$label]['count']++;
            $buckets[$label]['amount'] += (float) $failure->amount;
        }

        $total = $failures->count();
        uasort($buckets, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'range_days' => $days,
            'range_label' => self::LOOKBACK_RANGES[$days],
            'total' => $total,
            'reasons' => array_map(
                fn (string $label, array $bucket): array => [
                    'label' => $label,
                    'count' => $bucket['count'],
                    'share' => $total > 0 ? round($bucket['count'] / $total * 100) : 0,
                    'share_label' => $total > 0 ? $this->percent($bucket['count'] / $total * 100, 0) : '0%',
                    'amount' => $this->money($bucket['amount']),
                ],
                array_keys($buckets),
                array_values($buckets)
            ),
        ];
    }

    private function bucketFor(string $reason, string $code): string
    {
        $haystack = strtolower(trim($reason.' '.$code));

        if ($haystack === '') {
            return 'Reason not given';
        }

        foreach (self::FAILURE_BUCKETS as $label => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($haystack, $needle)) {
                    return $label;
                }
            }
        }

        return 'Other';
    }

    /**
     * What is due to be taken, day by day.
     *
     * @return array<string, mixed>
     */
    private function upcomingCollections(int $gymId, int $days): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $until = $today->addDays($days);

        $rows = Payment::query()
            ->where('gym_id', $gymId)
            ->whereIn('status', ['pending', 'processing'])
            ->whereNotNull('scheduled_date')
            ->whereBetween('scheduled_date', [$today->toDateString(), $until->toDateString()])
            ->selectRaw('scheduled_date, COUNT(*) as row_count, COALESCE(SUM(amount), 0) as gross')
            ->groupBy('scheduled_date')
            ->orderBy('scheduled_date')
            ->get();

        $peak = (float) $rows->max('gross') ?: 1.0;

        return [
            'range_days' => $days,
            'range_label' => self::LOOKAHEAD_RANGES[$days],
            'total_count' => (int) $rows->sum('row_count'),
            'total_amount' => $this->money((float) $rows->sum('gross')),
            'days' => $rows->map(function ($row) use ($today, $peak): array {
                $date = CarbonImmutable::parse($row->scheduled_date);

                return [
                    'date' => $date->toDateString(),
                    'label' => $date->isSameDay($today) ? 'Today' : $date->format('D, j M'),
                    'count' => (int) $row->row_count,
                    'amount' => $this->money((float) $row->gross),
                    'share' => round((float) $row->gross / $peak * 100, 1),
                ];
            })->all(),
        ];
    }

    /**
     * The last handful of things that happened, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentActivity(int $gymId): array
    {
        return Payment::query()
            ->where('gym_id', $gymId)
            ->with(['user:id,first_name,last_name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_LIMIT)
            ->get()
            ->map(function (Payment $payment): array {
                $member = $payment->user;
                $name = $member ? trim($member->first_name.' '.$member->last_name) : 'Walk-in';
                $status = (string) $payment->status;

                return [
                    'id' => (int) $payment->id,
                    'title' => match ($status) {
                        'succeeded' => $payment->payment_method === 'direct_debit'
                            ? 'Direct Debit collected'
                            : 'Payment succeeded',
                        'failed' => 'Payment failed',
                        'refunded' => 'Payment refunded',
                        'processing' => 'Payment processing',
                        'cancelled' => 'Payment cancelled',
                        default => 'Payment pending',
                    },
                    'member' => $name !== '' ? $name : 'Member',
                    'amount' => $this->money((float) $payment->amount),
                    'tone' => self::STATUS_TONES[$status] ?? 'muted',
                    'when' => $payment->updated_at?->diffForHumans(short: true),
                    'url' => route('payments.show', $payment),
                ];
            })
            ->all();
    }

    // ── Small helpers ───────────────────────────────────────────────────────

    /**
     * @return array<string, bool>
     */
    public function permissions(User $viewer): array
    {
        $collect = $viewer->isGymOwner()
            || $viewer->isSoftwareAdmin()
            || $viewer->hasDashboardCapability('finance.process');

        return [
            // The method switches rewrite gym-wide settings: card and Direct
            // Debit on the website, the member portal and kiosk sign-up. The
            // settings screens for those let only the owner change them
            // (canManageGym), so the switches here follow the same rule.
            // Front desk and managers can still take and retry payments.
            'manage' => $viewer->canManageGym(),
            'collect' => $collect,
            'refund' => in_array((string) $viewer->role, ['gym_owner', 'gym_admin'], true),
        ];
    }

    /**
     * Filter combinations worth keeping one click away.
     *
     * @return array<int, array<string, mixed>>
     */
    private function views(): array
    {
        return [
            ['key' => 'all', 'label' => 'All payments', 'filters' => []],
            ['key' => 'failed', 'label' => 'Failed', 'filters' => ['status' => 'failed']],
            ['key' => 'pending', 'label' => 'Awaiting collection', 'filters' => ['status' => 'pending', 'sort' => 'due_asc']],
            ['key' => 'refunded', 'label' => 'Refunded', 'filters' => ['status' => 'refunded']],
            ['key' => 'cash', 'label' => 'Cash at the till', 'filters' => ['method' => 'cash']],
        ];
    }

    private function gym(User $viewer): Gym
    {
        $gym = Gym::query()->findOrFail((int) $viewer->gym_id);
        $this->currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));

        return $gym;
    }

    /**
     * @param  array<string, string>  $map
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $map): array
    {
        return array_map(
            static fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
            array_keys($map),
            array_values($map)
        );
    }

    /**
     * @param  array<int, string>  $map
     * @return array<int, array{value: int, label: string}>
     */
    private function rangeOptions(array $map): array
    {
        return array_map(
            static fn (int $value, string $label): array => ['value' => $value, 'label' => $label],
            array_keys($map),
            array_values($map)
        );
    }

    /**
     * @param  array<int, string>  $ranges
     */
    private function pickRange(mixed $value, array $ranges, int $default): int
    {
        $days = (int) $value;

        return array_key_exists($days, $ranges) ? $days : $default;
    }

    private function pagination(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem() ?? 0,
            'to' => $page->lastItem() ?? 0,
        ];
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function pick(mixed $value, array $allowed, string $fallback = ''): string
    {
        $candidate = trim((string) $value);

        return in_array($candidate, $allowed, true) ? $candidate : $fallback;
    }

    private function date(mixed $value): string
    {
        $candidate = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate) === 1 ? $candidate : '';
    }

    private function amount(mixed $value): ?float
    {
        $candidate = trim((string) $value);

        return $candidate !== '' && is_numeric($candidate) ? round((float) $candidate, 2) : null;
    }

    /**
     * @return array{direction: string, value: string, note: string}
     */
    private function delta(float $now, float $before, string $note): array
    {
        if ($before <= 0.0) {
            return [
                'direction' => $now > 0 ? 'up' : 'flat',
                'value' => $now > 0 ? 'New' : '—',
                'note' => $note,
            ];
        }

        $change = ($now - $before) / $before * 100;

        return [
            'direction' => $this->direction($change),
            'value' => $this->percent(abs($change)),
            'note' => $note,
        ];
    }

    /**
     * A move between two percentages is a move in points, not a percentage of
     * a percentage.
     *
     * @return array{direction: string, value: string, note: string}
     */
    private function pointDelta(float $now, float $before, string $note): array
    {
        $change = $now - $before;

        return [
            'direction' => $this->direction($change),
            'value' => number_format(abs($change), 1).' pts',
            'note' => $note,
        ];
    }

    private function direction(float $change): string
    {
        if (abs($change) < 0.05) {
            return 'flat';
        }

        return $change > 0 ? 'up' : 'down';
    }

    private function percent(float $value, int $decimals = 1): string
    {
        return number_format($value, $decimals).'%';
    }

    private function money(float $amount): string
    {
        return $this->symbol().number_format($amount, 2);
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
