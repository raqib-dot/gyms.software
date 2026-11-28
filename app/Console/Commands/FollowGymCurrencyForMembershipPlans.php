<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Support\Billing\MembershipPlanCurrencySync;
use Illuminate\Console\Command;

/**
 * Moves a gym's membership plans onto the gym's currency by hand.
 *
 * When a gym changes currency its plans follow, except plans members still
 * pay on in the old currency: their renewals, cards and Direct Debit mandates
 * are charged in the plan's currency, so those plans are held and logged as
 * "Needs manual review". This is how support looks at them and, once the
 * owner has agreed the switch, moves them.
 *
 * Nothing moves while a checkout on a plan that would move is still in
 * progress: a GoCardless checkout completing after the move takes the first
 * payment and then cannot set up the subscription. --dry-run shows how many
 * are open. Kiosk sign-ups paid on the hosted card page or by PayPal cannot
 * be seen, so moving plans is best left until the gym is closed.
 *
 * For plans members still pay on, it says what a move does to their money,
 * by how they pay: the gym's own renewals charge saved cards and Direct Debit
 * mandates in the plan's new currency, while subscriptions already running at
 * Stripe or GoCardless keep their old one until they are set up again.
 *
 * Run it on the node that hosts the gym, where the gym's plans are kept.
 */
class FollowGymCurrencyForMembershipPlans extends Command
{
    protected $signature = 'membership-plans:follow-gym-currency
        {gym? : the gym id or uuid on this server}
        {--all : check every gym on this server}
        {--dry-run : only show what would move}
        {--force : also move plans that members still pay on in the old currency, once the owner has agreed}';

    protected $description = 'Move membership plans onto their gym\'s currency, and list the ones kept back for review';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $all = (bool) $this->option('all');
        $gymKey = trim((string) ($this->argument('gym') ?? ''));

        if ($all && $gymKey !== '') {
            $this->error('Name one gym or use --all, not both.');

            return self::FAILURE;
        }

        // Forcing charges members in a currency they did not join in, which
        // needs the owner's agreement: that is given one gym at a time.
        if ($all && $force) {
            $this->error('--force works on one gym at a time. Name the gym.');

            return self::FAILURE;
        }

        if (! $all && $gymKey === '') {
            $this->error('Name a gym by id or uuid, or use --all.');

            return self::FAILURE;
        }

        if ($all) {
            $gyms = Gym::query()->orderBy('id')->get();
        } else {
            $gym = Gym::query()
                ->when(
                    ctype_digit($gymKey),
                    fn ($query) => $query->whereKey((int) $gymKey),
                    fn ($query) => $query->where('uuid', $gymKey),
                )
                ->first();

            if (! $gym instanceof Gym) {
                $this->error("No gym {$gymKey} on this server.");

                return self::FAILURE;
            }

            $gyms = collect([$gym]);
        }

        $trigger = $force ? 'artisan_forced' : 'artisan';
        $failed = 0;
        $waiting = 0;
        $checked = 0;
        $skippedRemote = 0;
        $skippedNoCurrency = 0;

        foreach ($gyms as $gym) {
            $label = sprintf('Gym %d (%s)', (int) $gym->id, (string) $gym->name);

            // The admin node only keeps a directory entry for a gym hosted
            // elsewhere. Its plans are on the hosting node.
            if (MembershipPlanCurrencySync::gymIsHostedOnAnotherNode($gym)) {
                $skippedRemote++;
                if (! $all) {
                    $this->warn("{$label} is hosted on another server. Run this there.");
                }

                continue;
            }

            if (MembershipPlanCurrencySync::normalise($gym->currency) === null) {
                $skippedNoCurrency++;
                if (! $all) {
                    $this->warn("{$label} has no usable currency, so its plans were left alone.");
                }

                continue;
            }

            try {
                $plans = MembershipPlanCurrencySync::plansOffGymCurrency($gym);
                if ($plans === []) {
                    if (! $all) {
                        $this->info("{$label}: every plan is already in {$gym->currency}.");
                    }

                    continue;
                }

                $pendingCheckouts = array_sum(array_column($plans, 'pending_checkouts'));

                // A GoCardless checkout that completes after its plan moved
                // builds the subscription in the new currency, which the
                // mandate cannot take: the first payment is collected and
                // then left unrecorded. A card reader payment is refused
                // after the card is charged. So nothing moves while a plan
                // that would move has one open. Plans kept back stay as they
                // are, so their checkouts do not matter here.
                if (! $dryRun) {
                    $wouldMove = array_flip(MembershipPlanCurrencySync::alignForGym($gym, $trigger, $force, true)['moved']);
                    $blocking = array_sum(array_map(
                        static fn (array $plan): int => isset($wouldMove[$plan['id']]) ? $plan['pending_checkouts'] : 0,
                        $plans,
                    ));

                    if ($blocking > 0) {
                        $waiting++;
                        $this->line('');
                        $this->error(sprintf(
                            '%s: %d %s on these plans %s still in progress, so nothing was moved. '
                            .'Run this again when --dry-run shows none.',
                            $label,
                            $blocking,
                            $blocking === 1 ? 'checkout' : 'checkouts',
                            $blocking === 1 ? 'is' : 'are',
                        ));

                        continue;
                    }
                }

                $result = MembershipPlanCurrencySync::alignForGym($gym, $trigger, $force, $dryRun);
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$label}: {$e->getMessage()}");
                $failed++;

                continue;
            }

            $checked++;
            $moved = array_flip($result['moved']);
            $movedWord = $dryRun ? 'would move' : 'moved';
            $keptWord = $dryRun ? 'would be kept' : 'kept';

