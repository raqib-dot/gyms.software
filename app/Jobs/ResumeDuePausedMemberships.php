<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Membership;
use App\Services\MembershipService;
use App\Services\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Resume memberships whose pause has reached the date staff set for it.
 *
 * A pause ends at the start of its resume date in the gym's own timezone.
 * This used to run only inside the nightly billing run at 2 AM server time
 * (UTC), which reaches a New York gym at 10 PM on the resume date and a
 * Sydney gym at noon, so members were turned away at the door for most of
 * the day they were told they could come back. It now also runs every hour,
 * which catches each gym soon after its own midnight. The nightly run still
 * calls it first, so a membership back today has its next charge pushed back
 * before anything is charged.
 */
class ResumeDuePausedMemberships implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The next hourly run picks up anything this one missed.
     */
    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * Held while resuming, so the hourly run and the nightly run never
     * resume the same membership at once: that would add the paused days
     * to its dates twice.
     */
    private const LOCK = 'memberships:resume-due-pauses';

    public function handle(): void
    {
        $resumed = $this->resumeDue();

        if ($resumed > 0) {
            Log::info('ResumeDuePausedMemberships: paused memberships resumed', ['resumed' => $resumed]);
        }
    }

    /**
     * Resume every due pause in the gyms this node hosts.
     *
     * @param  int  $waitSeconds  how long to wait for another run that is
     *                            resuming right now; 0 skips this run instead
     * @return int how many memberships were resumed
     */
    public function resumeDue(int $waitSeconds = 0): int
    {
        try {
            $lock = Cache::lock(self::LOCK, $this->timeout);
            $acquired = $waitSeconds > 0 ? (bool) $lock->block($waitSeconds) : (bool) $lock->get();
        } catch (LockTimeoutException) {
            $acquired = false;
        } catch (\Throwable $e) {
            // No lock to be had. Resuming without it beats leaving members
            // locked out; the two runs only meet around 2 AM.
            Log::warning('ResumeDuePausedMemberships: could not take the lock; resuming without it', [
                'error' => $e->getMessage(),
            ]);

            return $this->resumeDueUnlocked();
        }

        if (! $acquired) {
            Log::info('ResumeDuePausedMemberships: another run is resuming paused memberships; skipped');

            return 0;
        }

        try {
            return $this->resumeDueUnlocked();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // It runs out by itself.
            }
        }
    }

    private function resumeDueUnlocked(): int
    {
        $resumed = 0;
        $service = app(MembershipService::class);
        // Each gym's "today" is worked out in its own timezone. Put the
        // server's back afterwards, so the next job on this worker does not
        // run in the last gym's timezone.
        $serverTimezone = (string) config('app.timezone');

        // Only gyms with a pause that has a resume date: the hourly run
        // should not query every gym on the node.
        $gymsWithDatedPauses = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('status', Membership::STATUS_PAUSED)
            ->whereNotNull('pause_resume_date')
            ->select('gym_id');

        // A gym with a database of its own has its memberships there, where
        // this node's database cannot look for dated pauses: each such gym
        // is asked in turn.
        $ownDatabases = TenantContext::gymsHaveOwnDatabases();

        try {
            Gym::where('is_active', true)
                ->hostedOnThisNode()
                ->when(! $ownDatabases, fn ($query) => $query->whereIn('id', $gymsWithDatedPauses))
                ->chunkById(10, function ($gyms) use ($service, &$resumed) {
                    foreach ($gyms as $gym) {
                        TenantContext::runForGym($gym, 'ResumeDuePausedMemberships', function () use ($gym, $service, &$resumed) {
                            TenantContext::applyGymTimezone($gym->timezone ?? null);

                            // Every gym on the node, but never a deleted
                            // membership: one deleted while paused keeps its
                            // resume date, and resuming it started a new Direct
                            // Debit for a member staff had removed.
                            Membership::query()
                                ->withoutGlobalScope('gym')
                                ->where('gym_id', $gym->id)
                                ->where('status', Membership::STATUS_PAUSED)
                                ->whereNotNull('paused_at')
                                ->whereNotNull('pause_resume_date')
                                ->whereDate('pause_resume_date', '<=', today())
                                // By id, not by page number: every resume drops its row
                                // out of this query, and paging by offset skipped rows,
                                // leaving them paused with no Direct Debit running.
                                ->lazyById(200)
                                ->each(function (Membership $membership) use ($service, &$resumed) {
                                    try {
                                        // Staff may have pressed Resume since the page
                                        // was read. Resuming again would add the paused
                                        // days to its dates a second time.
                                        $membership->refresh();
                                        if (! $membership->isPaused()) {
                                            return;
                                        }

                                        // Sold another membership while paused:
                                        // resuming would bill them for both, so
                                        // it waits for staff to cancel one.
                                        if ($service->resumeBlockedByAnotherMembership($membership)) {
                                            $this->recordBlockedResume($membership);

                                            return;
                                        }

                                        $service->resumeMembership($membership);
                                        $resumed++;
                                    } catch (\Throwable $e) {
                                        Log::warning('ResumeDuePausedMemberships: could not resume a paused membership', [
                                            'membership_id' => $membership->id,
                                            'error' => $e->getMessage(),
                                        ]);
                                    }
                                });
                        });
                    }
                });
        } finally {
            TenantContext::applyGymTimezone($serverTimezone);
        }

        return $resumed;
    }

    /**
     * A pause that cannot end because the member has another active
     * membership stays paused until staff cancel one of them. It used to be
     * logged every hour and shown to nobody. Staff now see it on the
     * membership (its status and history say why it did not resume), written
     * once per pause, and the log gets it at most once a day.
     */
    private function recordBlockedResume(Membership $membership): void
    {
        try {
            if (Cache::add('memberships:resume-blocked-logged:'.$membership->id, true, now()->addDay())) {
                Log::warning('ResumeDuePausedMemberships: not resumed because the member has another active membership', [
                    'membership_id' => $membership->id,
                    'gym_id' => $membership->gym_id,
                ]);
            }
        } catch (\Throwable) {
            // No cache: the audit entry below still tells staff.
        }

        try {
            $alreadyRecorded = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('auditable_type', Membership::class)
                ->where('auditable_id', $membership->id)
                ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
                ->where('new_values->resume_blocked', true)
                ->when($membership->paused_at, fn ($query) => $query->where('created_at', '>=', $membership->paused_at))
                ->exists();

            if ($alreadyRecorded) {
                return;
            }

            AuditLog::query()->create([
                'gym_id' => $membership->gym_id,
                'user_id' => null,
                'auditable_type' => Membership::class,
                'auditable_id' => $membership->id,
                'event' => AuditLog::EVENT_MEMBERSHIP_CHANGE,
                'old_values' => ['status' => Membership::STATUS_PAUSED],
                'new_values' => [
                    'status' => Membership::STATUS_PAUSED,
                    'resume_blocked' => true,
                    'pause_resume_date' => $membership->pause_resume_date?->toDateString(),
                ],
                'user_agent' => 'System: ResumeDuePausedMemberships',
                'notes' => 'Not resumed on its resume date: the member has another active membership. Cancel one of them, then resume this one.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('ResumeDuePausedMemberships: could not record a blocked resume', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
