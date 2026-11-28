<?php

namespace Tests\Feature\Cluster;

use App\Models\Setting;
use App\Services\ServerConnector;
use App\Services\TwilioConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mockery;
use Tests\TestCase;

class TwilioConfigServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_node_prefers_database_settings_over_runtime_config(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.twilio.account_sid', 'ACenv');
        config()->set('services.twilio.auth_token', 'env-token');
        config()->set('services.twilio.webhook_base_url', 'https://env.example.test');

        Setting::set('services.twilio.account_sid', 'ACdb');
        Setting::set('services.twilio.auth_token', 'db-token', 'encrypted');
        Setting::set('services.twilio.webhook_base_url', 'https://db.example.test');

        $resolved = $this->app->make(TwilioConfigService::class)->resolveConfig();

        $this->assertSame('ACdb', $resolved['account_sid']);
        $this->assertSame('db-token', $resolved['auth_token']);
        $this->assertSame('https://db.example.test', $resolved['webhook_base_url']);
    }

    public function test_child_node_fetches_admin_twilio_config_and_caches_it_locally(): void
    {
        config()->set('cluster.node_role', 'client');

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->once()->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/config/twilio')->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('sms_settings')->andReturn(null);
        $response->shouldReceive('json')->once()->with('twilio')->andReturn([
            'account_sid' => 'ACchild',
            'auth_token' => 'child-token',
            'webhook_base_url' => 'https://child.example.test',
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(TwilioConfigService::class)->resolveConfig();

        $this->assertSame('ACchild', $resolved['account_sid']);
        $this->assertSame('child-token', $resolved['auth_token']);
        $this->assertSame('https://child.example.test', $resolved['webhook_base_url']);
        $this->assertSame('ACchild', Setting::get('services.twilio.account_sid'));
        $this->assertSame('child-token', Setting::get('services.twilio.auth_token'));
        $this->assertSame('https://child.example.test', Setting::get('services.twilio.webhook_base_url'));
        $this->assertSame('ACchild', config('services.twilio.account_sid'));
    }

    public function test_child_node_uses_cached_database_values_when_admin_is_unreachable(): void
    {
        config()->set('cluster.node_role', 'client');

        Setting::set('services.twilio.account_sid', 'ACcached');
        Setting::set('services.twilio.auth_token', 'cached-token', 'encrypted');
        Setting::set('services.twilio.webhook_base_url', 'https://cached.example.test');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andThrow(new \RuntimeException('admin unreachable'));
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(TwilioConfigService::class)->resolveConfig();

        $this->assertSame('ACcached', $resolved['account_sid']);
        $this->assertSame('cached-token', $resolved['auth_token']);
        $this->assertSame('https://cached.example.test', $resolved['webhook_base_url']);
    }

    public function test_child_node_does_not_fall_back_to_env_style_runtime_values_when_no_cache_exists(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('services.twilio.account_sid', 'ACenv');
        config()->set('services.twilio.auth_token', 'env-token');
        config()->set('services.twilio.webhook_base_url', 'https://env.example.test');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andThrow(new \RuntimeException('admin unreachable'));
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(TwilioConfigService::class)->resolveConfig();

        $this->assertSame('', $resolved['account_sid']);
        $this->assertSame('', $resolved['auth_token']);
        $this->assertSame('', $resolved['webhook_base_url']);
    }
}
