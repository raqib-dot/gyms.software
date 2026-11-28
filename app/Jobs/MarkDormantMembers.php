<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\CheckIn;
use App\Notifications\MemberReactivationNotification;
use App\Services\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Mark members as dormant based on check-in activity
 *
 * Runs via scheduler to identify members who haven't checked in for configurable days.
 * These members are marked as dormant to help gyms identify inactive memberships
 * and optionally send reactivation notifications.
 */
class MarkDormantMembers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying.
     */
    public int $backoff = 300; // 5 minutes

    /**
     * Number of days without check-in before marking as dormant.
     */
    protected int $dormancyThresholdDays = 36;

    /**
     * Whether to send reactivation notifications to dormant members.
     */
    protected bool $sendNotifications = false;

    /**
     * Create a new job instance.
     */
    public function __construct(?int $dormancyThresholdDays = null, bool $sendNotifications = false)
    {
        if ($dormancyThresholdDays !== null) {
            $this->dormancyThresholdDays = $dormancyThresholdDays;
        }
        $this->sendNotifications = $sendNotifications;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $startTime = now();
        Log::info('MarkDormantMembers: Starting job', [
            'started_at' => $startTime->toIso8601String(),
            'threshold_days' => $this->dormancyThresholdDays,
            'send_notifications' => $this->sendNotifications,
        ]);

        $dormantCount = $this->identifyDormantMembers();

        Log::info('MarkDormantMembers: Completed job', [
            'duration_seconds' => now()->diffInSeconds($startTime),
            'dormant_members_marked' => $dormantCount,
        ]);
    }

    /**
     * Identify members who haven't checked in for threshold days and mark as dormant.
     */
    protected function identifyDormantMembers(): int
    {
        $threshold = now()->subDays($this->dormancyThresholdDays);
        $count = 0;

        Gym::where('is_active', true)->chunk(10, function ($gyms) use ($threshold, &$count) {
            foreach ($gyms as $gym) {
                // A gym with a database of its own is swept in it.
                TenantContext::runForGym($gym, 'MarkDormantMembers', function () use ($gym, $threshold, &$count) {
                    Membership::where('gym_id', $gym->id)
                        ->where('status', 'active')
                        ->whereNull('dormant_at')
                        ->whereNull('cancelled_at')
                        ->with('user')
                        // By id, not by offset: each marked row drops out of this
                        // whereNull(dormant_at) set, so offset pages would skip rows.
                        ->chunkById(100, function ($memberships) use ($threshold, &$count, $gym) {
                            foreach ($memberships as $membership) {
                                // Get last check-in
                                $lastCheckIn = CheckIn::where('user_id', $membership->user_id)
                                    ->where('gym_id', $gym->id)
                                    ->where('status', 'success')
                                    ->latest('checked_in_at')
                                    ->first();

                                // If no check-in ever or last was before threshold
                                $shouldMarkDormant = !$lastCheckIn ||
                                    $lastCheckIn->checked_in_at->lt($threshold);

                                // Also check if membership started at least threshold days ago
                                if ($shouldMarkDormant && $membership->start_date->lt($threshold)) {
                                    $membership->update([
                                        'dormant_at' => now(),
                                        'dormant_reason' => "No check-in for {$this->dormancyThresholdDays}+ days",
                                    ]);

                                    if ($this->sendNotifications) {
                                        $this->sendReactivationNotification($membership);
                                    }

                                    Log::info('MarkDormantMembers: Member marked as dormant', [
                                        'gym_id' => $gym->id,
                                        'membership_id' => $membership->id,
                                        'user_id' => $membership->user_id,
                                        'last_check_in' => $lastCheckIn?->checked_in_at?->toDateString(),
                                        'days_since_check_in' => $lastCheckIn
                                            ? $lastCheckIn->checked_in_at->diffInDays(now())
                                            : null,
                                    ]);

                                    $count++;
                                }
                            }
                        });
                });
            }
        });

        return $count;
    }

    /**
     * Send reactivation notification to the member.
     */
    protected function sendReactivationNotification(Membership $membership): void
    {
        try {
            $membership->user->notify(new MemberReactivationNotification($membership));

            Log::info('MarkDormantMembers: Reactivation notification sent', [
                'user_id' => $membership->user_id,
                'membership_id' => $membership->id,
            ]);
        } catch (\Exception $e) {
            Log::error('MarkDormantMembers: Failed to send reactivation notification', [
                'user_id' => $membership->user_id,
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The job failed to process.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('MarkDormantMembers: Job failed completely', [
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}