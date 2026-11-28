<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Services\StripeMemberBillingService;
use App\Services\TenantContext;
use App\Support\Payments\StripeMinorUnits;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Support's list of member card billing at Stripe that a person has to put
 * right with the gym owner. It changes nothing, here or at Stripe.
 *
 * Yen, won and the other whole-unit currencies were sent to Stripe a hundred
 * times too high until that was fixed. Anything made before the fix is still
 * wrong at Stripe: a subscription keeps its price for good, and a checkout
 * opened before the fix and paid after it was charged the old amount, then
 * turned away here because the amount did not match. This lists:
 *
 *  - card subscriptions whose Stripe price is not the plan's price,
 *  - payments where Stripe took a different amount from the one recorded,
 *  - paid checkouts with no payment recorded here.
 *
 * It also lists members whose customer, card or subscription were left on a
 * Stripe account the gym no longer uses. Their cards were set aside (see
 * StripeMemberBillingService::retireProfilesForAccountChange); a
 * subscription may still be charging them in the old account.
 *
 * On a node where gyms have databases of their own, each database is read in
 * turn. A gym whose database cannot be read is listed as not checked, so an
 * empty list never stands for a gym nobody looked at.
 */
class ReportStripeMemberBilling extends Command
{
    protected $signature = 'billing:stripe-member-report
        {--gym= : only this gym id}
        {--days=30 : how many days of payments and checkouts to check}
        {--offline : only read this node\'s records, without asking Stripe}
        {--all : also list the ones that look right}';

    protected $description = 'List member card billing at Stripe that needs fixing by hand: yen, won and similar prices 100 times too high, and cards left on a gym\'s old Stripe account. Changes nothing.';

    private const ENDED_SUBSCRIPTION_STATUSES = ['cancelled', 'canceled', 'expired', 'finished', 'unpaid', 'incomplete_expired'];

    private int $problems = 0;

    /**
     * Commands support runs once each subscription left on an old account
     * has been cancelled there.
     *
     * @var array<int, string>
     */
    private array $stopCommands = [];

    private int $leftSubscriptions = 0;

    public function handle(StripeMemberBillingService $stripe): int
    {
        $days = max(1, (int) $this->option('days'));
        $since = now()->subDays($days);
        $offline = (bool) $this->option('offline');
        $all = (bool) $this->option('all');
        $onlyGym = trim((string) ($this->option('gym') ?? ''));

        $subscriptionRows = [];
        $paymentRows = [];
        $unrecordedRows = [];
        $previousAccountRows = [];
        $notChecked = [];

        // A gym on its own database keeps its plans, payments and
        // memberships there, so each one is read from its own database.
        foreach ($this->datasets($onlyGym) as $dataset) {
            if ($dataset['error'] !== null) {
                foreach ($dataset['gyms'] as $gym) {
                    $notChecked[] = [$this->gymLabel($gym), $dataset['error']];
                }

                continue;
            }

            try {
                if ($dataset['tenant_gym_id'] !== null) {
                    TenantContext::setCurrentGym($dataset['tenant_gym_id']);
                }

                foreach ($this->zeroDecimalGyms($dataset['gym_ids'], $since) as $gym) {
                    $connected = $stripe->isAvailableForGym($gym);
                    $checkStripe = ! $offline && $connected;

                    foreach ($this->subscriptionChecks($stripe, $gym, $checkStripe, $connected) as $row) {
                        if ($all || $row['problem']) {
                            $subscriptionRows[] = $row['cells'];
                        }
                    }

                    foreach ($this->paymentChecks($stripe, $gym, $since, $checkStripe, $connected) as $row) {
                        if ($all || $row['problem']) {
                            $paymentRows[] = $row['cells'];
                        }
                    }

                    if ($checkStripe) {
                        foreach ($this->unrecordedCheckouts($stripe, $gym, $since) as $cells) {
                            $unrecordedRows[] = $cells;
                        }
                    }
                }

                foreach ($this->previousAccountRows($dataset['gym_ids']) as $cells) {
                    $previousAccountRows[] = $cells;
                }
            } catch (\Throwable $e) {
                foreach ($dataset['gyms'] as $gym) {
                    $notChecked[] = [$this->gymLabel($gym), 'Could not read its database: '.$e->getMessage()];
                }
            } finally {
                if ($dataset['tenant_gym_id'] !== null) {
                    TenantContext::clearCurrentGym();
                }
            }
        }

        $this->section(
            'Card subscriptions in yen, won and similar currencies whose Stripe price is not the plan price',
            ['Gym', 'Member', 'Subscription', 'Currency', 'Plan price', 'Stripe charges', 'Result'],
            $subscriptionRows
        );

        $this->section(
            'Payments in the last '.$days.' days where Stripe took a different amount from the one recorded',
            ['Gym', 'Payment', 'Stripe id', 'Currency', 'Recorded', 'Stripe took', 'Result'],
            $paymentRows
        );

        if ($offline) {
            $this->line('Paid checkouts with no payment recorded: not checked (--offline).');
            $this->newLine();
        } else {
            $this->section(
                'Checkouts paid at Stripe in the last '.$days.' days with no payment recorded here',
                ['Gym', 'Checkout', 'Opened', 'Currency', 'Amount', 'Member', 'Started from'],
                $unrecordedRows
            );
        }

        $this->section(
            'Members whose card or subscription was left on a Stripe account the gym no longer uses',
            ['Gym', 'Member', 'Old account', 'Old customer', 'Old card', 'Old subscription', 'Set aside', 'New card saved'],
            $previousAccountRows
        );

        // "None found" above only covers the gyms that were read.
        if ($notChecked !== []) {
            $this->problems += count($notChecked);
            $this->warn('Not checked: these gyms keep their records in a database of their own that could not be read. Nothing above covers them.');
            $this->table(['Gym', 'Why'], $notChecked);
            $this->newLine();
        }

        $this->line('Nothing was changed, here or at Stripe.');
        if ($this->problems > 0) {
            $this->line('With the gym owner, in their Stripe dashboard: correct each subscription price, refund what was taken over the price, and record or refund each paid checkout.');
        }

        if ($this->leftSubscriptions > 0) {
            $this->line('A subscription left on an old account keeps charging there until it is cancelled in that account, by the owner or with them.');
        }
        if ($this->stopCommands !== []) {
            $this->line('Once it is cancelled there, clear it here too. Until then renewals are not taken here, not even on a card the member adds. The gym is still connected to Stripe, so --force is needed:');
            foreach (array_values(array_unique($this->stopCommands)) as $command) {
                $this->line('  '.$command);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Where each gym's records are read from: this node's database, or, on a
     * node where gyms have databases of their own, each of those in turn,
     * found the way tenant:migrate finds them.
     *
     * @return array<int, array{gyms: Collection<int, Gym>, gym_ids: array<int, int>|null, tenant_gym_id: int|null, error: string|null}>
     */
    private function datasets(string $onlyGym): array
    {
        if ((string) config('tenancy.mode') !== 'multi_db') {
            return [[
                'gyms' => collect(),
                'gym_ids' => $onlyGym !== '' ? [(int) $onlyGym] : null,
                'tenant_gym_id' => null,
                'error' => null,
            ]];
        }

        $bySchema = [];
        $unusable = collect();

        $gyms = Gym::query()
            ->with('gymNetwork')
            ->when($onlyGym !== '', fn ($query) => $query->whereKey((int) $onlyGym))
            ->orderBy('id')
            ->get();

        foreach ($gyms as $gym) {
            $network = $gym->gymNetwork;
            $schema = trim((string) (($network && $network->share_dataset)
                ? ($network->tenant_database ?: 'net_'.str_replace('-', '', (string) $network->uuid))
                : $gym->tenant_database));

            if ($schema === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $schema)) {
                $unusable->push($gym);

                continue;
            }

            $bySchema[$schema] ??= collect();
            $bySchema[$schema]->push($gym);
        }

        $datasets = [];
        if ($unusable->isNotEmpty()) {
            $datasets[] = ['gyms' => $unusable, 'gym_ids' => [], 'tenant_gym_id' => null, 'error' => 'It has no usable database name.'];
        }

        foreach ($bySchema as $schema => $schemaGyms) {
            $exists = DB::selectOne('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?', [$schema]) !== null;

            $datasets[] = [
                'gyms' => $schemaGyms,
                'gym_ids' => $schemaGyms->map(fn (Gym $gym): int => (int) $gym->id)->all(),
                'tenant_gym_id' => (int) $schemaGyms->first()->id,
                'error' => $exists ? null : 'Its database '.$schema.' does not exist on this node.',
            ];
        }

        return $datasets;
    }

    /**
     * Gyms that price anything in a currency without hundredths, or took a
     * Stripe payment in one, among $onlyGymIds (null: every gym).
     *
     * @param  array<int, int>|null  $onlyGymIds
     * @return Collection<int, Gym>
     */
    private function zeroDecimalGyms(?array $onlyGymIds, \DateTimeInterface $since): Collection
    {
        $gymIds = collect();

        $gymIds = $gymIds->merge(
            Gym::query()
                ->when($onlyGymIds !== null, fn ($query) => $query->whereKey($onlyGymIds))
                ->get(['id', 'currency'])
                ->filter(fn (Gym $gym): bool => StripeMinorUnits::isZeroDecimal((string) $gym->currency))
                ->pluck('id')
        );

        $gymIds = $gymIds->merge(
            MembershipPlan::query()
                ->withoutGlobalScopes()
                ->when($onlyGymIds !== null, fn ($query) => $query->whereIn('gym_id', $onlyGymIds))
                ->whereNotNull('currency')
                ->select(['gym_id', 'currency'])
                ->distinct()
                ->get()
                ->filter(fn (MembershipPlan $plan): bool => StripeMinorUnits::isZeroDecimal((string) $plan->currency))
                ->pluck('gym_id')
        );

        $gymIds = $gymIds->merge(
            Payment::query()
                ->withoutGlobalScopes()
                ->when($onlyGymIds !== null, fn ($query) => $query->whereIn('gym_id', $onlyGymIds))
                ->where('payment_provider', 'stripe')
                ->where('created_at', '>=', $since)
                ->select(['gym_id', 'currency'])
                ->distinct()
                ->get()
                ->filter(fn (Payment $payment): bool => StripeMinorUnits::isZeroDecimal((string) $payment->currency))
                ->pluck('gym_id')
        );

        $ids = $gymIds->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        if ($ids === [] || ! GymPaymentConnection::storageReady()) {
            return collect();
        }

        // Only gyms that have had Stripe: the others have nothing there.
        $withStripe = GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->whereIn('gym_id', $ids)
            ->pluck('gym_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return Gym::query()->whereKey($withStripe)->orderBy('id')->get();
    }

    /**
     * @return array<int, array{problem: bool, cells: array<int, string>}>
     */
    private function subscriptionChecks(StripeMemberBillingService $stripe, Gym $gym, bool $checkStripe, bool $connected): array
    {
        if (! MemberBillingProfile::storageReady(false)) {
            return [];
        }

        $profiles = MemberBillingProfile::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('provider', 'stripe')
            ->whereNotNull('provider_subscription_id')
            ->where('provider_subscription_id', '!=', '')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($profiles as $profile) {
            if (in_array(strtolower(trim((string) $profile->subscription_status)), self::ENDED_SUBSCRIPTION_STATUSES, true)) {
                continue;
            }

            $subscriptionId = trim((string) $profile->provider_subscription_id);
            $memberPlan = $this->memberPlan((int) $gym->id, (int) $profile->user_id);

            if (! $checkStripe) {
                if ($memberPlan && StripeMinorUnits::isZeroDecimal((string) $memberPlan->currency)) {
                    $rows[] = [
                        'problem' => true,
                        'cells' => [
                            $this->gymLabel($gym),
                            (string) $profile->user_id,
                            $subscriptionId,
                            strtoupper((string) $memberPlan->currency),
                            $this->amount((float) $memberPlan->price),
                            '-',
                            $connected ? 'Not checked (--offline)' : 'Not checked: Stripe is not connected',
                        ],
                    ];
                }

                continue;
            }

            try {
                $subscription = $stripe->retrieveForDisplay($gym, 'subscriptions', $subscriptionId);
            } catch (\Throwable $e) {
                $this->problems++;
                $rows[] = [
                    'problem' => true,
                    'cells' => [$this->gymLabel($gym), (string) $profile->user_id, $subscriptionId, '-', '-', '-', 'Could not read it: '.$e->getMessage()],
                ];

                continue;
            }

            // The plan the checkout was for, else the member's current one.
            $plan = $this->planById((int) data_get($subscription, 'metadata.membership_plan_id', 0)) ?? $memberPlan;

            $items = data_get($subscription, 'items.data', []);
            foreach (is_iterable($items) ? $items : [] as $item) {
                $currency = strtoupper((string) data_get($item, 'price.currency', ''));
                if (! StripeMinorUnits::isZeroDecimal($currency) || data_get($item, 'price.recurring') === null) {
                    continue;
                }

                $stripeMinor = (int) data_get($item, 'price.unit_amount', 0) * max(1, (int) data_get($item, 'quantity', 1));
                $expectedMinor = $plan ? StripeMinorUnits::fromAmount($plan->price, $currency) : null;
                $verdict = $this->verdict($stripeMinor, $expectedMinor, 'Charging 100 times the plan price', 'Not the plan price now');

                if ($verdict['problem']) {
                    $this->problems++;
                }

                $rows[] = [
                    'problem' => $verdict['problem'],
                    'cells' => [
                        $this->gymLabel($gym),
                        (string) $profile->user_id,
                        $subscriptionId,
                        $currency,
                        $plan ? $this->amount((float) $plan->price) : '-',
                        $this->amount(StripeMinorUnits::toAmount($stripeMinor, $currency)),
                        $verdict['label'],
                    ],
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array<int, array{problem: bool, cells: array<int, string>}>
     */
    private function paymentChecks(StripeMemberBillingService $stripe, Gym $gym, \DateTimeInterface $since, bool $checkStripe, bool $connected): array
    {
        $payments = Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('payment_provider', 'stripe')
            ->where('created_at', '>=', $since)
            ->whereIn('status', ['succeeded', 'refunded', 'partially_refunded'])
            ->orderBy('id')
            ->get()
            ->filter(fn (Payment $payment): bool => StripeMinorUnits::isZeroDecimal((string) $payment->currency));

        $rows = [];
        foreach ($payments as $payment) {
            [$resource, $stripeId] = $this->stripeObjectFor($payment);
            $currency = strtoupper((string) $payment->currency);
            $recorded = $this->amount((float) $payment->amount);

            if ($stripeId === '') {
                continue;
            }

            if (! $checkStripe) {
                $rows[] = [
                    'problem' => true,
                    'cells' => [$this->gymLabel($gym), (string) $payment->id, $stripeId, $currency, $recorded, '-', $connected ? 'Not checked (--offline)' : 'Not checked: Stripe is not connected'],
                ];

                continue;
            }

            try {
                $object = $stripe->retrieveForDisplay($gym, $resource, $stripeId);
            } catch (\Throwable $e) {
                $this->problems++;
                $rows[] = [
                    'problem' => true,
                    'cells' => [$this->gymLabel($gym), (string) $payment->id, $stripeId, $currency, $recorded, '-', 'Could not read it: '.$e->getMessage()],
                ];

                continue;
            }

            $stripeMinor = (int) match ($resource) {
                'paymentIntents' => data_get($object, 'amount_received') ?: data_get($object, 'amount', 0),
                'invoices' => data_get($object, 'amount_paid', 0),
                default => data_get($object, 'amount_total', 0),
            };
            $verdict = $this->verdict(
                $stripeMinor,
                StripeMinorUnits::fromAmount($payment->amount, $currency),
                'Stripe took 100 times the amount recorded',
                'Stripe took a different amount'
            );

            if ($verdict['problem']) {
                $this->problems++;
            }

            $rows[] = [
                'problem' => $verdict['problem'],
                'cells' => [
                    $this->gymLabel($gym),
                    (string) $payment->id,
                    $stripeId,
                    $currency,
                    $recorded,
                    $this->amount(StripeMinorUnits::toAmount($stripeMinor, $currency)),
                    $verdict['label'],
                ],
            ];
        }

        return $rows;
    }

    /**
     * Paid checkouts in a whole-unit currency that no payment here points
     * at: most likely opened before the fix and turned away on return for
     * not matching the price.
     *
     * @return array<int, array<int, string>>
     */
    private function unrecordedCheckouts(StripeMemberBillingService $stripe, Gym $gym, \DateTimeInterface $since): array
    {
        try {
            $sessions = $stripe->recentCheckoutSessions($gym, $since->getTimestamp());
        } catch (\Throwable $e) {
            $this->problems++;

            return [[$this->gymLabel($gym), '-', '-', '-', '-', '-', 'Could not list checkouts: '.$e->getMessage()]];
        }

        $known = $this->recordedStripeIds((int) $gym->id, $since);
        $rows = [];

        foreach ($sessions as $session) {
            $currency = strtoupper((string) data_get($session, 'currency', ''));
            if ((string) data_get($session, 'payment_status') !== 'paid'
                || ! StripeMinorUnits::isZeroDecimal($currency)
                || (int) data_get($session, 'amount_total', 0) <= 0) {
                continue;
            }

            $sessionId = (string) data_get($session, 'id', '');
            $intent = data_get($session, 'payment_intent');
            $intentId = is_object($intent) ? (string) data_get($intent, 'id', '') : (string) $intent;

            if (isset($known[$sessionId]) || ($intentId !== '' && isset($known[$intentId]))) {
                continue;
            }

            $this->problems++;
            $created = (int) data_get($session, 'created', 0);
            $rows[] = [
                $this->gymLabel($gym),
                $sessionId,
                $created > 0 ? date('Y-m-d H:i', $created) : '-',
                $currency,
                $this->amount(StripeMinorUnits::toAmount(data_get($session, 'amount_total', 0), $currency)),
                (string) (data_get($session, 'metadata.member_id') ?: '-'),
                (string) (data_get($session, 'metadata.source') ?: '-'),
            ];
        }

        return $rows;
    }

    /**
     * Every Stripe id a payment here was filed under, whatever its status.
     *
     * @return array<string, true>
     */
    private function recordedStripeIds(int $gymId, \DateTimeInterface $since): array
    {
        $known = [];

        Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where('payment_provider', 'stripe')
            ->where('created_at', '>=', \Illuminate\Support\Carbon::instance($since)->subDays(2))
            ->select(['id', 'provider_payment_id', 'metadata'])
            ->orderBy('id')
            ->chunk(500, function ($payments) use (&$known): void {
                foreach ($payments as $payment) {
                    foreach ([
                        (string) $payment->provider_payment_id,
                        (string) data_get($payment->metadata, 'stripe_checkout_session_id', ''),
                        (string) data_get($payment->metadata, 'stripe_payment_intent_id', ''),
                    ] as $id) {
                        if (trim($id) !== '') {
                            $known[trim($id)] = true;
                        }
                    }
                }
            });

        return $known;
    }

    /**
     * Ids set aside from an account the gym no longer uses, among $gymIds
     * (null: every gym). Ids put back when the gym moved back to their
     * account are left out: they are in use again.
     *
     * @param  array<int, int>|null  $gymIds
     * @return array<int, array<int, string>>
     */
    private function previousAccountRows(?array $gymIds): array
    {
        if (! MemberBillingProfile::storageReady(false)) {
            return [];
        }

        $key = StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY;
        $rows = [];

        MemberBillingProfile::query()
            ->withoutGlobalScopes()
            ->where('provider', 'stripe')
            ->when($gymIds !== null, fn ($query) => $query->whereIn('gym_id', $gymIds))
            ->where('metadata', 'like', '%'.$key.'%')
            ->orderBy('id')
            ->chunkById(500, function ($profiles) use (&$rows, $key): void {
                foreach ($profiles as $profile) {
                    $entries = data_get($profile->metadata, $key, []);
                    $newCard = trim((string) data_get($profile->metadata, 'payment_method_id', '')) !== '' ? 'yes' : 'no';

                    foreach (is_array($entries) ? $entries : [] as $entry) {
                        if (! is_array($entry) || isset($entry['restored_at'])) {
                            continue;
                        }

                        $subscriptionId = trim((string) data_get($entry, 'subscription_id', ''));
                        if ($subscriptionId !== '') {
                            $this->problems++;
                            $this->leftSubscriptions++;

                            // Only while this profile still tracks it: one the
                            // website checkout replaced is not tracked here, and
                            // needs cancelling in the old account only.
                            if (trim((string) $profile->provider_subscription_id) === $subscriptionId
                                && ! in_array(strtolower(trim((string) $profile->subscription_status)), self::ENDED_SUBSCRIPTION_STATUSES, true)) {
                                $this->stopCommands[] = sprintf(
                                    'php artisan members:mark-billing-stopped %d --gym=%d --subscription=%s --force --apply',
                                    (int) $profile->user_id,
                                    (int) $profile->gym_id,
                                    $subscriptionId
                                );
                            }
                        }

                        $card = trim((string) data_get($entry, 'card_last4', ''));
                        $rows[] = [
                            (string) $profile->gym_id,
                            (string) $profile->user_id,
                            (string) (data_get($entry, 'account_id') ?: 'not known'),
                            (string) (data_get($entry, 'customer_id') ?: '-'),
                            $card !== '' ? trim(data_get($entry, 'card_brand', '').' '.$card) : (data_get($entry, 'payment_method_id') ? 'saved card' : '-'),
                            (string) (data_get($entry, 'subscription_id') ?: '-'),
                            substr((string) data_get($entry, 'set_aside_at', ''), 0, 10) ?: '-',
                            $newCard,
                        ];
                    }
                }
            });

        return $rows;
    }

    /**
     * @return array{0: string, 1: string} the Stripe resource and its id
     */
    private function stripeObjectFor(Payment $payment): array
    {
        $providerId = trim((string) $payment->provider_payment_id);
        $intentId = trim((string) data_get($payment->metadata, 'stripe_payment_intent_id', ''));
        $sessionId = trim((string) data_get($payment->metadata, 'stripe_checkout_session_id', ''));

        return match (true) {
            str_starts_with($providerId, 'pi_') => ['paymentIntents', $providerId],
            str_starts_with($intentId, 'pi_') => ['paymentIntents', $intentId],
            str_starts_with($providerId, 'cs_') => ['checkout.sessions', $providerId],
            str_starts_with($sessionId, 'cs_') => ['checkout.sessions', $sessionId],
            str_starts_with($providerId, 'in_') => ['invoices', $providerId],
            default => ['', ''],
        };
    }

    /**
     * @return array{problem: bool, label: string}
     */
    private function verdict(int $stripeMinor, ?int $expectedMinor, string $hundredTimes, string $different): array
    {
        return match (true) {
            $expectedMinor === null => ['problem' => true, 'label' => 'No plan found to compare with'],
            $stripeMinor === $expectedMinor => ['problem' => false, 'label' => 'OK'],
            $expectedMinor > 0 && $stripeMinor === $expectedMinor * 100 => ['problem' => true, 'label' => $hundredTimes],
            default => ['problem' => true, 'label' => $different],
        };
    }

    private function memberPlan(int $gymId, int $userId): ?MembershipPlan
    {
        $membership = Membership::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where('user_id', $userId)
            ->orderByRaw("CASE WHEN status IN ('active', 'pending') THEN 0 ELSE 1 END")
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        return $membership ? $this->planById((int) $membership->membership_plan_id) : null;
    }

    private function planById(int $planId): ?MembershipPlan
    {
        return $planId > 0
            ? MembershipPlan::query()->withoutGlobalScopes()->find($planId)
            : null;
    }

    private function gymLabel(Gym $gym): string
    {
        return $gym->id.' '.trim((string) $gym->name);
    }

    private function amount(float $amount): string
    {
        return number_format($amount, floor($amount) === $amount ? 0 : 2, '.', ',');
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string>>  $rows
     */
    private function section(string $title, array $headers, array $rows): void
    {
        $this->info($title);

        if ($rows === []) {
            $this->line('None found.');
        } else {
            $this->table($headers, $rows);
        }

        $this->newLine();
    }
}
