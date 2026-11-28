<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Canonical implementation of soft maintenance mode.
 *
 * The mode itself lives in .env (MAINTENANCE_MODE) so it survives cache
 * flushes and is readable before the database on boot; everything around
 * it (visitor page copy, bypass token, allowed IPs, schedule) lives in
 * the settings table under maintenance.* keys.
 *
 * Used by the admin settings controllers, the MaintenanceMode middleware
 * and the maintenance:run-schedule command.
 */
class MaintenanceModeService
{
    public function isEnabled(): bool
    {
        return (bool) config('app.soft_maintenance_mode', false);
    }

    /**
     * Turn soft maintenance mode on or off (env + runtime config + caches).
     */
    public function setEnabled(bool $enabled): void
    {
        $this->updateEnvValue('MAINTENANCE_MODE', $enabled ? 'true' : 'false');
        Config::set('app.soft_maintenance_mode', $enabled);

        try {
            Cache::flush();
        } catch (\Throwable) {
            // A broken cache store must not stop maintenance from toggling.
        }

        $this->clearConfigCacheFile();

        if ($enabled && $this->boolSetting('maintenance.safety.auto_logout_users', false)) {
            $this->logOutStandardUsers();
        }
    }

    /**
     * Sign out every non-software-admin session (database driver only).
     * Best effort — a failure here must never block entering maintenance.
     */
    public function logOutStandardUsers(?string $keepSessionId = null): int
    {
        try {
            if ((string) config('session.driver') !== 'database') {
                return 0;
            }

            $adminIds = User::withoutGlobalScopes()
                ->where('role', User::ROLE_SOFTWARE_ADMIN)
                ->pluck('id');

            $query = DB::table((string) config('session.table', 'sessions'))
                ->where(function ($q) use ($adminIds) {
                    $q->whereNull('user_id')->orWhereNotIn('user_id', $adminIds);
                });

            if ($keepSessionId !== null) {
                $query->where('id', '!=', $keepSessionId);
            }

            return (int) $query->delete();
        } catch (\Throwable $e) {
            Log::warning('Maintenance auto-logout failed', ['error' => $e->getMessage()]);

            return 0;
        }
    }

    // ------------------------------------------------------------------
    // Visitor page
    // ------------------------------------------------------------------

    /**
     * Copy and options for the public maintenance page. Defaults match the
     * original hard-coded page so behaviour is unchanged until customised.
     *
     * @return array<string, mixed>
     */
    public function pageSettings(): array
    {
        return [
            'title' => $this->stringSetting('maintenance.page.title', "We'll be back shortly"),
            'headline' => $this->stringSetting('maintenance.page.headline', 'Scheduled platform maintenance'),
            'message' => $this->stringSetting(
                'maintenance.page.message',
                'The site is temporarily offline for scheduled maintenance. Check back later.'
            ),
            'support_email' => $this->stringSetting('maintenance.page.support_email', ''),
            'status_url' => $this->stringSetting('maintenance.page.status_url', ''),
            'show_eta' => $this->boolSetting('maintenance.page.show_eta', true),
            'show_branding' => $this->boolSetting('maintenance.page.show_branding', true),
        ];
    }

    /**
     * Everything the maintenance Blade view needs, including the estimated
     * return time when a scheduled window provides one.
     *
     * @return array<string, mixed>
     */
    public function pagePayload(): array
    {
        $page = $this->pageSettings();
        $page['estimated_return'] = null;

        if ($page['show_eta']) {
            $window = $this->scheduleWindow();
            if ($window !== null && $window['end']->isFuture()) {
                $page['estimated_return'] = $window['end']
                    ->setTimezone($window['timezone'])
                    ->format('M j, Y H:i').' '.$window['timezone'];
            }
        }

        return $page;
    }

    public function retryAfterSeconds(): int
    {
        try {
            $value = (int) Setting::get('maintenance.retry_after_seconds', 3600);
        } catch (\Throwable) {
            $value = 3600;
        }

        return max(30, min(86400, $value ?: 3600));
    }

    // ------------------------------------------------------------------
    // Bypass token + allowed IPs
    // ------------------------------------------------------------------

