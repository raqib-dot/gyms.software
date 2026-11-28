<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Renders and emails maintenance-window notices to software admins and
 * gym owners. Delivery is best effort per recipient — one bad mailbox
 * must not stop the rest of the batch or the maintenance workflow.
 */
class MaintenanceNotificationService
{
    public function __construct(private readonly MaintenanceModeService $maintenance)
    {
    }

    /**
     * Send the configured notice to every enabled audience.
     *
     * @return array{sent: int, admins: int, owners: int}
     */
    public function sendWindowNotice(): array
    {
        $recipients = [];

        $admins = 0;
        if ($this->boolSetting('maintenance.notify.email_admins', true)) {
            foreach ($this->emailsForRole(User::ROLE_SOFTWARE_ADMIN) as $email) {
                $recipients[$email] = true;
            }
            $admins = count($recipients);
        }

        $owners = 0;
        if ($this->boolSetting('maintenance.notify.email_gym_owners', false)) {
            $before = count($recipients);
            foreach ($this->emailsForRole(User::ROLE_GYM_OWNER) as $email) {
                $recipients[$email] = true;
            }
            $owners = count($recipients) - $before;
        }

        $sent = $this->deliver(array_keys($recipients));

        if ($sent > 0) {
            Setting::set('maintenance.notify.last_sent_at', now()->toIso8601String());
        }

        return ['sent' => $sent, 'admins' => $admins, 'owners' => $owners];
    }

    /**
     * Send the rendered notice to a single address (used by "Send Test Notice").
     */
    public function sendTestNotice(string $email): bool
    {
        return $this->deliver([$email]) === 1;
    }

    public function renderSubject(): string
    {
        return $this->applyPlaceholders(
            $this->stringSetting('maintenance.notify.subject', 'Scheduled maintenance upcoming')
        );
    }

    public function renderMessage(): string
    {
        return $this->applyPlaceholders($this->stringSetting(
            'maintenance.notify.message',
            'We have scheduled maintenance on {date} from {start_time} to {end_time} ({timezone}).'
        ));
    }

    /**
     * Replace {date}, {start_time}, {end_time} and {timezone} with the
     * scheduled window, when one is configured.
     */
    private function applyPlaceholders(string $template): string
    {
        $window = $this->maintenance->scheduleWindow();

        if ($window === null) {
            $replacements = [
                '{date}' => 'a date to be confirmed',
                '{start_time}' => 'TBC',
                '{end_time}' => 'TBC',
                '{timezone}' => 'UTC',
            ];
        } else {
            $start = $window['start']->setTimezone($window['timezone']);
            $end = $window['end']->setTimezone($window['timezone']);
            $replacements = [
                '{date}' => $start->format('M j, Y'),
                '{start_time}' => $start->format('H:i'),
                '{end_time}' => $end->format('H:i'),
                '{timezone}' => $window['timezone'],
            ];
        }

        return strtr($template, $replacements);
    }

    /**
     * @param  array<int, string>  $emails
     */
    private function deliver(array $emails): int
    {
        $subject = $this->renderSubject();
        $body = $this->renderMessage()."\n\n".config('app.name');
        $sent = 0;

        foreach ($emails as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                Mail::raw($body, function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                });
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Maintenance notice email failed', [
                    'recipient' => $email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * @return array<int, string>
     */
    private function emailsForRole(string $role): array
    {
        try {
            return User::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('role', $role)
                ->whereNotNull('email')
                ->pluck('email')
                ->map(static fn ($email): string => trim((string) $email))
                ->filter()
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function boolSetting(string $key, bool $default): bool
    {
        try {
            return filter_var(Setting::get($key, $default), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return $default;
        }
    }

    private function stringSetting(string $key, string $default): string
    {
        try {
            $value = trim((string) (Setting::get($key, $default) ?? ''));
        } catch (\Throwable) {
            return $default;
        }

        return $value === '' ? $default : $value;
    }
}
