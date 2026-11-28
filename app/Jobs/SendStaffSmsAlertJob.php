<?php

namespace App\Jobs;

use App\Models\GymSmsAddon;
use App\Models\User;
use App\Services\SmsAddonService;
use App\Services\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Text one staff alert from Settings → Notifications (a failed payment, a
 * membership ending) outside the flow that raised it.
 *
 * A failed payment raises its alert inside the payment's own database
 * transaction. Sent there, the text held the gym's SMS credit row locked for
 * the whole Twilio call, and when the payment was rolled back the charge and
 * the record went with it while the text had already gone out. GymStaffNotifier
 * queues this job once the transaction is committed, so a rolled-back payment
 * texts nobody and the payment does not wait on Twilio.
 *
 * Tried once only: a text Twilio has taken can still fail afterwards, and a
 * second try would send it again.
 */
class SendStaffSmsAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public int $gymId,
        public int $staffUserId,
        public string $text,
        public string $notificationKey,
    ) {
    }

    public function handle(SmsAddonService $smsAddonService): void
    {
        $previousGymId = app()->has('current_gym') ? (int) app('current_gym') : null;
        $switched = $previousGymId !== $this->gymId;

        try {
            if ($switched) {
                TenantContext::setCurrentGym($this->gymId);
            }

            $addon = GymSmsAddon::query()
                ->withoutGlobalScope('gym')
                ->where('gym_id', $this->gymId)
                ->first();
            $staff = User::query()
                ->withoutGlobalScope('gym')
                ->where('gym_id', $this->gymId)
                ->where('is_active', true)
                ->find($this->staffUserId);

            if (! $addon instanceof GymSmsAddon || ! $staff instanceof User) {
                return;
            }

            $smsAddonService->sendToStaff($addon, $staff, $this->text);
        } catch (\Throwable $e) {
            // Best effort, like every staff alert: no number, no credit or a
            // refusal from Twilio only skips this text.
            Log::warning('Staff SMS notification failed', [
                'gym_id' => $this->gymId,
                'notification' => $this->notificationKey,
                'user_id' => $this->staffUserId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if ($switched) {
                try {
                    $previousGymId === null
                        ? TenantContext::clearCurrentGym()
                        : TenantContext::setCurrentGym($previousGymId);
                } catch (\Throwable) {
                    // The text is done; a context that cannot be put back
                    // must not fail the job.
                }
            }
        }
    }
}
