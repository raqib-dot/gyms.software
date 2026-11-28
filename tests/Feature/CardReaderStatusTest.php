<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\StripeTerminalReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A countertop reader's Online/Offline on the Terminals page.
 *
 * The status used to be whatever Stripe said at the last manual sync, so an
 * S700 that lost its network stayed "Online" until somebody pressed sync.
 */
class CardReaderStatusTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_reader_status']);

        $this->stripe = FakeStripeHttpClient::install();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_reader_that_went_offline_shows_offline_without_a_manual_sync(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $reader = $this->createS700($gym, 'online', now()->subHour());

        $this->stubReaderList('offline');

        $this->actingAs($owner)
            ->getJson(route('settings.kiosk.card-readers.states'))
            ->assertOk()
            ->assertJsonFragment(['id' => $reader->id, 'is_mobile' => false, 'online' => false]);

        $this->assertSame(StripeTerminalReader::STATUS_OFFLINE, $reader->refresh()->status);
    }

    #[Test]
    public function an_online_reader_stays_online_after_the_refresh(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $reader = $this->createS700($gym, 'online', now()->subHour());

        $this->stubReaderList('online');

        $this->actingAs($owner)
            ->getJson(route('settings.kiosk.card-readers.states'))
            ->assertOk()
            ->assertJsonFragment(['id' => $reader->id, 'is_mobile' => false, 'online' => true]);
    }

    #[Test]
    public function stripe_is_asked_at_most_once_per_window(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createS700($gym, 'online', now()->subHour());

        $this->stubReaderList('online');

        $this->actingAs($owner)->getJson(route('settings.kiosk.card-readers.states'))->assertOk();
        $this->actingAs($owner)->getJson(route('settings.kiosk.card-readers.states'))->assertOk();

        $this->assertCount(1, $this->stripe->requestsFor('GET', '/v1/terminal/readers'));
    }

    #[Test]
    public function an_online_nobody_has_confirmed_lately_is_not_shown_as_online(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->createS700($gym, 'online', now()->subHour());

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('Checking…')
            ->assertDontSee('>Online<', false);
    }

    private function stubReaderList(string $status): void
    {
        $this->stripe->stub('GET', '/v1/terminal/readers', [
            'object' => 'list',
            'has_more' => false,
            'url' => '/v1/terminal/readers',
            'data' => [[
                'id' => 'tmr_s700_front',
                'object' => 'terminal.reader',
                'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
                'label' => 'Front desk',
                'location' => 'tml_test_1',
                'serial_number' => 'S700-0001',
                'status' => $status,
                'last_seen_at' => now()->subMinutes(10)->getTimestampMs(),
                'livemode' => false,
            ]],
        ]);
    }

    private function createS700(Gym $gym, string $status, $syncedAt): StripeTerminalReader
    {
        $reader = new StripeTerminalReader;

        $reader->forceFill([
            'gym_id' => $gym->id,
            'stripe_reader_id' => 'tmr_s700_front',
            'stripe_location_id' => 'tml_test_1',
            'stripe_account_id' => 'acct_test_kiosk',
            'label' => 'Front desk',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
            'serial_number' => 'S700-0001',
            'status' => $status,
            'last_synced_at' => $syncedAt,
            'livemode' => false,
        ])->save();

        return $reader->refresh();
    }

    private function createStripeReadyGym(string $accountId = 'acct_test_kiosk'): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-bt-reader-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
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
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'country' => 'GB',
            'address_line_1' => '1 Test Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $accountId,
            'access_token' => 'sk_test_connected_account',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        return $gym;
    }
}
