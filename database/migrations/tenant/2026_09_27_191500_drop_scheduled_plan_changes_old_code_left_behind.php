<?php

use App\Models\Membership;
use App\Models\MembershipPlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Marks the history entries this repair writes.
     */
    private const REPAIR = '2026_09_27_191500_drop_scheduled_plan_changes_old_code_left_behind';

    /**
     * Before this, changing a plan straight away left a booked change behind.
     */
    private const OLD_CODE_UNTIL = '2026-09-27 00:00:00';

    /**
     * Until 26 Sep 2026 nothing made a plan change booked "from the next
     * billing period", and changing the plan straight away left the booking
     * in place. The nightly run now makes these bookings, so one left over
     * would move the member back onto a plan staff had since moved them off,
     * restart or wipe a contract's term, and stop their Direct Debit or card
     * subscription.
     *
     * Dropped, once, on every node as it deploys:
     * - a booking for the plan the member is already on;
     * - a booking with no date (only old code saved those);
     * - a booking on a membership whose plan was changed straight away under
     *   the old code, when the booking may have been made before that
     *   change. Old code dated a booking at the next due date, so one dated
     *   more than a billing period after the change was made after it and
     *   is kept.
     *
     * The member stays on the plan they are on and pays what they pay now.
     * Each dropped booking for a different plan gets an entry in the
     * membership's history, so staff can book it again if it is still
     * wanted. Bookings whose date passed long ago are dropped by the nightly
     * run itself (MembershipService::STALE_PLAN_CHANGE_DAYS). Running this
     * again finds nothing left to drop.
     *
     * The copy in database/migrations/tenant does the same for gyms on their
     * own database.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy: the rows stay as they
        // were, and the nightly run still drops the no-date and same-plan ones.
        try {
            $this->dropLeftOverBookings();
        } catch (\Throwable $e) {
            Log::error('Repair of scheduled plan changes left over by old code failed during migrate.', ['error' => $e->getMessage()]);
        }
    }

    private function dropLeftOverBookings(): void
    {
        if (! Schema::hasTable('memberships')
            || ! Schema::hasColumn('memberships', 'pending_plan_id')
            || ! Schema::hasColumn('memberships', 'plan_change_effective_date')
            || ! Schema::hasColumn('memberships', 'plan_changed_at')) {
            return;
        }

        $query = DB::table('memberships')
            ->whereNotNull('pending_plan_id')
            ->whereNotIn('status', [Membership::STATUS_CANCELLED, Membership::STATUS_EXPIRED])
            ->where(function ($query): void {
                $query->whereColumn('pending_plan_id', 'membership_plan_id')
                    ->orWhereNull('plan_change_effective_date')
                    ->orWhere(fn ($changed) => $changed->whereNotNull('plan_changed_at')->where('plan_changed_at', '<', self::OLD_CODE_UNTIL));
            });

        if (Schema::hasColumn('memberships', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $query
            ->select(['id', 'gym_id', 'membership_plan_id', 'pending_plan_id', 'plan_change_effective_date', 'plan_changed_at'])
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    try {
                        if (! $this->leftOver($row)) {
                            continue;
                        }

                        DB::table('memberships')->where('id', $row->id)->update([
                            'pending_plan_id' => null,
                            'plan_change_effective_date' => null,
                            'updated_at' => now(),
                        ]);

                        if ((int) $row->pending_plan_id !== (int) $row->membership_plan_id) {
                            $this->recordHistory($row);
                        }

                        Log::info('Dropped a scheduled plan change left over by old code', [
                            'membership_id' => $row->id,
                            'gym_id' => $row->gym_id,
                            'pending_plan_id' => $row->pending_plan_id,
                            'plan_change_effective_date' => $row->plan_change_effective_date,
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning('Could not drop a scheduled plan change left over by old code', [
                            'membership_id' => $row->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    /**
     * Whether the booking may be one the old code left behind. A booking for
     * the current plan or with no date always is. Otherwise only a booking
     * dated no later than one billing period after the plan was last changed
     * straight away: old code dated a booking at the next due date, so a
     * booking made before the change could not be dated any later than that.
     */
    public function leftOver(object $row): bool
    {
        if ((int) $row->pending_plan_id === (int) $row->membership_plan_id || $row->plan_change_effective_date === null) {
            return true;
        }

        if ($row->plan_changed_at === null) {
            return false;
        }

        $changedAt = Carbon::parse((string) $row->plan_changed_at)->startOfDay();
        $effective = Carbon::parse((string) $row->plan_change_effective_date)->startOfDay();

        return $effective->lte($this->onePeriodAfter($changedAt, (int) $row->membership_plan_id));
    }

    /**
     * One billing period of the plan after the given day, as
     * MembershipPlan::billingPeriodWindow counts it. A month when the plan
     * cannot be read.
     */
    private function onePeriodAfter(Carbon $day, int $planId): Carbon
    {
        $plan = Schema::hasTable('membership_plans')
            ? DB::table('membership_plans')->where('id', $planId)->first(['billing_period', 'billing_interval'])
            : null;
        $interval = max(1, (int) ($plan->billing_interval ?? 1));
        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';

        return match ($period) {
            'daily' => $day->copy()->addDays($interval),
            'weekly' => $day->copy()->addWeeks($interval),
            'quarterly' => $day->copy()->addMonthsNoOverflow(3 * $interval),
            'bi_annual' => $day->copy()->addMonthsNoOverflow(6 * $interval),
            'yearly' => $day->copy()->addYearsNoOverflow($interval),
            'per_session' => $day->copy()->addDay(),
            default => $day->copy()->addMonthsNoOverflow($interval),
        };
    }

    private function recordHistory(object $row): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        try {
            $planName = Schema::hasTable('membership_plans')
                ? DB::table('membership_plans')->where('id', $row->pending_plan_id)->value('name')
                : null;
            $plan = filled($planName) ? 'the '.$planName.' plan' : 'another plan';

            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'gym_id' => $row->gym_id,
                'user_id' => null,
                'auditable_type' => Membership::class,
                'auditable_id' => $row->id,
                'event' => 'membership_change',
                'old_values' => json_encode([
                    'pending_plan_id' => (int) $row->pending_plan_id,
                    'plan_change_effective_date' => $row->plan_change_effective_date,
                ]),
                'new_values' => json_encode(['pending_plan_id' => null, 'plan_change_effective_date' => null]),
                'ip_address' => null,
                'user_agent' => 'System: '.self::REPAIR,
                'url' => null,
                'notes' => 'A change to '.$plan.' booked for the next billing period was never made, so it was dropped. '
                    .'The member stays on their current plan. If they should still move, change their plan again.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not write the history entry for a dropped plan change', [
                'membership_id' => $row->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the bookings were out of date.
     */
    public function down(): void
    {
    }
};