            $this->line('');
            $this->info("{$label}, currency {$gym->currency}");
            $this->table(
                ['Plan', 'Name', 'Currency', 'Checkouts in progress', 'Result'],
                array_map(static fn (array $plan): array => [
                    $plan['id'],
                    $plan['name'].($plan['deleted'] ? ' (deleted)' : ''),
                    $plan['currency'],
                    $plan['pending_checkouts'],
                    isset($moved[$plan['id']])
                        ? $movedWord
                        : "{$keptWord}, members still pay in {$plan['currency']}",
                ], $plans),
            );

            foreach ($result['live'] as $oldCurrency => $live) {
                $this->line(sprintf(
                    '  Still collecting in %s: %s',
                    $oldCurrency,
                    implode(', ', array_map(
                        static fn (string $what, int $count): string => str_replace('_', ' ', $what).' '.$count,
                        array_keys($live),
                        array_values($live),
                    )),
                ));
            }

            $this->line(
                "  Checkouts in progress on these plans: {$pendingCheckouts}. Nothing moves while a plan that would move has one. "
                .'Kiosk sign-ups paying on the card page or by PayPal are not counted, so move plans when the gym is closed.'
            );

            // What moving plans members still pay on does to their money. On
            // a forced run it has happened; otherwise it is what --force does.
            $forcedMove = $force && ! $dryRun;
            foreach (array_keys($result['live']) as $oldCurrency) {
                $this->line($forcedMove
                    ? "  What moving the plans from {$oldCurrency} means for members' money:"
                    : "  If the plans in {$oldCurrency} are moved with --force:");

                $notes = $this->moneyNotes(
                    (string) $oldCurrency,
                    (string) $gym->currency,
                    $result['renewals'][$oldCurrency] ?? [],
                    $forcedMove,
                );
                foreach ($notes as $note) {
                    $forcedMove ? $this->warn('  - '.$note) : $this->line('  - '.$note);
                }
            }

            if ($result['held'] !== []) {
                $this->line("  Once the owner agrees, run this again for gym {$gym->id} with --force.");
            }
        }

        if ($all) {
            $this->line('');
            if ($checked === 0 && $skippedRemote === 0 && $skippedNoCurrency === 0 && $failed === 0) {
                $this->info('Every gym\'s plans are already in the gym\'s currency.');
            } else {
                $this->info($checked === 0
                    ? 'No gym checked here has plans in another currency.'
                    : "Found {$checked} ".($checked === 1 ? 'gym' : 'gyms').' with plans in another currency.');
            }
            if ($skippedRemote > 0) {
                $this->warn("Skipped {$skippedRemote} ".($skippedRemote === 1 ? 'gym' : 'gyms').' hosted on other servers: run this there.');
            }
            if ($skippedNoCurrency > 0) {
                $this->warn("Skipped {$skippedNoCurrency} ".($skippedNoCurrency === 1 ? 'gym' : 'gyms').' with no usable currency.');
            }
            if ($waiting > 0) {
                $this->error("Moved nothing at {$waiting} ".($waiting === 1 ? 'gym' : 'gyms').' with a checkout in progress: run this again later.');
            }
            if ($failed > 0) {
                $this->error("Could not check {$failed} ".($failed === 1 ? 'gym' : 'gyms').': see the errors above.');
            }
        }

        return $failed > 0 || $waiting > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * What moving plans from $old to $new does to the money of members on
     * them, by how they pay. Renewals the gym charges itself read the plan's
     * currency, but a retry of a payment that already failed keeps that
     * payment's currency; a subscription already running at Stripe or
     * GoCardless was set up in the old one and keeps it.
     *
     * @param  array<string, int>  $renewals  as MembershipPlanCurrencySync::align() counts them
     * @return list<string>
     */
    private function moneyNotes(string $old, string $new, array $renewals, bool $moved): array
    {
        $members = static fn (int $count): string => $count.' '.($count === 1 ? 'member' : 'members');

        $notes = [$moved ? "New sign-ups on these plans now pay in {$new}." : "New sign-ups pay in {$new}."];

        if (($count = (int) ($renewals['saved_cards'] ?? 0)) > 0) {
            $notes[] = $members($count)." renewing on a saved card: the card is charged in {$new} from the next renewal.";
        }

        if (($count = (int) ($renewals['mandates'] ?? 0)) > 0) {
            $notes[] = $members($count)." renewing on a Direct Debit mandate: the next charge is in {$new}, which a mandate set up in {$old} cannot take. "
                .'GoCardless refuses it, and the member goes into payment failed and is stopped at the kiosk. '
                ."Replace the mandate before the member's next due date.";
        }

        if ((int) ($renewals['saved_cards'] ?? 0) + (int) ($renewals['mandates'] ?? 0) > 0) {
            $notes[] = "A payment that failed before the move is retried in {$old}, the currency it was first charged in.";
        }

        if (($count = (int) ($renewals['card_subscriptions'] ?? 0)) > 0) {
            $notes[] = $members($count)." with a card subscription running at Stripe: it keeps charging in {$old} until it is set up again, "
                ."and is then charged in {$new}.";
        }

        if (($count = (int) ($renewals['direct_debit_subscriptions'] ?? 0)) > 0) {
            $notes[] = $members($count)." with a Direct Debit subscription running at GoCardless: it keeps charging in {$old} until it is set up again. "
                ."A mandate set up in {$old} cannot take {$new}, so replace the mandate before then.";
        }

        if (($count = (int) ($renewals['nothing_saved'] ?? 0)) > 0) {
            $notes[] = $members($count)." renewing with no card or mandate saved: nothing is charged automatically.";
        }

        return $notes;
    }
}
