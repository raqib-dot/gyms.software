<?php

namespace App\Services;

use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ClusterContext
{
    private const ROLE_ADMIN = 'admin';
    private const ROLE_CLIENT = 'client';

    private const AUTH_LOCAL = 'local';
    private const AUTH_LEGACY_SSO = 'legacy_sso';

    /**
     * @var array<string, bool>
     */
    private static array $deprecationWarnings = [];

    public function hydrateConfig(): void
    {
        config([
            'cluster.node_role' => $this->role(),
            'cluster.node_id' => $this->nodeId(),
            'cluster.admin_url' => $this->adminUrl(),
            'cluster.auth_strategy' => $this->authStrategy(),
            'cluster.admin_hosts_tenants' => $this->adminHostsTenants(),
            'cluster.admin_node_uuid' => $this->adminNodeUuid(),
            'cluster.cloudflare.enabled' => $this->cloudflareEnabled(),
            'cluster.cloudflare.api_token' => $this->cloudflareApiToken(),
            'cluster.cloudflare.zone_id' => $this->cloudflareZoneId(),
            'cluster.cloudflare.base_domain' => $this->cloudflareBaseDomain(),
            'cluster.cloudflare.fallback_origin' => $this->cloudflareFallbackOrigin(),
        ]);
    }

    public function role(): string
    {
        $configured = $this->runtimeSetting('cluster.runtime_role');
        if (is_string($configured) && in_array($configured, [self::ROLE_ADMIN, self::ROLE_CLIENT], true)) {
            return $configured;
        }

        $fallback = (string) config('cluster.node_role', self::ROLE_ADMIN);
        $fallback = in_array($fallback, [self::ROLE_ADMIN, self::ROLE_CLIENT], true) ? $fallback : self::ROLE_ADMIN;

        if ($this->envKeyPresent('NODE_ROLE')) {
            $this->warnDeprecatedEnvOnce('NODE_ROLE');
        }

        return $fallback;
    }

    public function nodeId(): string
    {
        $resolved = trim((string) $this->runtimeSetting('cluster.node_uuid', ''));
        if ($resolved !== '') {
            return $resolved;
        }

        $configured = trim((string) config('cluster.node_id', ''));
        if ($configured !== '') {
            return $configured;
        }

        return '';
    }

    public function adminNodeUuid(): ?string
    {
        $configured = trim((string) $this->runtimeSetting('cluster.admin_node_uuid', ''));
        if ($configured !== '') {
            return $configured;
        }

        $envConfigured = trim((string) config('cluster.admin_node_uuid', ''));
        if ($envConfigured !== '') {
            if ($this->envKeyPresent('CLUSTER_ADMIN_NODE_UUID')) {
                $this->warnDeprecatedEnvOnce('CLUSTER_ADMIN_NODE_UUID');
            }

            return $envConfigured;
        }

        return null;
    }

    public function adminUrl(): string
    {
        $configured = trim((string) $this->runtimeSetting('cluster.admin_base_url', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $adminUuid = trim((string) $this->adminNodeUuid());
        if ($adminUuid !== '' && $this->canUseDatabase()) {
            $adminNode = ServerNode::query()
                ->where('uuid', $adminUuid)
                ->where('is_admin_node', true)
                ->first(['url']);

            if ($adminNode && is_string($adminNode->url) && trim($adminNode->url) !== '') {
                return rtrim($adminNode->url, '/');
            }
        }

        // Bootstrap fallback only when runtime tables are unavailable (e.g. during install/migrations).
        if (!$this->canUseDatabase()) {
            $fallback = trim((string) config('cluster.admin_url', ''));
            if ($fallback !== '') {
                if ($this->envKeyPresent('CLUSTER_ADMIN_URL')) {
                    $this->warnDeprecatedEnvOnce('CLUSTER_ADMIN_URL');
                }

                return rtrim($fallback, '/');
            }
        }

        return '';
    }

    public function authStrategy(): string
    {
        $configured = trim((string) $this->runtimeSetting('cluster.auth_strategy', ''));
        if (in_array($configured, [self::AUTH_LOCAL, self::AUTH_LEGACY_SSO], true)) {
            return $configured;
        }

        $fallback = trim((string) config('cluster.auth_strategy', self::AUTH_LOCAL));
        if (!in_array($fallback, [self::AUTH_LOCAL, self::AUTH_LEGACY_SSO], true)) {
            $fallback = self::AUTH_LOCAL;
        }

        return $fallback;
    }

    public function adminHostsTenants(): bool
    {
        $configured = $this->runtimeSetting('cluster.admin_hosts_tenants');
        if ($configured !== null) {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) config('cluster.admin_hosts_tenants', true);
    }

    public function isAdmin(): bool
    {
        return $this->role() === self::ROLE_ADMIN;
    }

    public function isClient(): bool
    {
        return $this->role() === self::ROLE_CLIENT;
    }

    public function cloudflareEnabled(): bool
    {
        $configured = $this->runtimeSetting('cluster.cloudflare.enabled');
        if ($configured !== null) {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) config('cluster.cloudflare.enabled', false);
    }

    public function cloudflareApiToken(): string
    {
        $configured = $this->runtimeSetting('cluster.cloudflare.api_token');
        if ($configured !== null) {
            return trim((string) $configured);
        }

        return trim((string) config('cluster.cloudflare.api_token', ''));
    }

    public function cloudflareZoneId(): string
    {
        $configured = $this->runtimeSetting('cluster.cloudflare.zone_id');
        if ($configured !== null) {
            return trim((string) $configured);
        }

        return trim((string) config('cluster.cloudflare.zone_id', ''));
    }

    public function cloudflareBaseDomain(): string
    {
        $configured = $this->runtimeSetting('cluster.cloudflare.base_domain');
        if ($configured !== null) {
            $candidate = trim((string) $configured);
            return $candidate !== '' ? $candidate : 'gyms.software';
        }

        return trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
    }

    public function cloudflareFallbackOrigin(): string
    {
        $configured = $this->runtimeSetting('cluster.cloudflare.fallback_origin');
        if ($configured !== null) {
            return trim((string) $configured);
        }

        return trim((string) config('cluster.cloudflare.fallback_origin', ''));
    }

    public function snapshot(): array
    {
        return [
            'role' => $this->role(),
            'node_id' => $this->nodeId(),
            'admin_node_uuid' => $this->adminNodeUuid(),
            'admin_url' => $this->adminUrl(),
            'auth_strategy' => $this->authStrategy(),
            'admin_hosts_tenants' => $this->adminHostsTenants(),
            'database_available' => $this->canUseDatabase(),
            'runtime_source' => $this->canUseDatabase() ? 'settings+database' : 'env-config-fallback',
        ];
    }

    private function runtimeSetting(string $key, mixed $default = null): mixed
    {
        if (!$this->canUseDatabase()) {
            return $default;
        }

        $settings = $this->loadRuntimeSettings();

        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadRuntimeSettings(): array
    {
        $keys = [
            'cluster.runtime_role',
            'cluster.node_uuid',
            'cluster.admin_node_uuid',
            'cluster.admin_base_url',
            'cluster.auth_strategy',
            'cluster.admin_hosts_tenants',
            'cluster.cloudflare.enabled',
            'cluster.cloudflare.api_token',
            'cluster.cloudflare.zone_id',
            'cluster.cloudflare.base_domain',
            'cluster.cloudflare.fallback_origin',
        ];

        $items = Setting::query()
            ->whereIn('key', $keys)
            ->get(['key', 'value', 'type']);

        $settings = [];
        foreach ($items as $item) {
            if (!is_string($item->key) || $item->key === '') {
                continue;
            }

            $settings[$item->key] = Setting::get($item->key);
        }

        return $settings;
    }

    private function canUseDatabase(): bool
    {
        try {
            return Schema::hasTable('settings') && Schema::hasTable('server_nodes');
        } catch (\Throwable) {
            return false;
        }
    }

    private function warnDeprecatedEnvOnce(string $key): void
    {
        if (isset(self::$deprecationWarnings[$key])) {
            return;
        }

        self::$deprecationWarnings[$key] = true;

        Log::warning('Deprecated cluster env key in use; migrate to database runtime settings.', [
            'env_key' => $key,
            'replacement' => 'settings table (cluster.* keys)',
            'deprecation_window' => 'one release compatibility mode',
        ]);
    }

    private function envKeyPresent(string $key): bool
    {
        $value = env($key);

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }
}
