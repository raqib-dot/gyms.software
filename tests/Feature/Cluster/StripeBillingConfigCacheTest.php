<?php

namespace Tests\Feature\Cluster;

use App\Models\Setting;
use App\Services\ServerConnector;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mockery;
use Tests\TestCase;

class StripeBillingConfigCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_node_prefers_database_backed_stripe_settings(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.stripe.billing_enabled', false);
        config()->set('services.stripe.key', 'pk_env');
        config()->set('services.stripe.secret', 'sk_env');
        config()->set('services.stripe.webhook_secret', 'whsec_env');

        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        Setting::set('services.stripe.key', 'pk_db');
        Setting::set('services.stripe.secret', 'sk_db', 'encrypted');
        Setting::set('services.stripe.webhook_secret', 'whsec_db', 'encrypted');

        $resolved = $this->app->make(StripeBillingConfigService::class)->resolveConfig();

        $this->assertTrue($resolved['billing_enabled']);
        $this->assertSame('pk_db', $resolved['key']);
        $this->assertSame('sk_db', $resolved['secret']);
        $this->assertSame('whsec_db', $resolved['webhook_secret']);
    }

    public function test_child_node_fetches_stripe_config_from_admin_and_caches_it_in_settings(): void
    {
        config()->set('cluster.node_role', 'client');

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->once()->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/config/stripe')->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('stripe')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_remote',
            'secret' => 'sk_remote',
            'webhook_secret' => 'whsec_remote',
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(StripeBillingConfigService::class)->resolveConfig();

        $this->assertTrue($resolved['billing_enabled']);
        $this->assertSame('pk_remote', $resolved['key']);
        $this->assertSame('sk_remote', $resolved['secret']);
        $this->assertSame('whsec_remote', $resolved['webhook_secret']);
        $this->assertTrue((bool) Setting::get('services.stripe.billing_enabled'));
        $this->assertSame('pk_remote', Setting::get('services.stripe.key'));
        $this->assertSame('sk_remote', Setting::get('services.stripe.secret'));
        $this->assertSame('whsec_remote', Setting::get('services.stripe.webhook_secret'));
    }

    public function test_child_node_uses_cached_database_values_when_admin_is_unreachable(): void
    {
        config()->set('cluster.node_role', 'client');

        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        Setting::set('services.stripe.key', 'pk_cached');
        Setting::set('services.stripe.secret', 'sk_cached', 'encrypted');
        Setting::set('services.stripe.webhook_secret', 'whsec_cached', 'encrypted');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andThrow(new \RuntimeException('admin unreachable'));
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(StripeBillingConfigService::class)->resolveConfig();

        $this->assertTrue($resolved['billing_enabled']);
        $this->assertSame('pk_cached', $resolved['key']);
        $this->assertSame('sk_cached', $resolved['secret']);
        $this->assertSame('whsec_cached', $resolved['webhook_secret']);
    }

    public function test_child_node_does_not_fall_back_to_env_style_runtime_values_when_no_cache_exists(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.key', 'pk_env');
        config()->set('services.stripe.secret', 'sk_env');
        config()->set('services.stripe.webhook_secret', 'whsec_env');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andThrow(new \RuntimeException('admin unreachable'));
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(StripeBillingConfigService::class)->resolveConfig();

        $this->assertFalse($resolved['billing_enabled']);
        $this->assertSame('', $resolved['key']);
        $this->assertSame('', $resolved['secret']);
        $this->assertSame('', $resolved['webhook_secret']);
    }
}
