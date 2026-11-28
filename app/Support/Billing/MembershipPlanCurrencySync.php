<?php

namespace App\Support\Billing;

use App\Models\Gym;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a gym's membership plans in the gym's own currency.
 *
 * The owner sees plan prices in the gym's currency, but members are charged
 * in the plan's. Plans saved in GBP for a euro gym therefore charged members
 * in pounds. Moving a plan is not always safe, though: renewals, Direct Debit
 * mandates and saved cards are all charged in the plan's currency, so moving
 * a plan that members already pay on would send a GBP mandate a euro charge
 * (GoCardless refuses it and the member is locked out) or charge a card in a
 * currency nobody agreed to.
 *
 * So plans move only while nobody is paying on them in their old currency.
 * Otherwise they stay as they are and a warning names them for manual review,
 * so the change can be agreed with the owner first. Once the owner agrees,
 * `php artisan membership-plans:follow-gym-currency {gym} --force` moves them.
 *
 * A checkout still in progress does not hold the plans. This only runs when
 * the gym's currency changes, so a hold lasts until someone moves the plans
 * by hand, and one abandoned checkout would have kept the gym charging in
 * the wrong currency for good. The command does wait for them before it
 * moves anything (plansOffGymCurrency() counts them), as a forced move
 * happens at gyms that are busy collecting.
 */
final class MembershipPlanCurrencySync
{
    /**
     * A payment in the old currency this recent means the gym is still
     * collecting in it.
     */
    public const RECENT_PAYMENT_DAYS = 90;

    /**
     * How long a checkout with no expiry of its own counts as in progress: a
     * Stripe checkout page stays open for 24 hours.
     */
    public const PENDING_CHECKOUT_HOURS = 24;

    /**
     * Billing intent states that mean a checkout is still going: 'pending'
     * until the member pays, 'processing' once a card is on a card reader.
     */
    private const IN_PROGRESS_CHECKOUT_STATUSES = ['pending', 'processing'];

    /**
     * Subscription states at Stripe or GoCardless that no longer collect, as
     * MembershipRenewalChargeService reads them. Any other state is running.
     */
    private const ENDED_SUBSCRIPTION_STATUSES = [
        'cancelled',
        'canceled',
        'expired',
        'finished',
        'unpaid',
        'incomplete_expired',
    ];

    /**
     * Mandate states GoCardless can no longer collect on, as
     * MembershipBillingStateService reads them.
     */
    private const DEAD_MANDATE_STATUSES = ['cancelled', 'failed', 'expired'];

    /**
     * Mandate states that GoCardless can still collect on.
     */
    private const LIVE_MANDATE_STATUSES = [
        'active',
        'submitted',
        'pending_submission',
        'pending_customer_approval',
    ];

    /**
     * The name the connection to a gym's own database is registered under
     * while this class uses it.
     */
    private const GYM_DATASET_CONNECTION = 'plan_currency_gym_dataset';

    /**
     * Put the gym's plans, deleted ones included, on the gym's currency. Plans
     * are taken one old currency at a time, and a currency that members still
     * pay in is left alone.
     *
     * 'live' says, per old currency, what is still collecting in it.
     * 'renewals' says, per old currency with members renewing on it, how
     * they pay (see renewalsByPaymentMethod()), which decides what moving the
     * plans does to them.
     *
     * @param  string|null  $connection  where the gym's plans, memberships and
     *                                   payments live; null for the default
     * @param  bool  $force  move plans that members still pay on as well; only
     *                       once the owner has agreed the switch
     * @param  bool  $dryRun  work out what would move and write nothing
     * @return array{moved: list<int>, held: list<int>, live: array<string, array<string, int>>, renewals: array<string, array<string, int>>}
     */
    public static function align(
        int $gymId,
        mixed $gymCurrency,
        ?string $connection = null,
        string $trigger = 'gym_currency_changed',
        bool $force = false,
        bool $dryRun = false,
    ): array {
        $result = ['moved' => [], 'held' => [], 'live' => [], 'renewals' => []];

        $target = self::normalise($gymCurrency);
        if ($gymId <= 0 || $target === null) {
            return $result;
        }

        $db = DB::connection($connection);
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable('membership_plans') || ! $schema->hasColumn('membership_plans', 'currency')) {
            return $result;
        }

        $plans = $db->table('membership_plans')
            ->where('gym_id', $gymId)
            ->where(function ($query) use ($target): void {
                $query->whereNull('currency')->orWhere('currency', '!=', $target);
            })
            ->orderBy('id')
            ->get(['id', 'currency']);

        if ($plans->isEmpty()) {
            return $result;
        }

