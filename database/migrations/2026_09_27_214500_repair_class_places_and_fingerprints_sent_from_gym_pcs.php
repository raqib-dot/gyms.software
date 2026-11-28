<?php

use App\Services\ClassBookingRepairService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What to search the log for after deploy. */
    private const PLAN_CHECK_LOG = 'GYM PC PLAN CHECK: members who paid at the desk for a gym PC sale may be on the wrong plan';

    /**
     * Put right what the gym PC's sync left wrong, on a node that has gym PCs.
     *
     * - Class places. Bookings, cancellations and promotions made on the PC
     *   arrived, but the change to the session's place count was dropped, so
     *   classes here showed places the PC had already sold, or showed full
     *   when a cancellation had freed one. Upcoming sessions are recounted
     *   from their bookings, and the ones that changed in a gym with a PC
     *   are stamped so the PC fetches the right count too. Past sessions
     *   are left as they are: their counts from earlier outages may be low
     *   in reports, and recounting them would change figures gyms have
     *   already read.
     * - Fingerprints. A member who joined at a kiosk on the PC arrived with
     *   their scans but no fingerprint_id, so finger sign-in here never
     *   matched them and the kiosk never offered setup again. They get the
     *   id every other enrolled member of their gym has.
     * - Plans. The desk read the PC's own plan id from a pay-at-reception
     *   note and could move a member onto a different plan when they paid.
     *   Which plan they should be on and what they are owed is for the gym
     *   to decide, so those memberships are only listed in the log, under
     *   the message in PLAN_CHECK_LOG. Someone has to read that log on each
     *   node after deploy and tell the gyms (docs/KIOSK_OFFLINE_MODE.md,
     *   "Deploying the stand-in repair").
     *
     * Each step only writes rows that are still wrong, so running it again
     * does nothing. A node with no gym PC has nothing to put right.
     */
    public function up(): void
    {
        try {
            $gymIds = $this->gymsWithAPc();
        } catch (\Throwable $e) {
            Log::error('Could not tell which gyms have a gym PC during migrate.', ['error' => $e->getMessage()]);

            return;
        }

        if ($gymIds === []) {
            return;
        }

        // Each step on its own: one failing must not stop the deploy or the
        // other steps.
        try {
            $recounted = app(ClassBookingRepairService::class)->recountUpcomingSessions();
            $this->sendRecountsToThePc($gymIds, array_column($recounted, 'id'));
        } catch (\Throwable $e) {
            Log::error('Recounting class places after gym PC sync failed during migrate; run classes:repair-bookings by hand.', [
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $this->giveFingerprintsTheirId($gymIds);
        } catch (\Throwable $e) {
            Log::error('Repairing fingerprints sent from a gym PC failed during migrate.', ['error' => $e->getMessage()]);
        }

        try {
            $this->listMembersMovedOntoAnotherPlan($gymIds);
        } catch (\Throwable $e) {
            Log::error('Listing members moved onto another plan by a gym PC sale failed during migrate.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }

    /**
     * @return array<int, int>
     */
    private function gymsWithAPc(): array
    {
        if (! Schema::hasTable('offline_hubs')) {
            return [];
        }

        return DB::table('offline_hubs')
            ->distinct()
            ->pluck('gym_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();
    }

    /**
     * Stamp the recounted sessions in gyms with a PC.
     *
     * The PC fetches sessions by updated_at, and the recount writes the
     * counts without touching it. Its copies, reset to this server's low
     * count, would stay wrong until something else changed the session, and
     * the PC could sell the same places again in the next outage.
     *
     * @param  array<int, int>  $gymIds
     * @param  array<int, int|string>  $sessionIds
     */
    private function sendRecountsToThePc(array $gymIds, array $sessionIds): void
    {
        if ($sessionIds === [] || ! Schema::hasColumn('class_schedules', 'updated_at')) {
            return;
        }

        foreach (array_chunk(array_map('intval', $sessionIds), 500) as $chunk) {
            DB::table('class_schedules')
                ->whereIn('id', $chunk)
                ->whereIn('gym_id', $gymIds)
                ->update(['updated_at' => now()]);
        }
    }

    /**
     * @param  array<int, int>  $gymIds
     */
    private function giveFingerprintsTheirId(array $gymIds): void
    {
        if (! Schema::hasTable('users')
            || ! Schema::hasColumn('users', 'fingerprint_id')
            || ! Schema::hasColumn('users', 'biometric_template')
            || ! Schema::hasColumn('users', 'has_biometric_enrolled')) {
            return;
        }

        $members = DB::table('users')
            ->whereIn('gym_id', $gymIds)
            ->where('role', 'member')
            ->whereNull('fingerprint_id')
            ->whereNotNull('biometric_template')
            ->where('biometric_template', '!=', '')
            ->where('has_biometric_enrolled', true)
            ->orderBy('id')
            ->get(['id', 'gym_id']);

        $repaired = [];

        foreach ($members as $member) {
            $updated = DB::table('users')
                ->where('id', $member->id)
                ->whereNull('fingerprint_id')
                ->update([
                    'fingerprint_id' => 'enroll:'.(int) $member->gym_id.':'.(int) $member->id,
                    'fingerprint_enrolled_at' => DB::raw('COALESCE(fingerprint_enrolled_at, created_at, CURRENT_TIMESTAMP)'),
                ]);

            if ($updated > 0) {
                $repaired[] = (int) $member->id;
            }
        }

        if ($repaired !== []) {
            Log::info('Gave members who joined on a gym PC the fingerprint id finger sign-in looks for', [
                'count' => count($repaired),
                'user_ids' => $repaired,
            ]);
        }
    }

    /**
     * Paid kiosk sales whose note names a different plan from the order
     * line, where the membership is now on the note's plan. In a sale made
     * on this server the two always agree, so a mismatch is a PC's plan id.
     *
     * @param  array<int, int>  $gymIds
     */
    private function listMembersMovedOntoAnotherPlan(array $gymIds): void
    {
        if (! Schema::hasTable('transactions')
            || ! Schema::hasTable('transaction_items')
            || ! Schema::hasTable('memberships')) {
            return;
        }

        $sales = DB::table('transactions')
            ->whereIn('gym_id', $gymIds)
            ->where('source', 'kiosk_pending_recall')
            ->where('payment_status', 'paid')
            ->whereNotNull('membership_id')
            ->whereNotNull('staff_notes')
            ->orderBy('id')
            ->get(['id', 'gym_id', 'membership_id', 'staff_notes']);

        $suspects = [];

        foreach ($sales as $sale) {
            $note = json_decode((string) $sale->staff_notes, true);
            $notePlanId = is_array($note) ? (int) ($note['membership_plan_id'] ?? 0) : 0;

            if ($notePlanId <= 0) {
                continue;
            }

            $linePlanId = (int) DB::table('transaction_items')
                ->where('transaction_id', $sale->id)
                ->whereNotNull('membership_plan_id')
                ->orderBy('id')
                ->value('membership_plan_id');

            if ($linePlanId <= 0 || $linePlanId === $notePlanId) {
                continue;
            }

            $membershipPlanId = (int) DB::table('memberships')
                ->where('id', $sale->membership_id)
                ->value('membership_plan_id');

            if ($membershipPlanId !== $notePlanId) {
                continue;
            }

            $suspects[] = [
                'gym_id' => (int) $sale->gym_id,
                'transaction_id' => (int) $sale->id,
                'membership_id' => (int) $sale->membership_id,
                'paid_for_plan_id' => $linePlanId,
                'now_on_plan_id' => $membershipPlanId,
            ];
        }

        if ($suspects !== []) {
            Log::warning(self::PLAN_CHECK_LOG, [
                'count' => count($suspects),
                'memberships' => $suspects,
            ]);
        }
    }
};
