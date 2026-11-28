<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** StripeWebhookController::FORWARD_MAX_ATTEMPTS when this was written. */
    private const MAX_ATTEMPTS = 340;

    /** How long Stripe keeps an event that a node can still read back. */
    private const STRIPE_KEEPS_EVENTS_SECONDS = 30 * 86400;

    /** The retry queue waits 30 minutes between late tries. */
    private const SECONDS_BETWEEN_TRIES = 1800;

    /**
     * Try again the Stripe events the admin node gave up passing on.
     *
     * Stripe sends platform events (renewals, failed payments, SMS top-ups)
     * to the admin node. For a gym hosted on another node the admin passes
     * the event on, tells Stripe it arrived, and retries through the sync
     * queue when that node is down. The queue gave up after about 9 hours, so
     * a node that was down overnight never recorded those events, and Stripe
     * never sent them again.
     *
     * Jobs that ran out of tries in the last 29 days go back in the queue,
     * and jobs still waiting get the new week-long allowance. Stripe keeps
     * events for 30 days and the node reads each one back, so a job's tries
     * stop when Stripe no longer has its event, even if that is sooner than
     * a week. Each job keeps its own retry schedule, so one gym's events can
     * reach its node in any order. The node checks each late event against
     * Stripe before it writes anything:
     * - a new subscription is read back from Stripe and written as it is
     *   now. It is ignored when it has ended, and when the gym already
     *   stores a subscription and has changed since the event was sent;
     * - a subscription change is read back from Stripe and written as it is
     *   now, so the order they arrive in does not matter. It is ignored when
     *   it is older than the gym's last change, when it is about a
     *   subscription the gym has since left, and when that subscription has
     *   ended and the gym no longer stores it. A subscription that has ended
     *   and that the gym still stores ends the gym's plan here;
     * - an end of a subscription the gym has since left is ignored;
     * - a paid invoice sets the gym to the status Stripe gives its
     *   subscription now, and is ignored when that subscription has ended;
     * - a failed payment on an invoice since paid or voided leaves the gym
     *   as it is, and one for a gym that stores no subscription is ignored
     *   when Stripe says that subscription has ended;
     * - a failed payment on an invoice that is still owed sets the gym past
     *   due and tells its staff, which is right: the gym still owes it;
     * - an SMS top-up is credited once for each checkout.
     * Running this again changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('cluster_sync_jobs')) {
                return;
            }

            $extended = 0;
            DB::table('cluster_sync_jobs')
                ->where('event_type', 'stripe_platform_event')
                ->whereIn('status', ['pending', 'retrying'])
                ->where('max_attempts', '<', self::MAX_ATTEMPTS)
                ->orderBy('id')
                ->chunkById(200, function ($jobs) use (&$extended): void {
                    foreach ($jobs as $job) {
                        $allowed = $this->allowedAttempts($job);
                        if ($allowed === null || $allowed <= (int) $job->max_attempts) {
                            continue;
                        }

                        DB::table('cluster_sync_jobs')->where('id', $job->id)->update([
                            'max_attempts' => $allowed,
                            'updated_at' => now(),
                        ]);
                        $extended++;
                    }
                });

            $requeued = 0;
            DB::table('cluster_sync_jobs')
                ->where('event_type', 'stripe_platform_event')
                ->where('status', 'failed')
                ->whereColumn('attempts', '>=', 'max_attempts')
                ->where('max_attempts', '<', self::MAX_ATTEMPTS)
                ->where('created_at', '>=', now()->subDays(29))
                ->orderBy('id')
                ->chunkById(200, function ($jobs) use (&$requeued): void {
                    foreach ($jobs as $job) {
                        $allowed = $this->allowedAttempts($job);
                        if ($allowed === null || $allowed <= (int) $job->max_attempts) {
                            continue;
                        }

                        DB::table('cluster_sync_jobs')->where('id', $job->id)->update([
                            'status' => 'pending',
                            'max_attempts' => $allowed,
                            'next_attempt_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $requeued++;
                    }
                });

            if ($extended > 0 || $requeued > 0) {
                Log::info('Stripe events waiting to reach a gym node now retry for up to a week.', [
                    'waiting_extended' => $extended,
                    'given_up_requeued' => $requeued,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not requeue Stripe events for gym nodes during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the events are only tried again.
     */
    public function down(): void
    {
    }

    /**
     * How many tries in all the job may have: the week-long allowance, but
     * no more than fit before Stripe stops keeping its event. Null when
     * Stripe no longer has the event, so trying again cannot work.
     */
    private function allowedAttempts(object $job): ?int
    {
        if ($job->created_at === null) {
            return null;
        }

        $secondsLeft = Carbon::parse((string) $job->created_at)->getTimestamp()
            + self::STRIPE_KEEPS_EVENTS_SECONDS
            - now()->getTimestamp();
        if ($secondsLeft <= 0) {
            return null;
        }

        $triesLeft = max(1, intdiv($secondsLeft, self::SECONDS_BETWEEN_TRIES));

        return min(self::MAX_ATTEMPTS, (int) $job->attempts + $triesLeft);
    }
};
