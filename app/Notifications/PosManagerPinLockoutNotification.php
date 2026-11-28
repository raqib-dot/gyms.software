<?php

namespace App\Notifications;

use App\Models\PosRegister;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A till has stopped taking manager PINs because too many wrong ones were
 * typed on it. Sent at most once a day per till (PosOperationsController).
 *
 * It says who typed them: the member of staff when they signed in as
 * themselves, or the tablet when a paired tablet did, since every tablet
 * signs in as the same till account. The PIN is never part of it.
 */
class PosManagerPinLockoutNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(
        public readonly PosRegister $register,
        public readonly int $wrongToday,
        public readonly int $lockedForSeconds,
        public readonly ?string $staffName = null,
        public readonly bool $everyTill = false,
        public readonly ?int $kioskLinkId = null,
        public readonly ?string $deviceId = null,
    ) {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => __('emails.pos_manager_pin_lockout.title'),
            'message' => $this->summary(),
            'action_url' => null,
            'severity' => 'warning',
            'gym_id' => $this->register->gym_id,
            'entity' => [
                'type' => 'pos_register',
                'id' => $this->register->id,
            ],
            'kiosk_link_id' => $this->kioskLinkId,
            'device_id' => $this->deviceId,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('emails.pos_manager_pin_lockout.subject', ['till' => $this->tillName()]))
            ->greeting(__('emails.pos_manager_pin_lockout.greeting', [
                'name' => $notifiable->first_name ?? $notifiable->name,
            ]))
            ->line($this->summary())
            ->line(__('emails.pos_manager_pin_lockout.sales_still_work'))
            ->line(__('emails.pos_manager_pin_lockout.next_step'));

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return $this->summary();
    }

    protected function summary(): string
    {
        $values = [
            'count' => $this->wrongToday,
            'till' => $this->tillName(),
            'duration' => $this->duration(),
        ];

        if ($this->staffName === null) {
            $device = trim((string) $this->deviceId);

            return $device !== ''
                ? __('emails.pos_manager_pin_lockout.tablet_device', $values + ['device' => $device])
                : __('emails.pos_manager_pin_lockout.tablet', $values);
        }

        return __(
            $this->everyTill ? 'emails.pos_manager_pin_lockout.staff_every_till' : 'emails.pos_manager_pin_lockout.staff_one_till',
            $values + ['name' => $this->staffName]
        );
    }

    private function tillName(): string
    {
        return trim((string) ($this->register->name ?: $this->register->code));
    }

    /**
     * Minutes up to an hour and a half, hours after that, as the till itself
     * words it.
     */
    private function duration(): string
    {
        $minutes = (int) ceil(max(1, $this->lockedForSeconds) / 60);

        if ($minutes < 90) {
            return trans_choice('emails.pos_manager_pin_lockout.minutes', $minutes, ['count' => $minutes]);
        }

        $hours = (int) ceil($minutes / 60);

        return trans_choice('emails.pos_manager_pin_lockout.hours', $hours, ['count' => $hours]);
    }
}
