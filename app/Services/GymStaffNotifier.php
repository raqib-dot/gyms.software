<?php

namespace App\Services;

use App\Jobs\SendStaffSmsAlertJob;
use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Delivers a staff notification the way the gym asked for it on
 * Settings → Notifications: the right recipients, over the enabled channels.
 *
 * Every staff-facing listener and webhook goes through here, so the settings
 * page is the single source of truth for who hears about what. A gym with no
 * saved overrides gets the catalog defaults from GymStaffNotificationSettings.
 */
class GymStaffNotifier
{
    /**
     * Send one catalog notification to the gym's configured staff. Silently a
     * no-op when the entry is disabled, has no channels on, or matches no
     * active staff — a notification must never break the flow that fired it.
     */
    public function send(Gym|int $gym, string $key, Notification $notification): void
    {
        $gym = $gym instanceof Gym ? $gym : Gym::find($gym);

        if (! $gym) {
            return;
        }

        $entry = GymStaffNotificationSettings::entry($gym, $key);

        if (! $entry || ! $entry['enabled']) {
            return;
        }

        $channels = [];
        if ($entry['channels']['email']) {
            $channels[] = 'mail';
        }
        if ($entry['channels']['web'] && Schema::hasTable('notifications')) {
            $channels[] = 'database';
        }

        $wantsSms = (bool) $entry['channels']['sms'] && $this->gymChoseSms($gym, $key);

        if ($channels === [] && ! $wantsSms) {
            return;
        }

        $recipients = $this->recipients($gym, $entry);

        if ($recipients->isEmpty()) {
            return;
        }

        if (method_exists($notification, 'staffDelivery')) {
            $notification->staffDelivery($channels, $entry['options']);
        }

        if ($channels !== []) {
            foreach ($recipients as $recipient) {
                try {
                    $recipient->notify($notification);
                } catch (\Throwable $e) {
                    Log::warning('Staff notification delivery failed', [
                        'gym_id' => $gym->id,
                        'notification' => $key,
                        'user_id' => $recipient->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($wantsSms) {
            $this->sendSms($gym, $key, $recipients, $notification);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return Collection<int, User>
     */
    protected function recipients(Gym $gym, array $entry): Collection
    {
        $roles = $entry['send_to'] === GymStaffNotificationSettings::SEND_TO_ALL
            ? array_keys(GymStaffNotificationSettings::staffRoles())
            : $entry['roles'];

        if ($roles === []) {
            return collect();
        }

        return User::query()
            ->where('gym_id', $gym->id)
            ->whereIn('role', $roles)
            ->where('is_active', true)
            ->get();
    }

    /**
     * Whether the gym itself ticked SMS for this alert on Settings →
     * Notifications. A tick that only comes from the catalog defaults does
     * not send texts.
     *
     * Staff texts are paid from the gym's SMS credit. A default that texts
     * would start spending the credit of every gym with the SMS add-on
     * without anyone choosing it: the expiry alert fires for each pay-at-desk
     * member every period, to the owner and the manager. When that credit
     * runs out, the gym's own member texts and phone verification codes stop
     * too. So only a choice the gym saved sends one.
     *
     * The page stores only what differs from the defaults, so that is a saved
     * `sms: true` on an alert whose default is off. The catalog keeps SMS off
     * for every alert for that reason: Membership Expiring and Payment Failed
     * used to default to on, which showed a tick that sent nothing and that
     * the gym could not save.
     */
    private function gymChoseSms(Gym $gym, string $key): bool
    {
        $saved = data_get(
            $gym->notification_settings,
            GymStaffNotificationSettings::STORAGE_KEY.'.'.$key.'.channels.sms'
        );

        return $saved !== null && (bool) $saved;
    }

    /**
     * Best effort: staff SMS rides on the gym's SMS add-on (its Twilio sender
     * and credit balance). No add-on, no phone, or no credit just skips that
     * recipient.
     *
     * Each text is queued once the current database transaction commits (at
     * once when there is none). A failed payment raises this alert inside the
     * payment's transaction: sending there held the gym's credit row locked
     * for the whole Twilio call, and a rollback undid the charge and the
     * record of a text that had already gone out.
     *
     * @param  Collection<int, User>  $recipients
     */
    protected function sendSms(Gym $gym, string $key, Collection $recipients, Notification $notification): void
    {
        if (! method_exists($notification, 'smsText')) {
            return;
        }

        $text = trim((string) $notification->smsText());

        if ($text === '') {
            return;
        }

        if (! $gym->smsAddon instanceof GymSmsAddon) {
            return;
        }

        foreach ($recipients as $recipient) {
            if (trim((string) $recipient->phone) === '') {
                continue;
            }

            // Not sendToMember(): that needs a verified number and SMS
            // consent, which no staff screen can record, so every staff alert
            // was refused and only logged. The job uses sendToStaff().
            $job = new SendStaffSmsAlertJob((int) $gym->id, (int) $recipient->id, $text, $key);

            DB::afterCommit(function () use ($job, $gym, $key, $recipient): void {
                try {
                    Bus::dispatch($job);
                } catch (\Throwable $e) {
                    Log::warning('Staff SMS notification failed', [
                        'gym_id' => $gym->id,
                        'notification' => $key,
                        'user_id' => $recipient->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });
        }
    }
}
