<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Services\GymNodeReadyNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * After a gym moves onto the node launched for it: wait until the gym's own
 * address answers on that node, then email the owner their sign-in details.
 *
 * Cloudflare hostnames and the node's ingress can take a few minutes to settle
 * after cutover, so a not-yet-live answer is retried with a growing delay for
 * roughly half an hour before giving up.
 */
class NotifyGymOwnerNodeReadyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 12;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 60, 60, 120, 120, 180, 180, 240, 300, 300, 300];

    public int $timeout = 120;

    public function __construct(public readonly int $gymId)
    {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('gym-node-ready:'.$this->gymId))->expireAfter(300)->releaseAfter(30),
        ];
    }

    public function handle(GymNodeReadyNotifier $notifier): void
    {
        $gym = Gym::query()->withoutGlobalScopes()->find($this->gymId);
        if (! $gym) {
            return;
        }

        $result = $notifier->verifyAndNotify($gym);

        if ($result['status'] !== GymNodeReadyNotifier::STATUS_WAITING) {
            return;
        }

        if ($this->attempts() >= $this->tries) {
            $this->markVerificationFailed($gym, $result['message']);

            return;
        }

        $this->release($this->backoff[$this->attempts() - 1] ?? 300);
    }

    public function failed(?\Throwable $exception): void
    {
        $gym = Gym::query()->withoutGlobalScopes()->find($this->gymId);
        if ($gym) {
            $this->markVerificationFailed($gym, $exception?->getMessage() ?? 'Job failed.');
        }
    }

    private function markVerificationFailed(Gym $gym, string $reason): void
    {
        $settings = is_array($gym->fresh()?->settings) ? $gym->fresh()->settings : [];
        data_set($settings, GymNodeReadyNotifier::SETTINGS_KEY.'.status', GymNodeReadyNotifier::STATUS_VERIFICATION_FAILED);
        data_set($settings, GymNodeReadyNotifier::SETTINGS_KEY.'.message', $reason);
        data_set($settings, GymNodeReadyNotifier::SETTINGS_KEY.'.updated_at', now()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();

        // The email this password was kept for is not going out; drop it.
        GymNodeReadyNotifier::forgetSignupPassword($gym->fresh());

        Log::error('Gym node ready email not sent: the gym never answered on its node.', [
            'gym_id' => $gym->id,
            'reason' => $reason,
        ]);
    }
}
