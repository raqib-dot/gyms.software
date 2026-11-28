<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use App\Support\Billing\GymReceiptSettings;
use App\Support\Payments\GymPaymentMethods;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentProviderCountryEligibility;
use App\Support\Settings\GymBillingOptions;
use App\Support\Settings\GymGeneralOptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the Billing & Payments page (/settings/payments) renders.
 *
 * Three kinds of value end up here and it is worth keeping them apart:
 *
 *  - what the gym has switched on, from `gyms.settings.payments`;
 *  - what the gym has taken, counted from the `payments` table;
 *  - what the providers say, read live by PaymentProviderInsightsService.
 *
 * A provider that cannot be reached leaves its figure null rather than zero,
 * and the page says so instead of showing a number nobody can stand behind.
 */
class GymBillingSettingsPayload
{
    /** Rows on the recent activity card. */
    private const ACTIVITY_ROWS = 6;

    /** Rows in the provider events table. */
    private const EVENT_ROWS = 8;

    /** The periods the summary card offers, and how far back each reaches. */
    private const PERIODS = [
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'last_90_days' => 'Last 90 days',
    ];

    public const DEFAULT_PERIOD = 'this_month';

    /** How a payment status reads, and the colour it takes. */
    private const STATUS_LABELS = [
        'succeeded' => ['label' => 'Payment succeeded', 'tone' => 'good'],
        'pending' => ['label' => 'Payment pending', 'tone' => 'warn'],
        'processing' => ['label' => 'Payment processing', 'tone' => 'info'],
        'failed' => ['label' => 'Payment failed', 'tone' => 'bad'],
        'refunded' => ['label' => 'Payment refunded', 'tone' => 'muted'],
        'cancelled' => ['label' => 'Payment cancelled', 'tone' => 'muted'],
    ];

    private string $currency = 'GBP';

    public function __construct(
        private readonly GymPaymentMethods $paymentMethods,
        private readonly PaymentMethodAvailabilityService $availability,
        private readonly PaymentProviderInsightsService $insights,
        private readonly PaymentProviderCountryEligibility $countryEligibility,
    ) {}

    /**
     * The full first-paint payload.
     *
     * @return array<string, mixed>
     */
    public function build(User $viewer, Gym $gym, string $period = self::DEFAULT_PERIOD, bool $refresh = false): array
    {
        $this->currency = strtoupper((string) ($gym->currency ?: 'GBP'));
        $period = $this->period($period);
        $insights = $this->insights->forGym($gym, 90, $refresh);

        return [
            'canEdit' => $viewer->canManageGym(),
            'gym' => [
                'name' => (string) $gym->name,
                'currency' => $this->currency,
                'currencySymbol' => $this->symbol(),
                // Stripe and GoCardless are only offered where they operate,
                // so the methods card names the country it is going on.
                'countryCode' => $this->countryEligibility->normalizeCountryCode($gym->country),
            ],
            'providers' => $this->providers($gym, $insights),
            'form' => $this->form($gym),
            'options' => $this->options($gym),
            'summary' => $this->summary($gym, $period, $insights),
            'activity' => $this->activity($gym),
            'events' => $this->events($gym),
            'tabs' => $this->tabs($viewer, $gym),
            'routes' => [
                'update' => route('settings.payments.update'),
                'summary' => route('settings.payments.summary'),
                'test' => route('settings.payments.test'),
                'overview' => route('settings.index'),
                'integrations' => route('settings.integrations'),
                'ledger' => route('payments.index'),
                'subscription' => route('settings.billing'),
                'general' => route('settings.gym'),
            ],
        ];
    }

    // ── Provider cards ──────────────────────────────────────────────────────

    /**
     * The four cards along the top: the two connected partners, PayPal, and
     * the money staff take at the front desk.
     *
     * @param  array<string, mixed>  $insights
     * @return array<int, array<string, mixed>>
     */
    private function providers(Gym $gym, array $insights): array
    {
        $enabled = $this->paymentMethods->enabledMap($gym);
        $availability = $this->availability->forGym($gym);
        $ledger = route('payments.index');

        $cards = [];

        $cards[] = $this->cashCard($gym, (bool) ($enabled[GymPaymentMethods::CASH] ?? false), $ledger);

        foreach (['gocardless', 'stripe', 'paypal'] as $key) {
            $cards[] = $this->partnerCard(
                $gym,
                $key,
                (bool) data_get($availability, "providers.{$key}.enabled", false),
                (bool) data_get($availability, "providers.{$key}.healthy", false),
                is_array($insights[$key] ?? null) ? $insights[$key] : [],
                $ledger
            );
        }

        return $cards;
    }