        // A plan with no currency is charged in GBP, the column default.
        $byOldCurrency = $plans->groupBy(
            fn (object $plan): string => strtoupper(trim((string) ($plan->currency ?? ''))) ?: 'GBP'
        );

        foreach ($byOldCurrency as $oldCurrency => $group) {
            $planIds = $group->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
            $live = self::liveCollections($db, $gymId, (string) $oldCurrency, $planIds);
            if ($live !== []) {
                $result['live'][(string) $oldCurrency] = $live;
            }
            if (($live['renewing_memberships'] ?? 0) > 0) {
                $result['renewals'][(string) $oldCurrency] = self::renewalsByPaymentMethod($db, $gymId, $planIds);
            }

            if ($dryRun) {
                if ($live !== [] && ! $force) {
                    array_push($result['held'], ...$planIds);
                } else {
                    array_push($result['moved'], ...$planIds);
                }

                continue;
            }

            if ($live !== [] && ! $force) {
                Log::warning('Membership plans kept in their old currency because members still pay in it. Needs manual review: agree the switch with the owner, then run php artisan membership-plans:follow-gym-currency {gym} --force on the node that hosts the gym.', [
                    'gym_id' => $gymId,
                    'gym_currency' => $target,
                    'plan_currency' => (string) $oldCurrency,
                    'plan_ids' => $planIds,
                    'trigger' => $trigger,
                    'renewals' => $result['renewals'][(string) $oldCurrency] ?? [],
                ] + $live);

                array_push($result['held'], ...$planIds);

                continue;
            }

            $db->table('membership_plans')
                ->whereIn('id', $planIds)
                ->update(['currency' => $target, 'updated_at' => now()]);

            $context = [
                'gym_id' => $gymId,
                'currency' => $target,
                'trigger' => $trigger,
                'plans' => $group->map(fn (object $plan): array => [
                    'id' => (int) $plan->id,
                    'was' => $plan->currency,
                ])->values()->all(),
            ];

            if ($live !== []) {
                // Forced: members can now be charged in a currency they did
                // not join in, so this is a warning, with what was still
                // collecting in the old currency at the time.
                Log::warning('Moved membership plans onto the gym currency although members still pay in the old one (forced after manual review)', $context + $live + [
                    'renewals' => $result['renewals'][(string) $oldCurrency] ?? [],
                ]);
            } else {
                Log::info('Moved membership plans onto the gym currency', $context);
            }

            array_push($result['moved'], ...$planIds);
        }

