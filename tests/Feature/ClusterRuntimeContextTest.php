<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\ClusterContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterRuntimeContextTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function runtime_settings_override_cluster_env_fallback_config(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_url', 'https://env-admin.example.test');
        config()->set('cluster.auth_strategy', 'legacy_sso');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.runtime_role', 'client');
        Setting::set('cluster.admin_base_url', 'https://db-admin.example.test');
        Setting::set('cluster.auth_strategy', 'local');
        Setting::set('cluster.admin_hosts_tenants', false, 'boolean');

        app(ClusterContext::class)->hydrateConfig();

        $this->assertSame('client', config('cluster.node_role'));
        $this->assertSame('https://db-admin.example.test', config('cluster.admin_url'));
        $this->assertSame('local', config('cluster.auth_strategy'));
        $this->assertFalse((bool) config('cluster.admin_hosts_tenants'));
    }

    #[Test]
    public function cluster_context_falls_back_to_config_when_runtime_settings_are_missing(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://fallback-admin.example.test');
        config()->set('cluster.auth_strategy', 'legacy_sso');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::forget('cluster.runtime_role');
        Setting::forget('cluster.admin_base_url');
        Setting::forget('cluster.auth_strategy');
        Setting::forget('cluster.admin_hosts_tenants');

        app(ClusterContext::class)->hydrateConfig();

        $this->assertSame('client', config('cluster.node_role'));
        // The env/config admin URL is a bootstrap-only fallback: once the
        // database is available, the admin URL must come from runtime settings
        // or the server_nodes registry, never from config.
        $this->assertSame('', config('cluster.admin_url'));
        $this->assertSame('legacy_sso', config('cluster.auth_strategy'));
        $this->assertTrue((bool) config('cluster.admin_hosts_tenants'));
    }

    #[Test]
    public function admin_url_resolves_from_registered_admin_node_when_runtime_base_url_is_missing(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://fallback-admin.example.test');

        $adminUuid = (string) Str::uuid();

        ServerNode::query()->create([
            'uuid' => $adminUuid,
            'name' => 'Admin Node',
            'url' => 'https://registry-admin.example.test/',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Setting::forget('cluster.admin_base_url');
        Setting::set('cluster.admin_node_uuid', $adminUuid);

        app(ClusterContext::class)->hydrateConfig();

        $this->assertSame('https://registry-admin.example.test', config('cluster.admin_url'));
    }
}
