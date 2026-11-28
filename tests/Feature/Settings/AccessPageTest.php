<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Models\TurnstileEvent;
use App\Models\User;
use App\Services\AccessSettingsPayload;
use App\Services\TenantContext;
use App\Support\Settings\GymAccessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AccessPageTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-08-05 10:00:00';

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse(self::NOW));

        // Nothing on this page may reach a real fingerprint engine or relay.
        Http::preventStrayRequests();

        // The page applies the gym timezone, which also moves the database
        // session timezone. Fixtures written before that would land an hour
        // out on MySQL's TIMESTAMP columns, so the same timezone is applied
        // here first.
        $this->gym = Gym::factory()->create(['timezone' => 'UTC']);
        TenantContext::applyGymTimezone('UTC');
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function the_tab_strip_calls_this_page_access_and_security(): void
    {
        $tab = collect($this->payload()['tabs'])->firstWhere('key', 'access');

        // Matches the sidebar item name, so the two navigations agree.
        $this->assertSame('Access & Security', $tab['label']);
        $this->assertSame(route('settings.access'), $tab['href']);
        $this->assertTrue($tab['current']);
    }

    #[Test]
    public function terminals_are_listed_with_the_status_their_heartbeat_earns(): void
    {
        $this->terminal('Front kiosk', 'kiosk', heartbeat: now()->subMinute());
        $this->terminal('Studio kiosk', 'kiosk', heartbeat: now()->subHour());
        $this->terminal('Back turnstile', 'turnstile_controller', status: 'offline', heartbeat: now()->subDay());

        $rows = collect($this->payload()['monitor']['terminals'])->keyBy('name');

        $this->assertSame('Online', $rows['Front kiosk']['status']['label']);

        // The row still says online in the database, but nothing has been heard
        // from it for an hour, so the page does not pretend otherwise.
        $this->assertSame('No heartbeat', $rows['Studio kiosk']['status']['label']);
        $this->assertSame('amber', $rows['Studio kiosk']['status']['tone']);

        $this->assertSame('Offline', $rows['Back turnstile']['status']['label']);
    }

    #[Test]
    public function kiosk_licences_are_terminals_too_and_read_their_own_last_use(): void
    {
        KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'last_used_at' => now()->subMinutes(2),
        ]);

        KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'last_used_at' => null,
        ]);

        $rows = collect($this->payload()['monitor']['terminals'])->keyBy('name');

        $this->assertSame('In use', $rows['Check-in terminal']['status']['label']);
        $this->assertSame('Not used yet', $rows['Registration terminal']['status']['label']);
    }

    #[Test]
    public function the_terminal_tile_counts_what_is_actually_answering(): void
    {
        $this->terminal('Front kiosk', 'kiosk', heartbeat: now()->subMinute());
        $this->terminal('Studio kiosk', 'kiosk', status: 'offline', heartbeat: now()->subDay());

        $tile = collect($this->payload()['tiles'])->firstWhere('key', 'terminals');

        $this->assertSame('1 / 2 online', $tile['value']);
        $this->assertSame('50% of your terminals are answering', $tile['note']);
        $this->assertSame('amber', $tile['tone']);
    }

    #[Test]
    public function entry_activity_is_counted_hour_by_hour_from_real_check_ins(): void
    {
        $this->checkIn('success', 'fingerprint', now()->subHours(2));
        $this->checkIn('success', 'fingerprint', now()->subHours(2)->addMinutes(5));
        $this->checkIn('success', 'pin', now());

        $tile = collect($this->payload()['tiles'])->firstWhere('key', 'fingerprint');

        // Twelve buckets, oldest first: the two fingerprint entries land two
        // hours back and the PIN entry is not counted here at all.
        $this->assertCount(12, $tile['series']);
        $this->assertSame(2, $tile['series'][9]);
        $this->assertSame(0, $tile['series'][11]);
    }

    #[Test]
    public function the_event_feed_carries_failed_entries_and_turnstile_trouble(): void
    {
        $terminal = $this->terminal('Front turnstile', 'turnstile_controller');

        TurnstileEvent::create([
            'gym_id' => $this->gym->id,
            'terminal_id' => $terminal->id,
            'event_type' => 'unlock_failure',
            'success' => false,
            'error_message' => 'Terminal offline',
            'event_at' => now()->subMinutes(10),
        ]);

        $this->checkIn('failed', 'pin', now()->subMinutes(5), 'invalid_pin');

        $events = collect($this->payload()['events']);

        $unlock = $events->firstWhere('event', 'Turnstile did not open');
        $this->assertSame('Front turnstile', $unlock['source']);
        $this->assertSame('Terminal offline', $unlock['detail']);
        $this->assertSame('critical', $unlock['severity']);

        $this->assertNotNull($events->firstWhere('severity', 'warning'));
    }

    #[Test]
    public function the_engine_card_carries_every_value_the_integrations_page_used_to_show(): void
    {
        $settings = $this->gym->settings ?? [];
        data_set($settings, 'biometric.url', 'https://engine.example.test');
        data_set($settings, 'biometric.api_key', 'engine-key-1234');
        data_set($settings, 'biometric.cloudflare_access_client_id', 'cf-id');
        data_set($settings, 'biometric.cloudflare_access_client_secret', 'cf-secret');
        data_set($settings, 'biometric.tunnel', [
            'hostname' => 'engine.tunnel.example.test',
            'tunnel_id' => 'tun-123',
            'tunnel_token' => 'tok-456',
            'service_url' => 'http://127.0.0.1:8790',
            'install_command' => 'cloudflared service install tok-456',
            'docker_command' => 'docker run cloudflare/cloudflared tunnel run --token tok-456',
        ]);
        $this->gym->forceFill(['settings' => $settings])->save();

        // The engine probe is cached; the fixture above must be what it reads.
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake(['https://engine.example.test/*' => Http::response(['status' => 'ok', 'scanner_connected' => true, 'sdk_version' => '2.4.1'], 200)]);

        $engine = $this->payload()['engine'];

        $this->assertSame('https://engine.example.test', $engine['url']);
        $this->assertSame('engine-key-1234', $engine['apiKey']);
        $this->assertSame('cf-id', $engine['cloudflareClientId']);
        $this->assertSame('cf-secret', $engine['cloudflareClientSecret']);
        $this->assertSame('Online', $engine['status']['label']);
        $this->assertSame('2.4.1', $engine['sdkVersion']);

        $tunnel = $engine['tunnel'];
        $items = collect($tunnel['items'])->keyBy('label');
        $this->assertSame('engine.tunnel.example.test', $items['Hostname']['value']);
        $this->assertSame('tun-123', $items['Tunnel ID']['value']);
        $this->assertSame('http://127.0.0.1:8790', $items['Local service URL']['value']);
        $this->assertSame('tok-456', $items['Tunnel token']['value']);
        $this->assertTrue($items['Tunnel token']['secret']);
        $this->assertSame('engine-key-1234', $items['FINGERPRINT_ENGINE_API_KEY']['value']);

        $commands = collect($tunnel['commands'])->keyBy('label');
        $this->assertSame('cloudflared service install tok-456', $commands['Service install']['value']);
        $this->assertSame('docker run cloudflare/cloudflared tunnel run --token tok-456', $commands['Docker command']['value']);
    }

    #[Test]
    public function saving_writes_the_relay_onto_a_turnstile_terminal(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'relay' => [
                    'name' => 'Main turnstile',
                    'location' => 'Reception',
                    'relay_channel' => 3,
                    'relay_pulse_ms' => 1500,
                    'relay_contact_mode' => 'normally_closed',
                    'kiosk_terminal_ids' => "front-kiosk-1\nfront-kiosk-2",
                ],
            ]))
            ->assertOk();

        $terminal = Terminal::query()->where('gym_id', $this->gym->id)->firstOrFail();

        $this->assertSame('Main turnstile', $terminal->name);
        $this->assertSame('Reception', $terminal->location);
        $this->assertSame('turnstile_controller', $terminal->device_type);
        $this->assertSame(3, $terminal->getSetting('relay_channel'));
        $this->assertSame(1500, $terminal->getSetting('relay_pulse_ms'));
        $this->assertSame('normally_closed', $terminal->getSetting('relay_contact_mode'));
        $this->assertSame(['front-kiosk-1', 'front-kiosk-2'], $terminal->getSetting('kiosk_terminal_ids'));

        // Both relay drivers hold the door for the same length of time.
        $this->assertSame(1500, $terminal->getSetting('unlock_duration'));
    }

    #[Test]
    public function a_gateway_address_sent_as_a_list_is_refused_as_not_an_address(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'relay' => ['relay_gateway_url' => ['http://10.0.0.5:8787']],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('relay.relay_gateway_url');
    }

    #[Test]
    public function the_lockout_saved_here_is_the_one_the_kiosk_enforces(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'rules' => ['pin_max_attempts' => 8, 'pin_lockout_minutes' => 15],
            ]))
            ->assertOk();

        $gym = $this->gym->fresh();

        $this->assertSame(8, GymAccessRules::pinMaxAttempts($gym));
        $this->assertSame(15, GymAccessRules::pinLockoutMinutes($gym));
        $this->assertSame(900, GymAccessRules::pinLockoutSeconds($gym));
    }

    #[Test]
    public function a_form_post_stores_typed_values_not_the_strings_it_arrives_as(): void
    {
        $this->actingAs($this->owner)
            ->put(route('settings.access.update'), $this->formPost([
                'rules.allow_guest_checkin' => '0',
                'rules.registration_require_email_otp' => '1',
                'rules.pin_max_attempts' => '8',
            ]))
            ->assertOk();

        $gym = $this->gym->fresh();
        $kiosk = $gym->kiosk_settings;

        $this->assertFalse($kiosk['allow_guest_checkin']);
        $this->assertTrue($kiosk['registration_require_email_otp']);
        $this->assertTrue($kiosk['registration_fingerprint_precheck']);
        $this->assertSame(8, $gym->getSetting('access.pin_lockout.max_attempts'));
    }

    #[Test]
    public function the_kiosk_locks_a_terminal_out_at_the_limit_saved_here(): void
    {
        $package = \App\Models\GymPackage::query()->create([
            'code' => 'pkg-access-test',
            'name' => 'Access test package',
            'description' => 'Access test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_pin' => true],
            'limits' => [],
        ]);

        $this->gym->update([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'rules' => ['pin_max_attempts' => 3, 'pin_lockout_minutes' => 10],
            ]))
            ->assertOk();

        $link = KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $wrongPin = fn () => $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => '99999'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        // Three wrong PINs use up the limit this page saved...
        $wrongPin()->assertStatus(400)->assertJsonPath('attempts_remaining', 2);
        $wrongPin()->assertStatus(400)->assertJsonPath('attempts_remaining', 1);
        $wrongPin()->assertStatus(400)->assertJsonPath('attempts_remaining', 0);

        // ...and the fourth is turned away without being checked at all.
        $wrongPin()->assertStatus(429);
    }

    #[Test]
    public function a_gateway_address_already_on_file_does_not_block_the_other_settings(): void
    {
        // The allow-list is checked when the address changes. An address that
        // is already saved stays as it is, so one stale URL cannot lock an
        // owner out of every other setting on the page.
        config(['turnstile.network.relay_allowed_origins' => []]);

        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'relay' => ['relay_gateway_url' => 'http://10.9.9.9:8787'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('relay.relay_gateway_url');

        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'rules' => ['pin_max_attempts' => 9],
            ]))
            ->assertOk();

        $this->assertSame(9, GymAccessRules::pinMaxAttempts($this->gym->fresh()));
    }

    #[Test]
    public function saving_leaves_an_audit_entry_and_never_the_gateway_token(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'relay' => ['relay_gateway_token' => 'a-new-secret', 'relay_channel' => 4],
            ]))
            ->assertOk();

        $log = AuditLog::query()->where('event', AccessSettingsPayload::SETTINGS_AUDIT_EVENT)->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame(4, $log->new_values['relay.relay_channel']);
        $this->assertSame('[redacted]', $log->new_values['relay.relay_gateway_token']);
    }

    #[Test]
    public function a_pulse_the_hardware_cannot_act_on_is_rejected(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), $this->form([
                'relay' => ['relay_pulse_ms' => 40],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('relay.relay_pulse_ms');
    }

    #[Test]
    public function staff_without_manage_rights_are_turned_away(): void
    {
        $staff = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'staff']);

        $this->actingAs($staff)->get(route('settings.access'))->assertForbidden();
        $this->actingAs($staff)->putJson(route('settings.access.update'), $this->form())->assertForbidden();
    }

    #[Test]
    public function the_health_endpoint_answers_with_the_live_slice_only(): void
    {
        $this->terminal('Front kiosk', 'kiosk', heartbeat: now()->subMinute());

        $response = $this->actingAs($this->owner)
            ->getJson(route('settings.access.health'))
            ->assertOk()
            ->assertJsonStructure(['tiles', 'monitor' => ['services', 'terminals', 'types', 'checkedAt'], 'events']);

        $this->assertArrayNotHasKey('form', $response->json());
    }

    #[Test]
    public function checking_the_services_reports_what_each_one_said(): void
    {
        $results = $this->actingAs($this->owner)
            ->postJson(route('settings.access.test'))
            ->assertOk()
            ->json('results');

        $this->assertSame(['fingerprint', 'relay'], array_column($results, 'key'));

        // No engine is configured for this gym, so the check says so rather
        // than reporting a service that is fine.
        $engine = collect($results)->firstWhere('key', 'fingerprint');
        $this->assertFalse($engine['ok']);
        $this->assertSame('No fingerprint engine is configured for this gym.', $engine['message']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $response = $this->actingAs($this->owner)->get(route('settings.access'))->assertOk();

        $matched = preg_match(
            '/<script[^>]*id="settings-access-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        $this->assertSame(1, $matched, 'The access settings page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        $this->assertIsArray($decoded, 'The access settings payload was not valid JSON.');

        return $decoded;
    }

    private function terminal(string $name, string $type, string $status = 'online', ?Carbon $heartbeat = null): Terminal
    {
        return Terminal::query()->create([
            'gym_id' => $this->gym->id,
            'name' => $name,
            'device_type' => $type,
            'status' => $status,
            'last_seen_at' => $heartbeat ?? now(),
            'last_heartbeat_at' => $heartbeat ?? now(),
        ]);
    }

    private function checkIn(string $status, string $method, Carbon $at, ?string $reason = null): CheckIn
    {
        return CheckIn::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->owner->id,
            'status' => $status,
            'check_in_method' => $method,
            'checked_in_at' => $at,
            'failure_reason' => $reason,
        ]);
    }

    /**
     * A complete, valid body with the given parts overridden.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        $base = [
            'relay' => [
                'name' => 'Front turnstile',
                'location' => '',
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => 'http://127.0.0.1:8787',
                'relay_gateway_token' => 'change-me',
                'mqtt_topic_prefix' => '/dingtian/relay100',
                'relay_channel' => 1,
                'relay_pulse_ms' => 1000,
                'relay_contact_mode' => 'normally_open',
                'kiosk_terminal_ids' => 'front-kiosk-1',
            ],
            'rules' => [
                'pin_max_attempts' => 5,
                'pin_lockout_minutes' => 5,
                'allow_guest_checkin' => true,
                'registration_fingerprint_precheck' => true,
                'registration_require_email_otp' => false,
                'registration_collect_photo' => true,
            ],
        ];

        foreach ($overrides as $key => $value) {
            $base[$key] = is_array($value) ? array_replace($base[$key], $value) : $value;
        }

        return $base;
    }

    /**
     * The same body with every leaf as a string, which is what PHP hands the
     * app after parsing the browser's FormData.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function formPost(array $overrides = []): array
    {
        $body = $this->form();

        foreach ($body as $section => $values) {
            foreach ($values as $key => $value) {
                $body[$section][$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        foreach ($overrides as $path => $value) {
            data_set($body, $path, $value);
        }

        return $body;
    }
}