        return $result;
    }

    /**
     * align() for one gym, run where that gym's plans are kept.
     *
     * A gym on its own database keeps its plans there, not on whatever
     * connection happens to be current. An admin edit, and the admin's copy
     * of the gym arriving at its hosting node, run with no gym open, so the
     * current connection was the node's own database and the gym's plans were
     * never looked at.
     *
     * @return array{moved: list<int>, held: list<int>, live: array<string, array<string, int>>, renewals: array<string, array<string, int>>}
     */
    public static function alignForGym(Gym $gym, string $trigger = 'gym_currency_changed', bool $force = false, bool $dryRun = false): array
    {
        return self::onGymDataset(
            $gym,
            fn (?string $connection): array => self::align((int) $gym->id, $gym->currency, $connection, $trigger, $force, $dryRun),
        );
    }

    /**
     * The gym's plans, deleted ones included, that are not in the gym's
     * currency. Right after a currency change these are the ones kept back
     * for review.
     *
     * 'pending_checkouts' counts checkouts on the plan that are still in
     * progress (see pendingCheckoutCounts()).
     *
     * @return list<array{id: int, name: string, currency: string, deleted: bool, pending_checkouts: int}>
     */
    public static function plansOffGymCurrency(Gym $gym): array
    {
        $target = self::normalise($gym->currency);
        if ($target === null || (int) $gym->id <= 0) {
            return [];
        }

        return self::onGymDataset($gym, function (?string $connection) use ($gym, $target): array {
            $db = DB::connection($connection);
            $schema = $db->getSchemaBuilder();
            if (! $schema->hasTable('membership_plans') || ! $schema->hasColumn('membership_plans', 'currency')) {
                return [];
            }

            $hasDeletedAt = $schema->hasColumn('membership_plans', 'deleted_at');
            $columns = $hasDeletedAt ? ['id', 'name', 'currency', 'deleted_at'] : ['id', 'name', 'currency'];

            $plans = $db->table('membership_plans')
                ->where('gym_id', (int) $gym->id)
                ->where(function ($query) use ($target): void {
                    $query->whereNull('currency')->orWhere('currency', '!=', $target);
                })
                ->orderBy('id')
                ->get($columns);

            $pending = self::pendingCheckoutCounts(
                $db,
                (int) $gym->id,
                $plans->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            );

            return $plans
                ->map(fn (object $plan): array => [
                    'id' => (int) $plan->id,
                    'name' => (string) ($plan->name ?? ''),
                    // A plan with no currency is charged in GBP, the column default.
                    'currency' => self::normalise($plan->currency ?? null) ?? 'GBP',
                    'deleted' => $hasDeletedAt && $plan->deleted_at !== null,
                    'pending_checkouts' => $pending[(int) $plan->id] ?? 0,
                ])
                ->values()
                ->all();
        });
    }

    /**
     * Checkouts still in progress on these plans, by plan id: billing intents
     * still pending, or processing on a card reader, that have not expired.
     * One with no expiry counts for PENDING_CHECKOUT_HOURS after it started,
     * as long as a Stripe checkout page stays open. Read only.
     *
     * Moving a plan while one is in progress can go wrong: a GoCardless
     * checkout builds the member's subscription from the plan's currency when
     * it completes, so after a move that no longer matches the mandate and
     * the payment it has just taken is left unrecorded. A card reader payment
     * is checked against the plan's currency once the card is taken, so the
     * card is charged and the registration refused.
     *
     * Not counted: kiosk registrations paid on the hosted card page or by
     * PayPal. They keep no billing intent, so nothing here can see them, but
     * they too are checked against the plan's currency when they come back.
     * That is why moving plans by hand is best left until the gym is closed.
     *
     * @param  list<int>  $planIds
     * @return array<int, int>
     */
    private static function pendingCheckoutCounts(ConnectionInterface $db, int $gymId, array $planIds): array
    {
        $schema = $db->getSchemaBuilder();
        if ($planIds === []
            || ! $schema->hasTable('billing_intents')
            || ! $schema->hasColumns('billing_intents', ['gym_id', 'membership_plan_id', 'status', 'expires_at', 'created_at'])) {
            return [];
        }

        $now = now();

        return $db->table('billing_intents')
            ->where('gym_id', $gymId)
            ->whereIn('membership_plan_id', $planIds)
            ->whereIn('status', self::IN_PROGRESS_CHECKOUT_STATUSES)
            ->where(function ($query) use ($now): void {
                $query->where('expires_at', '>', $now)
                    ->orWhere(function ($query) use ($now): void {
                        $query->whereNull('expires_at')
                            ->where('created_at', '>=', $now->copy()->subHours(self::PENDING_CHECKOUT_HOURS));
                    });
            })
            ->groupBy('membership_plan_id')
            ->selectRaw('membership_plan_id, COUNT(*) AS checkouts')
            ->pluck('checkouts', 'membership_plan_id')
            ->mapWithKeys(fn ($count, $planId): array => [(int) $planId => (int) $count])
            ->all();
    }

    /**
     * Whether this is the admin node and the gym is hosted on another node.
     * The admin then only keeps the gym's directory entry. Its plans live on
     * the hosting node, which moves them itself when the admin's change
     * reaches it.
     */
    public static function gymIsHostedOnAnotherNode(Gym $gym): bool
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return false;
        }

        $gym->loadMissing('serverNode');

        return $gym->serverNode !== null && ! $gym->serverNode->is_admin_node;
    }

    /**
     * Run $callback with the connection that holds this gym's plans: null for
     * the node's own database, or a connection to the gym's own database when
     * this node keeps each gym in a database of its own.
     *
     * @template T
     *
     * @param  callable(?string): T  $callback
     * @return T
     */
    private static function onGymDataset(Gym $gym, callable $callback): mixed
    {
        $database = self::gymDatasetDatabase($gym);
        if ($database === null) {
            return $callback(null);
        }

        $tenantConnection = (string) config('tenancy.tenant_connection', 'tenant');
        $base = config("database.connections.{$tenantConnection}");
        if (! is_array($base)) {
            throw new \RuntimeException("The tenant connection '{$tenantConnection}' is not configured.");
        }

        // Already open on this gym's database: the owner is saving their own
        // settings.
        if (app()->has('tenant_connection_name')
            && app('tenant_connection_name') === $tenantConnection
            && (string) ($base['database'] ?? '') === $database) {
            return $callback($tenantConnection);
        }

        // A connection of its own, so a gym context already open for another
        // gym stays pointed where it was. Its session clock follows PHP's, as
        // TenantContext keeps the tenant connection's, so a time written here
        // reads back the same as anywhere else.
        Config::set('database.connections.'.self::GYM_DATASET_CONNECTION, array_merge($base, [
            'database' => $database,
            'timezone' => now()->format('P'),
        ]));
        DB::purge(self::GYM_DATASET_CONNECTION);

        try {
            return $callback(self::GYM_DATASET_CONNECTION);
        } finally {
            DB::purge(self::GYM_DATASET_CONNECTION);
        }
    }

    /**
     * The gym's own database when this node keeps each gym, or each network
     * that shares its data, in a database of its own; otherwise null. The
     * same rule TenantContext uses to open a request at the gym.
     */
    private static function gymDatasetDatabase(Gym $gym): ?string
    {
        if ((string) config('tenancy.mode') !== 'multi_db') {
            return null;
        }

        $network = $gym->gymNetwork;
        $name = $network && $network->share_dataset
            ? ((string) $network->tenant_database ?: 'net_'.str_replace('-', '', (string) $network->uuid))
            : (string) $gym->tenant_database;
        $name = trim($name);

        return $name !== '' ? $name : null;
    }

    /**
     * A three-letter code in capitals, or null when there is none.
     */
    public static function normalise(mixed $currency): ?string
    {
        $code = strtoupper(trim((string) ($currency ?? '')));

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : null;
    }

    /**
     * How the members renewing on these plans pay, which decides what moving
     * the plans to another currency does to them. Read only.
     *
     * The same tests MembershipRenewalChargeService runs on the day:
     * - a subscription still running at Stripe or GoCardless collects on its
     *   own, in the currency it was set up in, until it is set up again
     *   ('card_subscriptions', 'direct_debit_subscriptions');
     * - anyone else the gym charges itself, in the plan's currency, on a live
     *   Direct Debit mandate ('mandates') or a saved card ('saved_cards'). A
     *   retry of a payment that already failed keeps that payment's currency;
     * - with neither, nothing is charged automatically ('nothing_saved').
     *
     * Counted per membership, as renewals are.
     *
     * @param  list<int>  $planIds
     * @return array{card_subscriptions: int, direct_debit_subscriptions: int, mandates: int, saved_cards: int, nothing_saved: int}
     */
    private static function renewalsByPaymentMethod(ConnectionInterface $db, int $gymId, array $planIds): array
    {
        $counts = [
            'card_subscriptions' => 0,
            'direct_debit_subscriptions' => 0,
            'mandates' => 0,
            'saved_cards' => 0,
            'nothing_saved' => 0,
        ];

        $schema = $db->getSchemaBuilder();
        if ($planIds === []
            || ! $schema->hasTable('memberships')
            || ! $schema->hasColumns('memberships', ['gym_id', 'membership_plan_id', 'user_id', 'status', 'auto_renew'])) {
            return $counts;
        }

        $hasLegacyMandate = $schema->hasColumn('memberships', 'gocardless_mandate_id');
        $renewing = $db->table('memberships')
            ->where('gym_id', $gymId)
            ->whereIn('membership_plan_id', $planIds)
            ->whereIn('status', ['active', 'paused'])
            ->where('auto_renew', true);
        if ($schema->hasColumn('memberships', 'deleted_at')) {
            $renewing->whereNull('deleted_at');
        }
        $memberships = $renewing->get($hasLegacyMandate ? ['user_id', 'gocardless_mandate_id'] : ['user_id']);
        if ($memberships->isEmpty()) {
            return $counts;
        }

        // Each member's Direct Debit and card profile at this gym, the first
        // of each, as MemberBillingProfile::findForGymMember() reads them.
        $profiles = [];
        $profileColumns = ['id', 'user_id', 'provider', 'provider_mandate_id', 'provider_subscription_id', 'mandate_status', 'subscription_status', 'metadata'];
        if ($schema->hasTable('member_billing_profiles')
            && $schema->hasColumns('member_billing_profiles', array_merge(['gym_id'], $profileColumns))) {
            foreach ($memberships->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->chunk(500) as $userIds) {
                $rows = $db->table('member_billing_profiles')
                    ->where('gym_id', $gymId)
                    ->whereIn('provider', ['gocardless', 'stripe'])
                    ->whereIn('user_id', $userIds->values()->all())
                    ->orderBy('id')
                    ->get($profileColumns);
                foreach ($rows as $row) {
                    $profiles[(int) $row->user_id][(string) $row->provider] ??= $row;
                }
            }
        }

        $filled = static fn (mixed $value): bool => trim((string) ($value ?? '')) !== '';
        $running = static fn (?object $profile): bool => $profile !== null
            && $filled($profile->provider_subscription_id)
            && ! in_array(strtolower(trim((string) $profile->subscription_status)), self::ENDED_SUBSCRIPTION_STATUSES, true);

        foreach ($memberships as $membership) {
            $mandate = $profiles[(int) $membership->user_id]['gocardless'] ?? null;
            $card = $profiles[(int) $membership->user_id]['stripe'] ?? null;
            $cardMetadata = $card !== null ? json_decode((string) ($card->metadata ?? ''), true) : null;

            $method = match (true) {
                $mandate !== null
                    && $filled($mandate->provider_mandate_id)
                    && ! in_array(strtolower(trim((string) $mandate->mandate_status)), self::DEAD_MANDATE_STATUSES, true) => 'mandates',
                $card !== null && is_array($cardMetadata) && $filled($cardMetadata['payment_method_id'] ?? null) => 'saved_cards',
                // From before billing profiles: the mandate id on the membership.
                $mandate === null && $hasLegacyMandate && $filled($membership->gocardless_mandate_id) => 'mandates',
                default => 'nothing_saved',
            };

            // A running subscription is looked for on the method's own
            // profile first, as the renewal does.
            $candidates = $method === 'saved_cards'
                ? ['card_subscriptions' => $card, 'direct_debit_subscriptions' => $mandate]
                : ['direct_debit_subscriptions' => $mandate, 'card_subscriptions' => $card];
            foreach ($candidates as $kind => $profile) {
                if ($running($profile)) {
                    $method = $kind;

                    break;
                }
            }

            $counts[$method]++;
        }

        return $counts;
    }

    /**
     * What is still collecting in the old currency for these plans: members
     * set to renew on them, recent payments in that currency at the gym, and
     * live Direct Debit mandates of members on them. Empty when nothing is.
     *
     * @param  list<int>  $planIds
     * @return array<string, int>
     */
    private static function liveCollections(ConnectionInterface $db, int $gymId, string $currency, array $planIds): array
    {
        $schema = $db->getSchemaBuilder();
        $found = [];

        // A table this check cannot read counts as live: without it there is
        // no telling whether anyone pays on these plans.
        $unreadable = static fn (string $table, array $columns): bool => $schema->hasTable($table)
            && ! $schema->hasColumns($table, $columns);
        foreach ([
            'memberships' => ['gym_id', 'membership_plan_id', 'user_id', 'status', 'auto_renew'],
            'payments' => ['gym_id', 'currency', 'status', 'created_at'],
            'member_billing_profiles' => ['gym_id', 'user_id', 'provider', 'mandate_status'],
        ] as $table => $columns) {
            if ($unreadable($table, $columns)) {
                $found['unreadable_'.$table] = 1;
            }
        }
        if ($found !== []) {
            return $found;
        }

        if ($schema->hasTable('memberships')) {
            // Renewals are charged in the plan's currency, a paused member's
            // too once they come back.
            $renewing = $db->table('memberships')
                ->where('gym_id', $gymId)
                ->whereIn('membership_plan_id', $planIds)
                ->whereIn('status', ['active', 'paused'])
                ->where('auto_renew', true);
            if ($schema->hasColumn('memberships', 'deleted_at')) {
                $renewing->whereNull('deleted_at');
            }

            $count = $renewing->count();
            if ($count > 0) {
                $found['renewing_memberships'] = $count;
            }
        }

        if ($schema->hasTable('payments')) {
            $payments = $db->table('payments')
                ->where('gym_id', $gymId)
                ->where('currency', $currency)
                ->whereIn('status', ['succeeded', 'pending', 'processing'])
                ->where('created_at', '>=', now()->subDays(self::RECENT_PAYMENT_DAYS));
            if ($schema->hasColumn('payments', 'deleted_at')) {
                $payments->whereNull('deleted_at');
            }

            $count = $payments->count();
            if ($count > 0) {
                $found['recent_payments'] = $count;
            }
        }

        if ($schema->hasTable('member_billing_profiles') && $schema->hasTable('memberships')) {
            $membersOnPlans = $db->table('memberships')
                ->select('user_id')
                ->where('gym_id', $gymId)
                ->whereIn('membership_plan_id', $planIds)
                ->whereNotIn('status', ['cancelled', 'expired']);
            if ($schema->hasColumn('memberships', 'deleted_at')) {
                $membersOnPlans->whereNull('deleted_at');
            }

            $count = $db->table('member_billing_profiles')
                ->where('gym_id', $gymId)
                ->where('provider', 'gocardless')
                ->whereIn('mandate_status', self::LIVE_MANDATE_STATUSES)
                ->whereIn('user_id', $membersOnPlans)
                ->count();
            if ($count > 0) {
                $found['live_mandates'] = $count;
            }
        }

        return $found;
    }
}
