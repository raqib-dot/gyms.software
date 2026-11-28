<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

use function Illuminate\Support\defer;

/**
 * Best-effort delivery of platform security alerts to the configured
 * security email address and signed webhook endpoint.
 *
 * Alert delivery must never block or fail the underlying operation.
 */
class SecurityAlertService
{
    /**
     * Opt-in alerts and the setting that switches each one on.
     */
    public const OPT_IN_EVENTS = [
        'security.suspicious_login' => 'security.alerts.notify_suspicious_login',
        'security.role_changed' => 'security.alerts.notify_role_changes',
    ];

    /**
     * Where a client node sends its opt-in alerts on the admin node.
     */
    public const FORWARD_PATH = '/api/internal/security/alerts';

    /**
     * A password-guessing run trips the login throttle again and again. Send
     * one suspicious-login alert per address, IP and node in this many
     * minutes, and no more than MAX_LOGIN_ALERTS_PER_WINDOW in all, so the
     * run cannot flood the security inbox and webhook.
     */
    public const LOGIN_ALERT_WINDOW_MINUTES = 10;

    public const MAX_LOGIN_ALERTS_PER_WINDOW = 20;

    /**
     * @param  array<string, mixed>  $context
     */
    public function dispatch(string $event, string $title, array $context = []): void
    {
        $payload = [
            'event' => $event,
            'title' => $title,
            'context' => $context,
            'application' => (string) config('app.name'),
            'environment' => (string) app()->environment(),
            'occurred_at' => now()->toIso8601String(),
        ];

        $this->sendEmail($title, $payload);
        $this->sendWebhook($payload);
    }

    /**
     * Suspicious-login alerts are opt-in via settings.
     *
     * @param  array<string, mixed>  $context
     */
    public function dispatchSuspiciousLogin(string $title, array $context = []): void
    {
        $this->dispatchOptIn('security.suspicious_login', $title, $context);
    }

    /**
     * Role-change alerts are opt-in via settings.
     *
     * @param  array<string, mixed>  $context
     */
    public function dispatchRoleChange(string $title, array $context = []): void
    {
        $this->dispatchOptIn('security.role_changed', $title, $context);
    }

    /**
     * Send an opt-in alert when its switch is on here, and say whether it
     * was. The admin node also uses this for alerts a client node passes on.
     *
     * @param  array<string, mixed>  $context
     */
    public function deliverOptIn(string $event, string $title, array $context = []): bool
    {
        if (! $this->optInEnabled($event)) {
            return false;
        }

        if ($this->claimAlertSlot($event, $context)) {
            $this->dispatch($event, $title, $context);
        }

        return true;
    }