    /**
     * @return array<string, mixed>
     */
    private function cashCard(Gym $gym, bool $enabled, string $ledger): array
    {
        $last = Payment::query()
            ->where('gym_id', $gym->id)
            ->whereIn('payment_provider', ['manual', 'cash'])
            ->where('status', 'succeeded')
            ->latest('processed_at')
            ->value('processed_at');

        return [
            'key' => 'cash',
            'name' => 'Cash at the till',
            'description' => 'Payments staff take at the front desk and record by hand.',
            'accepted' => 'Cash',
            'status' => [
                'label' => $enabled ? 'On' : 'Off',
                'tone' => $enabled ? 'good' : 'muted',
            ],
            'rows' => [
                ['label' => 'Currency', 'value' => $this->currencyLabel()],
                ['label' => 'Last recorded', 'value' => $this->when($last), 'note' => null],
            ],
            'configureUrl' => '#gb-methods',
            'logsUrl' => $ledger.'?provider=manual',
            'canTest' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $insight
     * @return array<string, mixed>
     */
    private function partnerCard(Gym $gym, string $key, bool $enabled, bool $healthy, array $insight, string $ledger): array
    {
        $meta = match ($key) {
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'Direct Debit collections for memberships and plans.',
                'accepted' => 'Direct Debit',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'Card payments and saved payment methods.',
                'accepted' => 'Cards',
            ],
            default => [
                'name' => 'PayPal',
                'description' => 'Online checkouts and wallet payments.',
                'accepted' => 'PayPal',
            ],
        };

        $connected = (bool) ($insight['connected'] ?? false);
        $error = $insight['error'] ?? null;

        // PayPal has no payout list for a merchant's own settlements, so that
        // card shows the last payment we took through it instead.
        $payoutRow = $key === 'paypal'
            ? ['label' => 'Last payment', 'value' => $this->when($this->lastPaymentAt($gym, 'paypal')), 'note' => null]
            : [
                'label' => 'Last payout',
                'value' => $error !== null ? '—' : $this->when($insight['lastPayoutAt'] ?? null),
                'note' => $error,
            ];

        return [
            'key' => $key,
            'name' => $meta['name'],
            'description' => $meta['description'],
            'accepted' => $meta['accepted'],
            'status' => $this->partnerStatus($enabled, $healthy, $connected),
            'rows' => [
                ['label' => 'Currency', 'value' => $this->currencyLabel()],
                $payoutRow,
            ],
            'configureUrl' => route('settings.integrations').'#provider-'.$key,
            'logsUrl' => $ledger.'?provider='.$key,
            'canTest' => $connected,
        ];
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function partnerStatus(bool $enabled, bool $healthy, bool $connected): array
    {
        if (! $connected) {
            return ['label' => 'Not connected', 'tone' => 'muted'];
        }

        if (! $enabled) {
            return ['label' => 'Off', 'tone' => 'muted'];
        }

        return $healthy
            ? ['label' => 'Active', 'tone' => 'good']
            : ['label' => 'Needs attention', 'tone' => 'warn'];
    }

    private function lastPaymentAt(Gym $gym, string $provider): ?Carbon
    {
        $value = Payment::query()
            ->where('gym_id', $gym->id)
            ->where('payment_provider', $provider)
            ->where('status', 'succeeded')
            ->latest('processed_at')
            ->value('processed_at');

        return $value instanceof Carbon ? $value : null;
    }

    // ── The form ────────────────────────────────────────────────────────────

    /**
     * What is stored today, with every key filled in.
     *
     * @return array<string, mixed>
     */
    public function form(Gym $gym): array
    {
        $defaults = GymBillingOptions::defaults();
        $stored = data_get($gym->settings, 'payments');
        $stored = is_array($stored) ? $stored : [];

        $enabled = $this->paymentMethods->enabledMap($gym);
        $accepted = array_values(array_keys(array_filter($enabled)));

        if ($this->payPalEnabled($gym)) {
            $accepted[] = 'paypal';
        }

        $default = (string) data_get($stored, 'billing.default_method', '');
        if (! in_array($default, $accepted, true)) {
            $default = $accepted[0] ?? '';
        }

        return [
            'currency' => strtoupper((string) ($gym->currency ?: 'GBP')),
            'accepted_methods' => $accepted,
            'billing' => [
                'default_method' => $default,
                'auto_select_recurring' => (bool) data_get($stored, 'billing.auto_select_recurring', $defaults['billing']['auto_select_recurring']),
                'retry_rule' => $this->pick(
                    (string) data_get($stored, 'billing.retry_rule', ''),
                    array_keys(GymBillingOptions::RETRY_RULES),
                    $defaults['billing']['retry_rule']
                ),
                'partial_payments' => (bool) data_get($stored, 'billing.partial_payments', $defaults['billing']['partial_payments']),
                'require_billing_address' => (bool) data_get($stored, 'billing.require_billing_address', $defaults['billing']['require_billing_address']),
                'automatic_receipts' => (bool) data_get($stored, 'billing.automatic_receipts', $defaults['billing']['automatic_receipts']),
                'store_cards' => (bool) data_get($stored, 'billing.store_cards', $defaults['billing']['store_cards']),
            ],
            'tax' => [
                'percentage' => round((float) data_get($stored, 'tax.percentage', $defaults['tax']['percentage']), 2),
                'label' => trim((string) data_get($stored, 'tax.label', $defaults['tax']['label'])),
                'invoice_prefix' => trim((string) data_get($stored, 'tax.invoice_prefix', $defaults['tax']['invoice_prefix'])),
                'receipt_prefix' => trim((string) data_get($stored, 'tax.receipt_prefix', $defaults['tax']['receipt_prefix'])),
                'next_invoice_number' => max(1, (int) data_get($stored, 'tax.next_invoice_number', $defaults['tax']['next_invoice_number'])),
                // What the next receipt will really get: never below one past
                // the last number already given out (ReceiptNumberService).
                'next_receipt_number' => max(
                    1,
                    (int) data_get($stored, 'tax.next_receipt_number', $defaults['tax']['next_receipt_number']),
                    app(ReceiptNumberService::class)->nextNumber($gym),
                ),
                'inclusive_pricing' => (bool) data_get($stored, 'tax.inclusive_pricing', $defaults['tax']['inclusive_pricing']),
                'pdf_receipts' => (bool) data_get($stored, 'tax.pdf_receipts', $defaults['tax']['pdf_receipts']),
                'show_on_receipts' => GymReceiptSettings::showTaxOnReceipts($gym),
                // Kept with the POS receipt settings, which print it on till
                // slips. Both screens edit the same value.
                'vat_number' => GymReceiptSettings::taxNumber($gym),
            ],
            'direct_debit' => [
                'collection_schedule_days' => $this->pickInt(
                    data_get($stored, 'direct_debit.collection_schedule_days'),
                    array_keys(GymBillingOptions::COLLECTION_SCHEDULES),
                    $defaults['direct_debit']['collection_schedule_days']
                ),
                'prenotification_days' => $this->pickInt(
                    data_get($stored, 'direct_debit.prenotification_days'),
                    array_keys(GymBillingOptions::PRENOTIFICATION_DAYS),
                    $defaults['direct_debit']['prenotification_days']
                ),
                'retry_failed' => (bool) data_get($stored, 'direct_debit.retry_failed', $defaults['direct_debit']['retry_failed']),
                'grace_period_days' => $this->pickInt(
                    data_get($stored, 'direct_debit.grace_period_days'),
                    array_keys(GymBillingOptions::GRACE_PERIODS),
                    $defaults['direct_debit']['grace_period_days']
                ),
                'cancel_rule' => $this->pick(
                    (string) data_get($stored, 'direct_debit.cancel_rule', ''),
                    array_keys(GymBillingOptions::CANCEL_RULES),
                    $defaults['direct_debit']['cancel_rule']
                ),
                'refund_policy' => trim((string) data_get($stored, 'direct_debit.refund_policy', '')),
            ],
        ];
    }

    /**
     * Which methods this gym may switch on at all, and why not when it may
     * not. Stripe and GoCardless follow the country on the gym's address;
     * PayPal only needs its credentials filling in.
     *
     * @return array<int, array<string, mixed>>
     */
    public function methodChoices(Gym $gym): array
    {
        $choices = array_map(
            static fn (array $row): array => [
                'value' => (string) $row['key'],
                'label' => (string) $row['label'],
                'description' => (string) $row['description'],
                'supported' => (bool) $row['supported'],
                'unsupportedReason' => $row['unsupported_reason'],
            ],
            $this->paymentMethods->describe($gym)
        );

        $hasPayPalCredentials = trim((string) $gym->getSetting('integrations.paypal.client_id', '')) !== ''
            && trim((string) $gym->getSetting('integrations.paypal.secret', '')) !== '';

        $choices[] = [
            'value' => 'paypal',
            'label' => 'PayPal',
            'description' => 'Online checkouts and wallet payments.',
            'supported' => $hasPayPalCredentials,
            'unsupportedReason' => $hasPayPalCredentials
                ? null
                : 'Add your PayPal client ID and secret in Integrations first.',
        ];

        return $choices;
    }

    /**
     * Whether PayPal is switched on. It is stored beside the other providers
     * but is not part of GymPaymentMethods, which only covers the three the
     * kiosk and website checkout offer.
     */
    public function payPalEnabled(Gym $gym): bool
    {
        // The Integrations switch used to store only its own flag. A gym that
        // switched PayPal off there has it off at checkout, so it must show
        // as off here too, or the next save of this page switches it back on.
        $integrationFlag = data_get($gym->settings, 'integrations.paypal.enabled');
        if ($integrationFlag !== null && ! (bool) $integrationFlag) {
            return false;
        }

        $stored = data_get($gym->settings, 'payments.providers.paypal.enabled');

        return $stored !== null
            ? (bool) $stored
            : (bool) $integrationFlag;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(Gym $gym): array
    {
        return [
            'currencies' => GymGeneralOptions::currencies(),
            // Which methods this gym may switch on at all, and why not when it
            // may not — Stripe and GoCardless follow the country on the gym's
            // address.
            'methodChoices' => $this->methodChoices($gym),
            'methods' => array_values(array_map(
                static fn (string $key, string $label): array => ['value' => $key, 'label' => $label],
                array_keys(GymBillingOptions::METHOD_LABELS),
                GymBillingOptions::METHOD_LABELS
            )),
            'retryRules' => GymBillingOptions::retryRules(),
            'collectionSchedules' => GymBillingOptions::collectionSchedules(),
            'prenotificationDays' => GymBillingOptions::prenotificationDays(),
            'gracePeriods' => GymBillingOptions::gracePeriods(),
            'cancelRules' => GymBillingOptions::cancelRules(),
            'periods' => array_values(array_map(
                static fn (string $key, string $label): array => ['value' => $key, 'label' => $label],
                array_keys(self::PERIODS),
                self::PERIODS
            )),
        ];
    }

    // ── Summary ─────────────────────────────────────────────────────────────

    /**
     * The right-hand column. Revenue, success rate and payment counts come
     * from our own records; payouts and chargebacks come from the providers.
     *
     * @param  array<string, mixed>  $insights
     * @return array<string, mixed>
     */
    public function summary(Gym $gym, string $period, array $insights): array
    {
        $this->currency = strtoupper((string) ($gym->currency ?: 'GBP'));
        $period = $this->period($period);
        [$from, $to] = $this->range($period);
        [$previousFrom, $previousTo] = $this->previousRange($period);

        $gymId = (int) $gym->id;
        $revenue = $this->collected($gymId, $from, $to);
        $previousRevenue = $this->collected($gymId, $previousFrom, $previousTo);

        $counts = Payment::query()
            ->where('gym_id', $gymId)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, COUNT(*) as row_count')
            ->groupBy('status')
            ->pluck('row_count', 'status');

        $total = (int) $counts->sum();
        $succeeded = (int) ($counts['succeeded'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $settled = $succeeded + $failed;
        $rate = $settled > 0 ? $succeeded / $settled * 100 : null;

        $totals = $this->insights->totals($insights);

        return [
            'period' => $period,
            'periodLabel' => self::PERIODS[$period],
            'revenue' => [
                'label' => 'Revenue',
                'value' => $this->money($revenue),
                'delta' => $this->delta($revenue, $previousRevenue, $this->comparisonNote($period)),
            ],
            'bars' => [
                [
                    'key' => 'success_rate',
                    'label' => 'Successful payment rate',
                    'value' => $rate === null ? '—' : $this->percent($rate),
                    'fill' => $rate === null ? 0 : (int) round($rate),
                    'tone' => $rate === null ? 'muted' : ($rate >= 90 ? 'good' : ($rate >= 75 ? 'warn' : 'bad')),
                    'note' => $settled > 0
                        ? sprintf('%d of %d attempts went through', $succeeded, $settled)
                        : 'No attempts in this period',
                ],
                [
                    'key' => 'total_payments',
                    'label' => 'Total payments',
                    'value' => number_format($total),
                    'fill' => $total > 0 ? 100 : 0,
                    'tone' => 'info',
                    'note' => $total > 0 ? null : 'Nothing taken in this period',
                ],
                [
                    'key' => 'pending_payouts',
                    'label' => 'Pending payouts',
                    'value' => $totals['pendingPayouts'] === null ? '—' : $this->money($totals['pendingPayouts']),
                    'fill' => ($totals['pendingPayouts'] ?? 0) > 0 ? 100 : 0,
                    'tone' => $totals['pendingPayouts'] === null ? 'muted' : 'warn',
                    'note' => $this->providerNote($totals, 'on its way to your bank'),
                ],
                [
                    'key' => 'chargebacks',
                    'label' => 'Chargebacks and disputes',
                    'value' => $totals['chargebacks'] === null ? '—' : number_format($totals['chargebacks']),
                    'fill' => ($totals['chargebacks'] ?? 0) > 0 ? 100 : 0,
                    'tone' => $totals['chargebacks'] === null
                        ? 'muted'
                        : (($totals['chargebacks'] > 0) ? 'bad' : 'good'),
                    'note' => $this->providerNote($totals, 'opened in the last 90 days'),
                ],
            ],
            'fetchedAt' => $insights['fetchedAt'] ?? null,
        ];
    }

    /**
     * Says where a provider figure came from, or why it is missing. Payouts
     * and chargebacks are only as complete as the providers we could reach.
     *
     * @param  array{pendingPayouts: ?float, chargebacks: ?int, providersRead: int, providersFailed: int}  $totals
     */
    private function providerNote(array $totals, string $suffix): string
    {
        if ($totals['providersRead'] === 0 && $totals['providersFailed'] === 0) {
            return 'Connect a payment provider to see this';
        }

        if ($totals['providersRead'] === 0) {
            return 'No provider answered';
        }

        $base = sprintf(
            'From %d connected %s, %s',
            $totals['providersRead'],
            $totals['providersRead'] === 1 ? 'provider' : 'providers',
            $suffix
        );

        return $totals['providersFailed'] > 0
            ? $base.sprintf(' (%d did not answer)', $totals['providersFailed'])
            : $base;
    }

    private function collected(int $gymId, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $row = Payment::query()
            ->where('gym_id', $gymId)
            ->where('status', 'succeeded')
            ->whereBetween('processed_at', [$from, $to])
            ->selectRaw('COALESCE(SUM(amount), 0) as gross, COALESCE(SUM(refund_amount), 0) as returned')
            ->first();

        return round((float) ($row->gross ?? 0) - (float) ($row->returned ?? 0), 2);
    }

    // ── Recent activity ─────────────────────────────────────────────────────

    /**
     * The last handful of payments, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function activity(Gym $gym): array
    {
        return Payment::query()
            ->where('gym_id', $gym->id)
            ->latest('created_at')
            ->limit(self::ACTIVITY_ROWS)
            ->get(['id', 'amount', 'refund_amount', 'status', 'payment_provider', 'payment_method', 'created_at', 'processed_at'])
            ->map(function (Payment $payment): array {
                $status = self::STATUS_LABELS[(string) $payment->status]
                    ?? ['label' => ucfirst((string) $payment->status), 'tone' => 'muted'];

                return [
                    'id' => (int) $payment->id,
                    'provider' => $this->providerKey($payment),
                    'providerLabel' => $this->providerLabel($payment),
                    'amount' => $this->money((float) $payment->amount),
                    'status' => $status['label'],
                    'tone' => $status['tone'],
                    'when' => $this->when($payment->processed_at ?? $payment->created_at),
                    'url' => route('payments.show', $payment->id),
                ];
            })
            ->all();
    }

    private function providerKey(Payment $payment): string
    {
        $provider = strtolower(trim((string) ($payment->payment_provider ?? '')));

        if ($provider !== '' && $provider !== 'manual' && $provider !== 'cash') {
            return $provider;
        }

        return 'cash';
    }

    private function providerLabel(Payment $payment): string
    {
        return match ($this->providerKey($payment)) {
            'stripe' => 'Stripe',
            'gocardless' => 'GoCardless',
            'paypal' => 'PayPal',
            'tide' => 'Tide',
            default => 'Cash at the till',
        };
    }

    // ── Provider events ─────────────────────────────────────────────────────

    /**
     * What the providers have told us, and what staff have changed on this
     * page, in one list.
     *
     * Provider webhooks are not tied to a gym directly, so they are reached
     * through the payment they settled — anything we could not match to a
     * payment is left out rather than shown against the wrong gym.
     *
     * @return array<int, array<string, mixed>>
     */
    public function events(Gym $gym): array
    {
        return collect([...$this->webhookEvents($gym), ...$this->settingsEvents($gym)])
            ->sortByDesc('sortKey')
            ->take(self::EVENT_ROWS)
            ->map(static function (array $row): array {
                unset($row['sortKey']);

                return $row;
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function webhookEvents(Gym $gym): array
    {
        if (! Schema::hasTable('payment_webhook_receipts')) {
            return [];
        }

        return DB::table('payment_webhook_receipts as r')
            ->join('payments as p', 'p.id', '=', 'r.payment_id')
            ->where('p.gym_id', $gym->id)
            ->orderByDesc('r.created_at')
            ->limit(self::EVENT_ROWS)
            ->get([
                'r.provider',
                'r.event_type',
                'r.status',
                'r.created_at',
                'p.amount',
                'p.payment_reference',
            ])
            ->map(function (object $row): array {
                $at = $this->toCarbon($row->created_at);

                return [
                    'sortKey' => $at?->getTimestamp() ?? 0,
                    'when' => $this->when($at),
                    'event' => $this->humanise((string) $row->event_type),
                    'provider' => strtolower((string) $row->provider),
                    'providerLabel' => match (strtolower((string) $row->provider)) {
                        'stripe' => 'Stripe',
                        'gocardless' => 'GoCardless',
                        'paypal' => 'PayPal',
                        default => ucfirst((string) $row->provider),
                    },
                    'detail' => sprintf(
                        '%s on %s',
                        $this->money((float) $row->amount),
                        (string) $row->payment_reference
                    ),
                    'status' => $this->humanise((string) $row->status),
                    'tone' => match (strtolower((string) $row->status)) {
                        'processed' => 'good',
                        'failed', 'rejected' => 'bad',
                        'needs_review' => 'warn',
                        default => 'muted',
                    },
                    'by' => 'Provider',
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function settingsEvents(Gym $gym): array
    {
        return AuditLog::query()
            ->where('gym_id', $gym->id)
            ->where('auditable_type', Gym::class)
            ->where('event', 'billing_settings_updated')
            ->with('user:id,first_name,last_name')
            ->latest('created_at')
            ->limit(self::EVENT_ROWS)
            ->get()
            ->map(function (AuditLog $log): array {
                $changed = array_keys(is_array($log->new_values) ? $log->new_values : []);

                return [
                    'sortKey' => $log->created_at?->getTimestamp() ?? 0,
                    'when' => $this->when($log->created_at),
                    'event' => 'Settings changed',
                    'provider' => 'settings',
                    'providerLabel' => 'This page',
                    'detail' => $changed === []
                        ? 'Saved with no changes'
                        : $this->changeSummary($changed),
                    'status' => 'Saved',
                    'tone' => 'good',
                    'by' => trim((string) ($log->user?->first_name.' '.$log->user?->last_name)) ?: 'Staff',
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, string>  $changed
     */
    private function changeSummary(array $changed): string
    {
        $names = array_map(fn (string $key): string => $this->settingName($key), $changed);
        $names = array_values(array_unique($names));

        if (count($names) <= 2) {
            return 'Changed '.implode(' and ', $names);
        }

        return sprintf('Changed %s and %d more', $names[0], count($names) - 1);
    }

    private function settingName(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'tax.') => 'tax and receipts',
            str_starts_with($key, 'direct_debit.') => 'Direct Debit controls',
            $key === 'currency' => 'currency',
            $key === 'accepted_methods' => 'accepted payment methods',
            default => 'billing preferences',
        };
    }

    // ── Tabs ────────────────────────────────────────────────────────────────

    /**
     * The settings tab strip. Same set as the sidebar's settings section, so a
     * gym owner sees one map of the area wherever they are standing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tabs(User $viewer, Gym $gym): array
    {
        $hasPlan = $gym->hasCurrentPlan();
        $planNote = 'Pick a plan in billing to open this.';

        $tabs = [
            ['key' => 'overview', 'label' => 'Overview', 'href' => route('settings.index')],
            ['key' => 'general', 'label' => 'General', 'href' => route('settings.gym')],
            ['key' => 'billing', 'label' => 'Member Payments', 'href' => route('settings.payments'), 'current' => true],
            [
                'key' => 'notifications',
                'label' => 'Notifications',
                'href' => route('settings.notifications'),
                'locked' => ! $hasPlan,
                'lockedNote' => $planNote,
            ],
        ];

        if ($viewer->isGymOwner()) {
            $tabs[] = ['key' => 'access', 'label' => 'Access & Security', 'href' => route('settings.access')];
        }

        $tabs[] = ['key' => 'localization', 'label' => 'Localization', 'href' => route('settings.localization')];

        $tabs[] = [
            'key' => 'system',
            'label' => 'Integrations',
            'href' => route('settings.integrations'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        $tabs[] = [
            'key' => 'data',
            'label' => 'Data & Maintenance',
            'href' => route('settings.database-cleanup'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        return $tabs;
    }

    // ── Small helpers ───────────────────────────────────────────────────────

    public function period(string $period): string
    {
        return array_key_exists($period, self::PERIODS) ? $period : self::DEFAULT_PERIOD;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(string $period): array
    {
        $now = CarbonImmutable::now();

        return match ($period) {
            'last_month' => [
                $now->subMonthNoOverflow()->startOfMonth(),
                $now->subMonthNoOverflow()->endOfMonth(),
            ],
            'last_90_days' => [$now->subDays(90)->startOfDay(), $now],
            default => [$now->startOfMonth(), $now],
        };
    }

    /**
     * The same length of time immediately before the chosen period, so the
     * comparison is like for like.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function previousRange(string $period): array
    {
        $now = CarbonImmutable::now();

        return match ($period) {
            'last_month' => [
                $now->subMonthsNoOverflow(2)->startOfMonth(),
                $now->subMonthsNoOverflow(2)->endOfMonth(),
            ],
            'last_90_days' => [$now->subDays(180)->startOfDay(), $now->subDays(90)->startOfDay()],
            default => [
                $now->subMonthNoOverflow()->startOfMonth(),
                $now->subMonthNoOverflow()->endOfMonth(),
            ],
        };
    }

    private function comparisonNote(string $period): string
    {
        return match ($period) {
            'last_90_days' => 'vs the 90 days before',
            default => 'vs last month',
        };
    }

    /**
     * @return array{direction: string, label: string, note: string}|null
     */
    private function delta(float $now, float $before, string $note): ?array
    {
        if ($before <= 0.0) {
            return null;
        }

        $change = ($now - $before) / $before * 100;
        $direction = $change > 0.05 ? 'up' : ($change < -0.05 ? 'down' : 'flat');

        // The sign has to be on the number itself. Colour and arrow alone are
        // easy to miss, and "88.6%" reads like a rise when it was a fall.
        $sign = match ($direction) {
            'up' => '+',
            'down' => '-',
            default => '',
        };

        return [
            'direction' => $direction,
            'label' => $sign.$this->percent(abs($change)),
            'note' => $note,
        ];
    }

    private function when(mixed $value): string
    {
        $date = $this->toCarbon($value);

        if ($date === null) {
            return 'Never';
        }

        return $date->isToday()
            ? 'Today, '.$date->format('H:i')
            : ($date->isYesterday()
                ? 'Yesterday, '.$date->format('H:i')
                : $date->isoFormat('D MMM YYYY'));
    }

    private function toCarbon(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function humanise(string $value): string
    {
        return ucfirst(str_replace(['_', '.'], ' ', $value));
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function pick(string $value, array $allowed, string $fallback): string
    {
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * @param  array<int, int>  $allowed
     */
    private function pickInt(mixed $value, array $allowed, int $fallback): int
    {
        return is_numeric($value) && in_array((int) $value, $allowed, true) ? (int) $value : $fallback;
    }

    private function money(float $amount): string
    {
        return $this->symbol().number_format($amount, 2);
    }

    private function percent(float $value): string
    {
        return number_format($value, 1).'%';
    }

    private function currencyLabel(): string
    {
        $symbol = trim($this->symbol());

        return $symbol === $this->currency ? $this->currency : $this->currency.' ('.$symbol.')';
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
}