    public function bypassTokenSet(): bool
    {
        return $this->rawBypassToken() !== '';
    }

    public function bypassTokenValid(?string $candidate): bool
    {
        $token = $this->rawBypassToken();
        if ($token === '' || $candidate === null || $candidate === '') {
            return false;
        }

        return hash_equals($token, $candidate);
    }

    /**
     * Cookie value proving a valid token was presented, without storing the
     * token itself in the browser.
     */
    public function bypassCookieValue(): ?string
    {
        $token = $this->rawBypassToken();

        return $token === '' ? null : hash('sha256', $token);
    }

    public function bypassCookieValid(?string $candidate): bool
    {
        $expected = $this->bypassCookieValue();

        return $expected !== null && $candidate !== null && hash_equals($expected, $candidate);
    }

    /**
     * @return array<int, string>
     */
    public function allowedIps(): array
    {
        try {
            $entries = Setting::get('maintenance.access.allowed_ips', []);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($entries)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($entry): string => trim((string) $entry),
            $entries
        ), static fn (string $entry): bool => $entry !== ''));
    }

    public function allowedIpAccessEnabled(): bool
    {
        return $this->boolSetting('maintenance.access.allow_ips', false);
    }

    // ------------------------------------------------------------------
    // Schedule
    // ------------------------------------------------------------------

    public function scheduleEnabled(): bool
    {
        return $this->boolSetting('maintenance.schedule.enabled', false);
    }

    /**
     * Parse the stored schedule into concrete UTC instants, or null when
     * the schedule is disabled or not filled in correctly.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, timezone: string, recurrence: string}|null
     */
    public function scheduleWindow(): ?array
    {
        if (! $this->scheduleEnabled()) {
            return null;
        }

        $timezone = $this->stringSetting('maintenance.schedule.timezone', 'UTC');
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = 'UTC';
        }

        $start = $this->parseLocal(
            $this->stringSetting('maintenance.schedule.start_date', ''),
            $this->stringSetting('maintenance.schedule.start_time', ''),
            $timezone
        );
        $end = $this->parseLocal(
            $this->stringSetting('maintenance.schedule.end_date', ''),
            $this->stringSetting('maintenance.schedule.end_time', ''),
            $timezone
        );

        if ($start === null || $end === null || $end->lessThanOrEqualTo($start)) {
            return null;
        }

        return [
            'start' => $start,
            'end' => $end,
            'timezone' => $timezone,
            'recurrence' => $this->stringSetting('maintenance.schedule.recurrence', 'one_time'),
        ];
    }

    private function parseLocal(string $date, string $time, string $timezone): ?CarbonImmutable
    {
        if ($date === '' || $time === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time, $timezone)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function rawBypassToken(): string
    {
        try {
            return trim((string) (Setting::get('maintenance.bypass.token', '') ?? ''));
        } catch (\Throwable) {
            return '';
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
            $value = Setting::get($key, $default);
        } catch (\Throwable) {
            return $default;
        }

        $value = trim((string) ($value ?? ''));

        return $value === '' ? $default : $value;
    }

    /**
     * The env file maintenance state is persisted to. Uses the file the app
     * actually booted from (e.g. .env.preview under APP_ENV=preview), so a
     * non-production environment never rewrites the production .env.
     */
    protected function envFilePath(): string
    {
        return app()->environmentFilePath();
    }

    private function updateEnvValue(string $key, string $value): void
    {
        $envPath = $this->envFilePath();
        if (! file_exists($envPath)) {
            return;
        }

        $envContent = (string) file_get_contents($envPath);
        $pattern = "/^{$key}=.*/m";
        $replacement = "{$key}={$value}";

        if (preg_match($pattern, $envContent)) {
            $envContent = preg_replace($pattern, $replacement, $envContent);
        } else {
            $envContent .= "\n{$replacement}";
        }

        file_put_contents($envPath, $envContent);
    }

    private function clearConfigCacheFile(): void
    {
        try {
            $configCachePath = app()->getCachedConfigPath();
            if (File::exists($configCachePath)) {
                File::delete($configCachePath);
            }
        } catch (\Throwable) {
            // Ignore — a stale config cache only delays the toggle by one deploy.
        }
    }
}
