<?php

namespace Tests\Unit;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Terminal;
use App\Models\TurnstileEvent;
use App\Models\User;
use App\Services\HostAddressResolver;
use App\Services\TurnstileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TurnstileServiceMqttGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('turnstile.network.relay_allowed_origins', ['http://relay-gateway.local']);
        $resolver = $this->createMock(HostAddressResolver::class);
        $resolver->method('resolve')->willReturn(['10.20.30.40']);
        $this->app->instance(HostAddressResolver::class, $resolver);
    }

    #[Test]
    public function mqtt_gateway_driver_posts_a_non_retained_dry_contact_pulse_payload(): void
    {
        Http::fake([
            'http://relay-gateway.local/unlock' => Http::response([
                'success' => true,
                'topic' => '/dingtian/relay100/in/r1',
                'pulse_ms' => 1000,
                'final_state' => 'OFF',
            ]),
        ]);

        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
        ]);
        $terminal = Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => 'http://relay-gateway.local',
                'relay_gateway_token' => 'gateway-secret',
                'mqtt_topic_prefix' => '/dingtian/relay100',
                'relay_channel' => 1,
                'relay_pulse_ms' => 1000,
                'relay_contact_mode' => 'normally_open',
            ],
        ]);

        $unlocked = app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id, $member->id, $checkIn->id);

        $this->assertTrue($unlocked);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();

            return $request->url() === 'http://relay-gateway.local/unlock'
                && $request->hasHeader('Authorization', 'Bearer gateway-secret')
                && ($payload['driver'] ?? null) === 'mqtt_gateway'
                && ($payload['topic'] ?? null) === '/dingtian/relay100/in/r1'
                && ($payload['retain'] ?? null) === false
                && ($payload['pulse_ms'] ?? null) === 1000
                && ($payload['contact_mode'] ?? null) === 'normally_open'
                && ($payload['sequence'] ?? null) === ['OFF', 'ON', 'OFF'];
        });

        $this->assertDatabaseHas('turnstile_events', [
            'gym_id' => $gym->id,
            'terminal_id' => $terminal->id,
            'user_id' => $member->id,
            'check_in_id' => $checkIn->id,
            'event_type' => 'unlock_success',
            'success' => true,
        ]);
    }

    #[Test]
    public function mqtt_gateway_unlock_requests_return_before_the_physical_pulse_finishes(): void
    {
        Http::fake([
            'http://relay-gateway.local/unlock' => Http::response([
                'success' => true,
                'accepted' => true,
            ]),
        ]);

        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $terminal = Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => 'http://relay-gateway.local',
                'relay_gateway_token' => 'gateway-secret',
            ],
        ]);

        $unlocked = app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id, $member->id);

        $this->assertTrue($unlocked);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();

            return $request->url() === 'http://relay-gateway.local/unlock'
                && ($payload['wait_for_completion'] ?? null) === false;
        });
    }

    #[Test]
    public function mqtt_gateway_failure_is_logged_without_throwing(): void
    {
        Http::fake([
            'http://relay-gateway.local/unlock' => Http::response(['success' => false], 502),
        ]);

        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $terminal = Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => 'http://relay-gateway.local',
                'relay_gateway_token' => 'gateway-secret',
            ],
        ]);

        $unlocked = app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id, $member->id);

        $this->assertFalse($unlocked);
        $this->assertDatabaseHas('turnstile_events', [
            'gym_id' => $gym->id,
            'terminal_id' => $terminal->id,
            'user_id' => $member->id,
            'event_type' => 'unlock_failure',
            'success' => false,
        ]);
        $this->assertSame(1, TurnstileEvent::query()->where('event_type', 'unlock_failure')->count());
    }

    #[Test]
    public function direct_metadata_target_is_rejected_before_http(): void
    {
        Http::fake();
        [$gym, $terminal] = $this->terminal('169.254.169.254');

        $this->assertFalse(app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id));
        Http::assertNothingSent();
    }

    #[Test]
    public function unapproved_relay_origin_is_rejected_before_http(): void
    {
        Http::fake();
        [$gym, $terminal] = $this->terminal(null, [
            'relay_driver' => 'mqtt_gateway',
            'relay_gateway_url' => 'http://evil.example.test',
        ]);

        $this->assertFalse(app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id));
        Http::assertNothingSent();
    }

    #[Test]
    public function approved_relay_redirect_is_not_followed(): void
    {
        Http::fake([
            'http://relay-gateway.local/unlock' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data',
            ]),
            '*' => Http::response(['unexpected' => true]),
        ]);
        [$gym, $terminal] = $this->terminal(null, [
            'relay_driver' => 'mqtt_gateway',
            'relay_gateway_url' => 'http://relay-gateway.local',
        ]);

        $this->assertFalse(app(TurnstileService::class)->requestUnlock($gym->id, $terminal->id));
        Http::assertSentCount(1);
    }

    /** @return array{0:Gym,1:Terminal} */
    private function terminal(?string $ip, array $settings = []): array
    {
        $gym = Gym::factory()->create();
        $terminal = Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Policy test turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'ip_address' => $ip,
            'settings' => $settings,
        ]);

        return [$gym, $terminal];
    }
}
