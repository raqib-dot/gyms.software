<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\KioskPairing;
use App\Models\Setting;
use App\Models\User;
use App\Services\KioskPairingService;
use App\Services\ServerConnector;
use App\Support\Kiosk\PairingWords;
use App\Support\Settings\TurnstileRelayConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A fresh kiosk shows three words; staff type them into the Terminals page;
 * the kiosk polls gyms.software and receives its link, secret and relay.
 */
class KioskPairingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    #[Test]
    public function a_kiosk_gets_a_three_word_key_and_sees_it_pending_until_linked(): void
    {
        $response = $this->postJson('/api/kiosk/pairing', [
            'kiosk_type' => 'check_in',
            'device' => ['model' => 'rk3566_r', 'serial' => '5182026070300020', 'app_version' => '1.0.0-checkin'],
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['code', 'display', 'poll_token', 'expires_at', 'poll_interval_seconds']);

        $code = $response->json('code');
        $this->assertSame($code, PairingWords::normalize($code), 'the code is three list words joined by hyphens');
        $this->assertCount(3, explode('-', $code));
        $this->assertSame(str_replace('-', ' ', $code), $response->json('display'));

        $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token='.$response->json('poll_token'))
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        // Someone else's token gets nothing.
        $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token=not-the-token')
            ->assertNotFound();

        $this->assertDatabaseHas('kiosk_pairings', [
            'code' => $code,
            'kiosk_type' => KioskLink::TYPE_CHECK_IN,
            'status' => KioskPairing::STATUS_PENDING,
        ]);
    }

    #[Test]
    public function staff_link_the_kiosk_from_the_terminals_page_and_the_kiosk_receives_its_credentials(): void
    {
        [$gym, $owner, $link] = $this->gymWithSignInLicence();
        app(TurnstileRelayConfig::class)->save($gym, null, 'Front turnstile', 'Entrance', array_merge(app(TurnstileRelayConfig::class)->defaults(), [
            'relay_gateway_url' => 'http://192.168.1.50:8787',
            'relay_gateway_token' => 'gate-token',
            'kiosk_terminal_ids' => ['front-kiosk-1', 'side-kiosk-1'],
            'relay_pulse_ms' => 750,
        ]));

        $start = $this->postJson('/api/kiosk/pairing', ['kiosk_type' => 'checkin'])->assertCreated();
        $code = (string) $start->json('code');

        // Typed with capitals and commas — the page forgives that.
        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => strtoupper(str_replace('-', ', ', $code)),
            ])
            ->assertRedirect(route('settings.kiosk.links.index'))
            ->assertSessionHas('success', 'Kiosk linked. It will connect itself in a few seconds.');

        $poll = $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token='.$start->json('poll_token'))
            ->assertOk()
            ->assertJsonPath('status', 'claimed')
            ->assertJsonPath('kiosk.type', KioskLink::TYPE_CHECK_IN)
            ->assertJsonPath('kiosk.secret', $link->secret())
            ->assertJsonPath('kiosk.gym_name', $gym->name)
            ->assertJsonPath('kiosk.relay.gateway_url', 'http://192.168.1.50:8787')
            ->assertJsonPath('kiosk.relay.gateway_token', 'gate-token')
            ->assertJsonPath('kiosk.relay.device_id', 'front-kiosk-1')
            ->assertJsonPath('kiosk.relay.pulse_ms', 750)
            ->assertJsonPath('kiosk.relay.contact_mode', 'normally_open');

        $url = (string) $poll->json('kiosk.url');
        $this->assertStringContainsString('/kiosk/'.$link->short_code, $url);
        $this->assertStringNotContainsString('secret=', $url, 'the secret travels separately; the app appends it');

        // Delivered again on a retry (a dropped response must not strand the kiosk)...
        $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token='.$start->json('poll_token'))
            ->assertOk()
            ->assertJsonPath('status', 'claimed');

        // ...but the key cannot be linked a second time.
        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => $code,
            ])
            ->assertSessionHas('error', 'That kiosk has already been linked.');
    }

    #[Test]
    public function a_key_that_is_not_three_list_words_or_is_unknown_is_rejected_before_anything_is_stored(): void
    {
        [$gym, $owner, $link] = $this->gymWithSignInLicence();

        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => 'amber tiger',
            ])
            ->assertSessionHas('error', 'Enter the three words exactly as the kiosk shows them, for example "amber tiger kiosk".');

        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => 'amber tiger kiosk',
            ])
            ->assertSessionHas('error', 'No kiosk is showing that key. Check the words and try again.');
    }

    #[Test]
    public function a_kiosk_running_another_app_flavour_cannot_be_linked_to_a_sign_in_licence(): void
    {
        [$gym, $owner, $link] = $this->gymWithSignInLicence();
        $code = (string) $this->postJson('/api/kiosk/pairing', ['kiosk_type' => 'pos'])->assertCreated()->json('code');

        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => $code,
            ])
            ->assertSessionHas('error', 'That kiosk is running the POS app, so link it from a POS licence.');

        $this->assertSame(KioskPairing::STATUS_PENDING, KioskPairing::query()->where('code', $code)->value('status'));
    }

    #[Test]
    public function an_expired_key_tells_staff_to_ask_the_kiosk_for_a_new_one(): void
    {
        [$gym, $owner, $link] = $this->gymWithSignInLicence();
        $start = $this->postJson('/api/kiosk/pairing', ['kiosk_type' => 'check_in'])->assertCreated();
        $code = (string) $start->json('code');

        $this->travel(KioskPairingService::TTL_MINUTES + 1)->minutes();

        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => $code,
            ])
            ->assertSessionHas('error', 'That kiosk key has expired. Tap "New key" on the kiosk and enter the new one.');

        $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token='.$start->json('poll_token'))
            ->assertOk()
            ->assertJsonPath('status', 'expired');
    }

    #[Test]
    public function a_gym_on_a_client_node_relays_the_claim_to_gym_software(): void
    {
        config()->set('cluster.node_role', 'client');
        [$gym, $owner, $link] = $this->gymWithSignInLicence();

        Http::fake([
            'https://admin.example.test/api/internal/kiosk-pairings/claim*' => Http::response([
                'result' => KioskPairingService::RESULT_OK,
                'message' => 'Kiosk linked. It will connect itself in a few seconds.',
            ]),
        ]);
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andReturnUsing(fn () => Http::baseUrl('https://admin.example.test'));
        $this->app->instance(ServerConnector::class, $connector);

        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), [
                'link_id' => $link->id,
                'kiosk_key' => 'amber tiger kiosk',
            ])
            ->assertSessionHas('success', 'Kiosk linked. It will connect itself in a few seconds.');

        Http::assertSent(function ($request) use ($gym, $link): bool {
            return str_ends_with($request->url(), '/api/internal/kiosk-pairings/claim')
                && $request['code'] === 'amber tiger kiosk'
                && (int) $request['gym_id'] === (int) $gym->id
                && (int) $request['kiosk_link_id'] === (int) $link->id
                && $request['kiosk_type'] === KioskLink::TYPE_CHECK_IN
                && $request['secret'] === $link->secret()
                && str_contains((string) $request['url'], '/kiosk/'.$link->short_code);
        });

        // Nothing is stored locally on the client node.
        $this->assertDatabaseCount('kiosk_pairings', 0);
    }

    #[Test]
    public function the_pairing_api_only_answers_on_the_admin_node(): void
    {
        // The runtime role lives in settings (seeded as admin); config is only a fallback.
        Setting::set('cluster.runtime_role', 'client');
        config()->set('cluster.node_role', 'client');

        $this->postJson('/api/kiosk/pairing', ['kiosk_type' => 'check_in'])->assertNotFound();
    }

    #[Test]
    public function the_admin_node_accepts_a_signed_claim_from_a_client_node(): void
    {
        $start = $this->postJson('/api/kiosk/pairing', ['kiosk_type' => 'check_in'])->assertCreated();
        $code = (string) $start->json('code');

        // Exercise the controller directly; request signing is covered by the
        // internal API middleware tests.
        $this->withoutMiddleware(\App\Http\Middleware\ValidateInternalApiRequest::class)
            ->postJson('/api/internal/kiosk-pairings/claim', [
                'code' => $code,
                'gym_id' => 42,
                'gym_uuid' => (string) Str::uuid(),
                'gym_name' => 'Premium Fitness',
                'kiosk_link_id' => 7,
                'kiosk_type' => 'check_in',
                'url' => 'https://premiumfitness.one/kiosk/ABCDEFGHIJ',
                'secret' => 'kiosk-secret',
                'relay' => ['gateway_url' => 'http://192.168.1.50:8787', 'device_id' => 'front-kiosk-1', 'channel' => 2, 'pulse_ms' => 1000, 'contact_mode' => 'normally_closed'],
            ])
            ->assertOk()
            ->assertJsonPath('result', KioskPairingService::RESULT_OK);

        $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token='.$start->json('poll_token'))
            ->assertOk()
            ->assertJsonPath('status', 'claimed')
            ->assertJsonPath('kiosk.url', 'https://premiumfitness.one/kiosk/ABCDEFGHIJ')
            ->assertJsonPath('kiosk.secret', 'kiosk-secret')
            ->assertJsonPath('kiosk.gym_name', 'Premium Fitness')
            ->assertJsonPath('kiosk.relay.channel', 2)
            ->assertJsonPath('kiosk.relay.contact_mode', 'normally_closed');

        $this->assertDatabaseHas('kiosk_pairings', ['code' => $code, 'gym_id' => 42, 'kiosk_link_id' => 7]);
    }

    #[Test]
    public function the_terminals_page_shows_the_link_a_kiosk_form_and_the_turnstile_relay_card(): void
    {
        [$gym, $owner, $link] = $this->gymWithSignInLicence();

        $html = $this->actingAs($owner)->get(route('settings.kiosk.links.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Link a kiosk', $html);
        $this->assertStringContainsString('name="kiosk_key"', $html);
        $this->assertStringContainsString(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_CHECK_IN]), $html);
        $this->assertStringContainsString('Turnstile relay', $html);
        $this->assertStringContainsString('name="relay_gateway_url"', $html);
        $this->assertStringContainsString(route('settings.kiosk.links.turnstile-relay.update'), $html);
    }

    /**
     * @return array{0: Gym, 1: User, 2: KioskLink}
     */
    private function gymWithSignInLicence(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Terminal package',
            'description' => 'Terminal package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'kiosk_pos_enabled' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 2,
                'kiosk_signout_licenses' => 1,
                'kiosk_register_licenses' => 1,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'subdomain' => 'premium-fitness',
            'kiosk_settings' => ['enabled' => true, 'check_in_methods' => ['pin', 'qr_code']],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'short_code' => KioskLink::generateUniqueShortCode(),
            'settings' => ['enabled' => true, 'check_in_methods' => ['pin', 'qr_code']],
        ]);

        return [$gym, $owner, $link];
    }
}
