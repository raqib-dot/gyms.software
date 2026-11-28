<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\Setting;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Buying an add-on sends Stripe an idempotency key so a retry after a lost
 * reply cannot add it twice. When Stripe clearly said no (a declined card),
 * the next try must use a new key: reusing it made Stripe replay the same
 * decline for 24 hours, so the owner could not buy the add-on even after
 * fixing their card.
 */
class PackageAddonRetryAfterStripeRefusalTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();

        $this->stripe = FakeStripeHttpClient::install()
            // The pending-attempt lookup finds no add-on item on the subscription.
            ->stub('GET', '/v1/subscriptions/sub_addon_retry', [
                'id' => 'sub_addon_retry',
                'object' => 'subscription',
                'status' => 'active',
                'items' => ['object' => 'list', 'data' => []],
            ]);

        foreach ([
            PackageAddonConfigService::EXTRA_KIOSK => 'price_extra_kiosk',
            PackageAddonConfigService::POS => 'price_pos',
        ] as $key => $priceId) {
            PackageAddon::query()->where('key', $key)->update(['stripe_price_id' => $priceId]);
            Setting::set("services.package_addons.{$key}.stripe_price_id", $priceId);
        }
        app(PackageAddonConfigService::class)->flush();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_addon_retry',
            'secret' => 'sk_test_addon_retry',
            'webhook_secret' => 'whsec_addon_retry',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_declined_card_does_not_block_the_next_try(): void
    {
        $gym = $this->payingGym();

        $this->stripe->stubSequence('POST', '/v1/subscription_items', [
            [['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.']], 402],
            [['id' => 'si_pos_retry', 'object' => 'subscription_item', 'quantity' => 1]],
        ]);

        $service = app(PackageAddonBillingService::class);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('The declined card should have stopped the first try.');
        } catch (\Stripe\Exception\CardException) {
            // Expected.
        }

        $addon = $this->addonRow($gym, PackageAddonConfigService::POS);
        $this->assertSame('inactive', (string) $addon->status);
        $this->assertNull(data_get($addon->metadata, 'activation_attempt_token'));

        $service->enable($gym, PackageAddonConfigService::POS);

        $addon = $this->addonRow($gym, PackageAddonConfigService::POS);
        $this->assertSame('active', (string) $addon->status);
        $this->assertSame('si_pos_retry', (string) $addon->stripe_subscription_item_id);

        $keys = $this->idempotencyKeys();
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1], 'The retry must not replay the declined attempt.');
    }

    #[Test]
    public function a_stripe_server_error_gets_a_new_key_for_the_retry(): void
    {
        $gym = $this->payingGym();

        // Stripe replays a stored 500 to every request with the same key for
        // 24 hours, so reusing the key would fail every retry the same way.
        $this->stripe->stubSequence('POST', '/v1/subscription_items', [
            [['error' => ['type' => 'api_error', 'message' => 'Stripe had a problem.']], 500],
            [['id' => 'si_pos_retry', 'object' => 'subscription_item', 'quantity' => 1]],
        ]);

        $service = app(PackageAddonBillingService::class);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('The Stripe error should have stopped the first try.');
        } catch (\Stripe\Exception\ApiErrorException) {
            // Expected.
        }

        // The outcome is unknown, so the next try still looks for the item first.
        $this->assertNotNull(data_get($this->addonRow($gym, PackageAddonConfigService::POS)->metadata, 'activation_attempt_token'));

        $service->enable($gym, PackageAddonConfigService::POS);

        $keys = $this->idempotencyKeys();
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1], 'The retry must not get the stored 500 back.');

        $addon = $this->addonRow($gym, PackageAddonConfigService::POS);
        $this->assertSame('active', (string) $addon->status);
        $this->assertSame('si_pos_retry', (string) $addon->stripe_subscription_item_id);
        $this->assertNull(data_get($addon->metadata, 'activation_attempt_token'));
    }

    #[Test]
    public function an_item_stripe_added_despite_a_server_error_is_not_added_again(): void
    {
        $gym = $this->payingGym();

        $this->stripe
            ->stubSequence('POST', '/v1/subscription_items', [
                [['error' => ['type' => 'api_error', 'message' => 'Stripe had a problem.']], 500],
            ])
            ->stubSequence('GET', '/v1/subscriptions/sub_addon_retry', [
                // Right after the error the item is not on the subscription yet.
                [$this->subscriptionWithItems([])],
                // By the retry it is: Stripe did add it.
                [$this->subscriptionWithItems([$this->posItem('si_pos_added')])],
            ])
            ->stub('POST', '/v1/subscription_items/si_pos_added', $this->posItem('si_pos_added'));

        $service = app(PackageAddonBillingService::class);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('The Stripe error should have stopped the first try.');
        } catch (\Stripe\Exception\ApiErrorException) {
            // Expected.
        }

        $service->enable($gym, PackageAddonConfigService::POS);

        // One create only: the retry found the item and updated it.
        $this->assertCount(1, $this->idempotencyKeys());
        $this->stripe->assertCalled('POST', '/v1/subscription_items/si_pos_added');

        $addon = $this->addonRow($gym, PackageAddonConfigService::POS);
        $this->assertSame('active', (string) $addon->status);
        $this->assertSame('si_pos_added', (string) $addon->stripe_subscription_item_id);
    }

    #[Test]
    public function a_lost_reply_keeps_the_same_key_so_nothing_is_added_twice(): void
    {
        $gym = $this->payingGym();

        // No answer at all: only the same key can get the real result back.
        $this->stripe = $this->installFlakyStripe('POST', '/v1/subscription_items');
        $this->stripe
            ->stub('GET', '/v1/subscriptions/sub_addon_retry', $this->subscriptionWithItems([]))
            ->stub('POST', '/v1/subscription_items', ['id' => 'si_pos_retry', 'object' => 'subscription_item', 'quantity' => 1]);

        $service = app(PackageAddonBillingService::class);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('The lost reply should have stopped the first try.');
        } catch (\Stripe\Exception\ApiConnectionException) {
            // Expected.
        }

        $service->enable($gym, PackageAddonConfigService::POS);

        $keys = $this->idempotencyKeys();
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame('active', (string) $this->addonRow($gym, PackageAddonConfigService::POS)->status);
    }

    #[Test]
    public function a_retry_that_cannot_look_for_the_item_first_adds_nothing(): void
    {
        $gym = $this->payingGym();

        $this->stripe = $this->installFlakyStripe('POST', '/v1/subscription_items');
        $this->stripe->stubSequence('GET', '/v1/subscriptions/sub_addon_retry', [
            [$this->subscriptionWithItems([])],
            [['error' => ['type' => 'api_error', 'message' => 'Stripe had a problem.']], 500],
        ]);

        $service = app(PackageAddonBillingService::class);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('The lost reply should have stopped the first try.');
        } catch (\Stripe\Exception\ApiConnectionException) {
            // Expected.
        }

        $token = data_get($this->addonRow($gym, PackageAddonConfigService::POS)->metadata, 'activation_attempt_token');
        $this->assertNotNull($token);

        try {
            $service->enable($gym, PackageAddonConfigService::POS);
            $this->fail('The retry should stop when Stripe cannot say whether the item exists.');
        } catch (\Stripe\Exception\ApiErrorException) {
            // Expected.
        }

        // The first try may have added the item, so nothing is created blind.
        $this->assertCount(1, $this->idempotencyKeys());
        $addon = $this->addonRow($gym, PackageAddonConfigService::POS);
        $this->assertSame('inactive', (string) $addon->status);
        $this->assertSame($token, data_get($addon->metadata, 'activation_attempt_token'));
    }

    #[Test]
    public function a_retry_with_another_quantity_uses_its_own_key(): void
    {
        $gym = $this->payingGym();

        $this->stripe->stubSequence('POST', '/v1/subscription_items', [
            [['error' => ['type' => 'api_error', 'message' => 'Stripe had a problem.']], 500],
            [['id' => 'si_kiosk_retry', 'object' => 'subscription_item', 'quantity' => 3]],
        ]);

        $service = app(PackageAddonBillingService::class);

        try {
            $service->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);
            $this->fail('The Stripe error should have stopped the first try.');
        } catch (\Stripe\Exception\ApiErrorException) {
            // Expected.
        }

        $service->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 3);

        $keys = $this->idempotencyKeys();
        $this->assertCount(2, $keys);
        // Stripe rejects a key sent again with other parameters, so the new
        // quantity gets its own key instead of an idempotency error.
        $this->assertNotSame($keys[0], $keys[1]);

        $addon = $this->addonRow($gym, PackageAddonConfigService::EXTRA_KIOSK);
        $this->assertSame('active', (string) $addon->status);
        $this->assertSame(3, (int) $addon->quantity);
    }

    /**
     * A Stripe client whose first METHOD path request gets no answer at all,
     * as when the connection drops.
     */
    private function installFlakyStripe(string $method, string $path): FakeStripeHttpClient
    {
        $client = new class($method, $path) extends FakeStripeHttpClient
        {
            private bool $dropped = false;

            public function __construct(private readonly string $dropMethod, private readonly string $dropPath) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $path = (string) (parse_url((string) $absUrl, PHP_URL_PATH) ?: '');
                if (! $this->dropped && strtoupper((string) $method) === $this->dropMethod && $path === $this->dropPath) {
                    $this->dropped = true;
                    $this->requests[] = [
                        'method' => strtoupper((string) $method),
                        'path' => $path,
                        'url' => (string) $absUrl,
                        'params' => is_array($params) ? $params : [],
                        'headers' => is_array($headers) ? array_values($headers) : [],
                    ];

                    throw \Stripe\Exception\ApiConnectionException::factory('Could not connect to Stripe.');
                }

                return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
            }
        };

        \Stripe\ApiRequestor::setHttpClient($client);

        return $client;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function subscriptionWithItems(array $items): array
    {
        return [
            'id' => 'sub_addon_retry',
            'object' => 'subscription',
            'status' => 'active',
            'items' => ['object' => 'list', 'data' => $items],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function posItem(string $id): array
    {
        return [
            'id' => $id,
            'object' => 'subscription_item',
            'quantity' => 1,
            'price' => ['id' => 'price_pos', 'object' => 'price'],
            'metadata' => ['addon' => PackageAddonConfigService::POS],
        ];
    }

    private function payingGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'addon-retry-basic',
            'name' => 'Basic',
            'description' => 'Package for add-on retry tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_package',
            'features' => ['kiosk' => true],
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'USD',
            'stripe_customer_id' => 'cus_addon_retry',
            'stripe_subscription_id' => 'sub_addon_retry',
        ]);
    }

    private function addonRow(Gym $gym, string $key): GymPackageAddon
    {
        return GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', $key)
            ->firstOrFail();
    }

    /**
     * @return array<int, string>
     */
    private function idempotencyKeys(): array
    {
        return array_map(function (array $request): string {
            foreach ($request['headers'] as $header) {
                if (stripos($header, 'Idempotency-Key:') === 0) {
                    return trim(substr($header, strlen('Idempotency-Key:')));
                }
            }

            $this->fail('The add-on request was sent without an idempotency key.');
        }, $this->stripe->requestsFor('POST', '/v1/subscription_items'));
    }
}