    /**
     * Whether this opt-in alert is switched on here.
     */
    public function optInEnabled(string $event): bool
    {
        $settingKey = self::OPT_IN_EVENTS[$event] ?? null;

        return $settingKey !== null && $this->settingBool($settingKey);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function dispatchOptIn(string $event, string $title, array $context): void
    {
        // The alert switches, the alerts address and the webhook are set on
        // the admin node and stored there only, so a client node reading its
        // own settings would always find them off. It hands the alert to the
        // admin node instead, which checks them and sends it.
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            // After the response, so a slow admin node never holds up the
            // login or the role change. "always" because a throttled login
            // answers with an error status, and the alert must still go.
            defer(fn () => $this->forwardToAdminNode($event, $title, $context), always: true);

            return;
        }

        $this->deliverOptIn($event, $title, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function forwardToAdminNode(string $event, string $title, array $context): void
    {
        // Once the admin node says this alert is off, stop asking for a few
        // minutes, so a run of blocked logins is not a run of calls to it.
        $offCacheKey = 'security_alerts:admin_off:'.$event;

        try {
            if (Cache::get($offCacheKey) === true) {
                return;
            }

            if (! $this->claimAlertSlot($event, $context)) {
                return;
            }

            // One try, no retries: a timed-out call may still be sending the
            // alert on the admin node, and trying again would send it twice.
            $response = app(ServerConnector::class)->toAdmin()
                ->retry(1, 0, throw: false)
                ->timeout(5)
                ->connectTimeout(3)
                ->post(self::FORWARD_PATH, [
                    'event' => $event,
                    'title' => mb_substr($title, 0, 255),
                    'context' => array_filter(
                        $context,
                        static fn ($value, $key): bool => is_string($key) && (is_scalar($value) || $value === null),
                        ARRAY_FILTER_USE_BOTH,
                    ),
                ]);

            if (! $response->successful()) {
                Log::warning('Security alert could not be passed to the admin node', [
                    'event' => $event,
                    'status' => $response->status(),
                ]);

                return;
            }

            if ($response->json('enabled') === false) {
                Cache::put($offCacheKey, true, now()->addMinutes(5));
            }
        } catch (\Throwable $e) {
            Log::warning('Security alert could not be passed to the admin node', [
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * False when this alert repeats one sent in the last few minutes, or
     * too many have gone out already (see LOGIN_ALERT_WINDOW_MINUTES).
     * Only suspicious-login alerts are limited: anyone can trigger them by
     * guessing passwords, while a role change needs a signed-in manager.
     *
     * @param  array<string, mixed>  $context
     */
    private function claimAlertSlot(string $event, array $context): bool
    {
        if ($event !== 'security.suspicious_login') {
            return true;
        }

        try {
            $window = self::LOGIN_ALERT_WINDOW_MINUTES * 60;
            $source = implode('|', [
                mb_strtolower(trim((string) ($context['email'] ?? ''))),
                trim((string) ($context['ip'] ?? '')),
                trim((string) ($context['node'] ?? '')),
            ]);

            if (! Cache::add('security_alerts:recent:'.$event.':'.sha1($source), true, $window)) {
                return false;
            }

            $totalKey = 'security_alerts:total:'.$event;
            if (RateLimiter::tooManyAttempts($totalKey, self::MAX_LOGIN_ALERTS_PER_WINDOW)) {
                return false;
            }

            RateLimiter::hit($totalKey, $window);

            return true;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendEmail(string $title, array $payload): void
    {
        try {
            $recipient = trim((string) (Setting::get('security.alerts.email', '') ?? ''));
            if ($recipient === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                return;
            }

            $lines = [
                'Security alert from '.$payload['application'].' ('.$payload['environment'].')',
                '',
                'Event: '.$payload['event'],
                'What happened: '.$title,
                'When: '.$payload['occurred_at'],
            ];

            foreach ((array) $payload['context'] as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $lines[] = ucfirst(str_replace('_', ' ', (string) $key)).': '.(string) $value;
                }
            }

            Mail::raw(implode("\n", $lines), function ($message) use ($recipient, $title) {
                $message->to($recipient)->subject('[Security] '.$title);
            });
        } catch (\Throwable $e) {
            Log::warning('Security alert email failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(array $payload): void
    {
        try {
            $url = trim((string) (Setting::get('security.alerts.webhook_url', '') ?? ''));
            if ($url === '' || ! str_starts_with($url, 'https://')) {
                return;
            }

            $body = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
            $secret = trim((string) (Setting::get('security.alerts.webhook_secret', '') ?? ''));

            $request = Http::timeout(6)->connectTimeout(4)->withHeaders([
                'Content-Type' => 'application/json',
                'X-GymSoftware-Event' => (string) $payload['event'],
            ]);

            if ($secret !== '') {
                $request = $request->withHeaders([
                    'X-GymSoftware-Signature' => hash_hmac('sha256', $body, $secret),
                ]);
            }

            $request->withBody($body, 'application/json')->post($url);
        } catch (\Throwable $e) {
            Log::warning('Security alert webhook failed', ['error' => $e->getMessage()]);
        }
    }

    private function settingBool(string $key): bool
    {
        try {
            return filter_var(Setting::get($key, false), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return false;
        }
    }
}
