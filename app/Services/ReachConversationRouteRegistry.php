<?php

namespace App\Services;

use App\Models\EmailLog;
use App\Models\Gym;
use Illuminate\Support\Facades\Cache;

class ReachConversationRouteRegistry
{
    private const CACHE_KEY = 'reach:conversation:route-registry:v1';

    public function __construct(
        private readonly MailcowInboundSettingsService $inboundSettings,
    ) {}

    /**
     * @return array<string,mixed>|null
     */
    public function resolveByRecipient(string $recipientEmail): ?array
    {
        $recipientEmail = strtolower(trim($recipientEmail));
        if ($recipientEmail === '' || ! str_contains($recipientEmail, '@')) {
            return null;
        }

        [, $domain] = explode('@', $recipientEmail, 2);

        return $this->resolveByDomain($domain, $recipientEmail);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function resolveBySuppressedRecipient(string $recipientEmail): ?array
    {
        $recipientEmail = strtolower(trim($recipientEmail));
        if ($recipientEmail === '' || ! str_contains($recipientEmail, '@')) {
            return null;
        }

        $emailLog = EmailLog::query()
            ->where('recipient_email', $recipientEmail)
            ->whereNotNull('gym_id')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        if (! $emailLog instanceof EmailLog || ! is_numeric($emailLog->gym_id)) {
            return null;
        }

        $gym = Gym::query()
            ->select(['id', 'uuid', 'name', 'settings', 'server_node_id'])
            ->find((int) $emailLog->gym_id);

        return $gym instanceof Gym ? $this->buildGymRoute($gym) : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function resolveAdminFallbackRoute(?string $recipientEmail = null): ?array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return null;
        }

        $recipientEmail = strtolower(trim((string) $recipientEmail));
        $recipientDomain = null;
        if ($recipientEmail !== '' && str_contains($recipientEmail, '@')) {
            [, $recipientDomain] = explode('@', $recipientEmail, 2);
            $recipientDomain = strtolower(trim($recipientDomain, '.'));
        }

        $platformDomain = strtolower(trim((string) data_get($this->inboundSettings->adminRuntimeSettings(), 'platform_domain', '')));

        return [
            'scope' => 'platform',
            'inbound_domain' => $platformDomain !== '' ? $platformDomain : ($recipientDomain ?: null),
            'inbound_mode' => 'platform',
            'recipient_email' => $recipientEmail !== '' ? $recipientEmail : null,
            'is_fallback' => true,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function resolveByDomain(string $domain, ?string $recipientEmail = null): ?array
    {
        $domain = strtolower(trim($domain, '.'));
        if ($domain === '') {
            return null;
        }

        $routes = $this->routes();

        if (isset($routes['platform'][$domain])) {
            return $routes['platform'][$domain];
        }

        return $routes['gyms'][$domain] ?? null;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{platform: array<string,array<string,mixed>>, gyms: array<string,array<string,mixed>>}
     */
    private function routes(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addMinutes(10), function (): array {
            $platformRoutes = [];
            $platformDomain = strtolower(trim((string) data_get($this->inboundSettings->adminRuntimeSettings(), 'platform_domain', '')));
            if ($platformDomain !== '') {
                $platformRoutes[$platformDomain] = [
                    'scope' => 'platform',
                    'inbound_domain' => $platformDomain,
                    'inbound_mode' => 'platform',
                    'recipient_email' => null,
                ];
            }

            $gymRoutes = [];
            Gym::query()
                ->select(['id', 'uuid', 'name', 'settings', 'server_node_id', 'custom_domain', 'is_active'])
                ->where('is_active', true)
                ->whereNotNull('custom_domain')
                ->where('custom_domain', '!=', '')
                ->get()
                ->each(function (Gym $gym) use (&$gymRoutes): void {
                    $route = $this->buildProvisionedGymRoute($gym);
                    if ($route === null) {
                        return;
                    }

                    $gymRoutes[(string) $route['inbound_domain']] = $route;
                });

            return [
                'platform' => $platformRoutes,
                'gyms' => $gymRoutes,
            ];
        });
    }

    /**
     * @return array<string,mixed>|null
     */
    private function buildProvisionedGymRoute(Gym $gym): ?array
    {
        $domain = strtolower(trim((string) ($gym->custom_domain ?? ''), '.'));
        if ($domain === '') {
            return null;
        }

        $provisioning = is_array(data_get($gym->settings, 'mailcow.provisioning'))
            ? data_get($gym->settings, 'mailcow.provisioning')
            : [];

        $status = strtolower(trim((string) data_get($provisioning, 'status', '')));
        $mode = app(ReachConversationAliasService::class)->normalizeInboundMode(
            (string) data_get($provisioning, 'mode', ReachConversationAliasService::MODE_OFF)
        );
        $provisionedDomain = strtolower(trim((string) data_get($provisioning, 'domain', $domain), '.'));

        if ($status !== 'provisioned'
            || $mode !== ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN
            || $provisionedDomain !== $domain) {
            return null;
        }

        return $this->buildGymRoute($gym, $domain, $mode);
    }

    /**
     * @return array<string,mixed>
     */
    private function buildGymRoute(
        Gym $gym,
        ?string $inboundDomain = null,
        ?string $inboundMode = null,
    ): array {
        $inboundDomain = strtolower(trim((string) $inboundDomain));
        $inboundMode = (string) ($inboundMode ?? ReachConversationAliasService::MODE_OFF);

        return [
            'scope' => 'gym',
            'gym_id' => $gym->id,
            'gym_uuid' => (string) $gym->uuid,
            'gym_name' => (string) $gym->name,
            'server_node_id' => $gym->server_node_id,
            'inbound_domain' => $inboundDomain !== '' ? $inboundDomain : null,
            'inbound_mode' => $inboundMode,
            'sender_domain' => null,
        ];
    }
}
