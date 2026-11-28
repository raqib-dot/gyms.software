<?php

use App\Models\Membership;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * The repair whose mistakes this puts right. Its file sits next to this
     * one.
     */
    private const REPAIR = '2026_09_27_191500_drop_scheduled_plan_changes_old_code_left_behind';

    /**
     * Marks the history entries this writes.
     */
    private const PUT_BACK = '2026_09_27_200000_put_back_plan_changes_dropped_by_mistake';

    /**
     * Bookings dated longer ago than this are dropped by the nightly run
     * anyway (MembershipService::STALE_PLAN_CHANGE_DAYS).
     */
    private const STALE_DAYS = 14;

    /**
     * The first version of the 191500 repair dropped every booked plan change
     * on a membership whose plan had ever been changed straight away before
     * 27 Sep 2026, including bookings made long after that change. It ran on
     * the admin node. Each booking it dropped for a different plan has a
     * history entry holding the plan and the date, so the ones the corrected
     * repair keeps are put back, when:
     * - the membership is still running and has no booking now;
     * - its plan has not been changed since;
     * - the booked plan still exists at the same gym;
     * - the booking's date has not long passed.
     *
     * Each one put back gets a history entry. Running this again finds
     * nothing: the membership has a booking again.
     */
    public function up(): void
    {
        // A failure must not stop the deploy.
        try {
            $this->putBack();
        } catch (\Throwable $e) {
            Log::error('Putting back plan changes dropped by mistake failed during migrate.', ['error' => $e->getMessage()]);
        }
    }

    private function putBack(): void
    {
        if (! Schema::hasTable('audit_logs')
            || ! Schema::hasTable('memberships')
            || ! Schema::hasTable('membership_plans')
            || ! Schema::hasColumn('memberships', 'pending_plan_id')
            || ! Schema::hasColumn('memberships', 'plan_change_effective_date')
            || ! Schema::hasColumn('memberships', 'plan_changed_at')) {
            return;
        }

        $repair = require __DIR__.'/'.self::REPAIR.'.php';
        $staleBefore = now()->startOfDay()->subDays(self::STALE_DAYS);

        DB::table('audit_logs')
            ->where('auditable_type', Membership::class)
            ->where('event', 'membership_change')
            ->where('user_agent', 'System: '.self::REPAIR)
            ->select(['id', 'auditable_id', 'old_values'])
            ->chunkById(200, function ($entries) use ($repair, $staleBefore): void {
                foreach ($entries as $entry) {
                    try {
                        $this->putBackOne($entry, $repair, $staleBefore);
                    } catch (\Throwable $e) {
                        Log::warning('Could not put back a plan change dropped by mistake', [
                            'audit_log_id' => $entry->id,
                            'membership_id' => $entry->auditable_id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    private function putBackOne(object $entry, object $repair, Carbon $staleBefore): void
    {
        $old = is_string($entry->old_values) ? json_decode($entry->old_values, true) : null;
        $pendingPlanId = (int) ($old['pending_plan_id'] ?? 0);
        $effective = $old['plan_change_effective_date'] ?? null;
        if ($pendingPlanId <= 0 || ! is_string($effective) || trim($effective) === '') {
            return;
        }

        $query = DB::table('memberships')->where('id', $entry->auditable_id);
        if (Schema::hasColumn('memberships', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        $membership = $query->first(['id', 'gym_id', 'membership_plan_id', 'status', 'pending_plan_id', 'plan_changed_at']);

        if ($membership === null
            || $membership->pending_plan_id !== null
            || in_array($membership->status, [Membership::STATUS_CANCELLED, Membership::STATUS_EXPIRED], true)
            || $membership->plan_changed_at === null
            // Changed again since the repair ran: the booking is out of date.
            || Carbon::parse((string) $membership->plan_changed_at)->gte(Carbon::parse('2026-09-27 00:00:00'))) {
            return;
        }

        $row = (object) [
            'membership_plan_id' => $membership->membership_plan_id,
            'pending_plan_id' => $pendingPlanId,
            'plan_change_effective_date' => $effective,
            'plan_changed_at' => $membership->plan_changed_at,
        ];
        if ($repair->leftOver($row)) {
            return;
        }

        $effectiveDate = Carbon::parse($effective)->startOfDay();
        if ($effectiveDate->lt($staleBefore)) {
            return;
        }

        $planQuery = DB::table('membership_plans')->where('id', $pendingPlanId)->where('gym_id', $membership->gym_id);
        if (Schema::hasColumn('membership_plans', 'deleted_at')) {
            $planQuery->whereNull('deleted_at');
        }
        $planName = $planQuery->value('name');
        if ($planName === null) {
            return;
        }

        $updated = DB::table('memberships')
            ->where('id', $membership->id)
            ->whereNull('pending_plan_id')
            ->update([
                'pending_plan_id' => $pendingPlanId,
                'plan_change_effective_date' => $effectiveDate->toDateString(),
                'updated_at' => now(),
            ]);
        if ($updated !== 1) {
            return;
        }

        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $membership->gym_id,
            'user_id' => null,
            'auditable_type' => Membership::class,
            'auditable_id' => $membership->id,
            'event' => 'membership_change',
            'old_values' => json_encode(['pending_plan_id' => null, 'plan_change_effective_date' => null]),
            'new_values' => json_encode([
                'pending_plan_id' => $pendingPlanId,
                'plan_change_effective_date' => $effectiveDate->toDateString(),
            ]),
            'ip_address' => null,
            'user_agent' => 'System: '.self::PUT_BACK,
            'url' => null,
            'notes' => 'The change to the '.$planName.' plan booked for '.$effectiveDate->format('j M Y')
                .' was dropped by mistake and has been put back. It will be made on that date.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Log::info('Put back a plan change dropped by mistake', [
            'membership_id' => $membership->id,
            'gym_id' => $membership->gym_id,
            'pending_plan_id' => $pendingPlanId,
            'plan_change_effective_date' => $effectiveDate->toDateString(),
        ]);
    }

    /**
     * Nothing to undo: the bookings put back were made by staff.
     */
    public function down(): void
    {
    }
};
