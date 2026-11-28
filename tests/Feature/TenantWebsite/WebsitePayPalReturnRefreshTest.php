<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Refreshing the PayPal return page while the first request was still
 * taking the payment sent PayPal a second capture. PayPal refused it, and the
 * second request wrote "failed" over the checkout the first had completed, so
 * a buyer who had paid was told the checkout did not go through.
 */
class WebsitePayPalReturnRefreshTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://api-m.sandbox.paypal.com';

    private Gym $gym;

    private MembershipPlan $plan;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);

        $package = GymPackage::query()->create([
            'code' => 'paypal-refresh-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Checkout Package',
            'description' => 'Website checkout enabled package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $this->gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
                'integrations' => [
                    'paypal' => [
                        'enabled' => true,
                        'client_id' => 'paypal-client',
                        'secret' => 'paypal-secret',
                        'environment' => 'sandbox',
                    ],
                ],
            ],
        ]);

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Single Session',
            'price' => 18.00,
            'currency' => 'GBP',
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'email' => 'paypal-refresh@example.test',
            'approved_at' => now(),
        ]);
    }

    #[Test]
    public function a_refresh_whose_capture_is_refused_leaves_the_paid_checkout_completed(): void
    {
        $intent = $this->pendingIntent('ORDER_REFRESH_1');

        Http::fake([
            self::BASE.'/v1/oauth2/token' => Http::response(['access_token' => 'paypal-access-token'], 200),
            // While this request was waiting on PayPal, the first request
            // finished taking the payment and completed the checkout.
            self::BASE.'/v2/checkout/orders/ORDER_REFRESH_1/capture' => function () use ($intent) {
                $this->completeAsTheFirstRequestDid($intent, 'ORDER_REFRESH_1');

                return Http::response([
                    'name' => 'UNPROCESSABLE_ENTITY',
                    'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']],
                ], 422);
            },
            // PayPal cannot be reached for the order either.
            self::BASE.'/v2/checkout/orders/ORDER_REFRESH_1' => Http::response([], 503),
        ]);

        $this->returnFromPayPal($intent, 'ORDER_REFRESH_1')
            ->assertOk()
            ->assertSee('Checkout complete')
            ->assertDontSee('Payment not completed');

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $this->assertNull($intent->failed_at);
        $this->assertSame('ORDER_REFRESH_1', data_get($intent->metadata, 'provider_payment_id'));
        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'ORDER_REFRESH_1')->count());
    }

    #[Test]
    public function a_capture_refused_because_it_was_already_taken_records_the_payment_once(): void
    {
        $intent = $this->pendingIntent('ORDER_REFRESH_2');

        Http::fake([
            self::BASE.'/v1/oauth2/token' => Http::response(['access_token' => 'paypal-access-token'], 200),
            self::BASE.'/v2/checkout/orders/ORDER_REFRESH_2/capture' => Http::response([
                'name' => 'UNPROCESSABLE_ENTITY',
                'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']],
            ], 422),
            self::BASE.'/v2/checkout/orders/ORDER_REFRESH_2' => Http::response(
                $this->capturedOrder('ORDER_REFRESH_2', 'website_checkout:'.$intent->uuid.':'.$this->plan->id),
                200
            ),
        ]);

        $this->returnFromPayPal($intent, 'ORDER_REFRESH_2')->assertOk();

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $this->assertNotNull($intent->membership_id);
        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'ORDER_REFRESH_2')->count());
        $this->assertSame(1, Membership::query()->where('user_id', $this->member->id)->count());

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::BASE.'/v2/checkout/orders/ORDER_REFRESH_2/capture'
            && $request->header('PayPal-Request-Id') === ['website-checkout-capture-ORDER_REFRESH_2']);

        // A later visit to the same page changes nothing.
        $this->returnFromPayPal($intent, 'ORDER_REFRESH_2')->assertOk();
        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'ORDER_REFRESH_2')->count());
    }

    #[Test]
    public function a_paid_order_for_another_checkout_is_not_recorded_against_this_one(): void
    {
        $intent = $this->pendingIntent('ORDER_REFRESH_3');

        Http::fake([
            self::BASE.'/v1/oauth2/token' => Http::response(['access_token' => 'paypal-access-token'], 200),
            self::BASE.'/v2/checkout/orders/ORDER_REFRESH_3/capture' => Http::response(['name' => 'UNPROCESSABLE_ENTITY'], 422),
            self::BASE.'/v2/checkout/orders/ORDER_REFRESH_3' => Http::response(
                $this->capturedOrder('ORDER_REFRESH_3', 'website_checkout:another-checkout:'.$this->plan->id),
                200
            ),
        ]);

        $this->returnFromPayPal($intent, 'ORDER_REFRESH_3')->assertOk();

        $this->assertSame('failed', (string) $intent->fresh()->status);
        $this->assertSame(0, Payment::query()->count());
    }

    #[Test]
    public function a_return_naming_a_different_order_is_refused_without_capturing_it(): void
    {
        $intent = $this->pendingIntent('ORDER_REFRESH_4');

        Http::fake([
            self::BASE.'/v1/oauth2/token' => Http::response(['access_token' => 'paypal-access-token'], 200),
        ]);

        $this->returnFromPayPal($intent, 'SOMEONE_ELSES_ORDER')->assertOk();

        $this->assertSame('failed', (string) $intent->fresh()->status);
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/capture'));
    }

    #[Test]
    public function the_repair_completes_a_paid_checkout_left_marked_failed(): void
    {
        $intent = $this->pendingIntent('ORDER_REFRESH_5');
        $this->completeAsTheFirstRequestDid($intent, 'ORDER_REFRESH_5');
        $membershipId = (int) $intent->fresh()->membership_id;

        // What the refresh used to write over it.
        $intent->forceFill([
            'status' => 'failed',
            'failed_at' => now(),
            'completed_at' => null,
            'metadata' => ['paypal_order_id' => 'ORDER_REFRESH_5', 'failure_reason' => 'Checkout did not complete.'],
        ])->save();

        $untouched = $this->pendingIntent('ORDER_REFRESH_6');
        $untouched->forceFill(['status' => 'failed', 'failed_at' => now()])->save();

        $migration = require base_path('database/migrations/2026_09_27_181500_complete_website_checkouts_marked_failed_after_payment.php');
        $migration->up();
        $migration->up();

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $this->assertSame($membershipId, (int) $intent->membership_id);
        $this->assertNull($intent->failed_at);
        $this->assertSame('ORDER_REFRESH_5', data_get($intent->metadata, 'provider_payment_id'));
        $this->assertSame('failed', (string) $untouched->fresh()->status);
    }

    private function pendingIntent(string $orderId): BillingIntent
    {
        return BillingIntent::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
            'provider' => 'paypal',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 18.00,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'paypal',
                'paypal_order_id' => $orderId,
            ],
        ]);
    }

    private function returnFromPayPal(BillingIntent $intent, string $token): \Illuminate\Testing\TestResponse
    {
        return $this->get('https://flexfitness.gyms.software/memberships/checkout/return?'.http_build_query([
            'intent' => (string) $intent->uuid,
            'provider' => 'paypal',
            'status' => 'success',
            'token' => $token,
        ]));
    }

    /**
     * What a completed first request left behind: a membership, a payment
     * and the checkout marked completed.
     */
    private function completeAsTheFirstRequestDid(BillingIntent $intent, string $orderId): void
    {
        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
        ]);

        Payment::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'paypal',
            'provider_payment_id' => $orderId,
            'amount' => 18.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
            'metadata' => [
                'source' => 'public_website_checkout',
                'intent_uuid' => (string) $intent->uuid,
                'membership_plan_id' => (int) $this->plan->id,
            ],
        ]);

        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $metadata['payment_provider'] = 'paypal';
        $metadata['provider_payment_id'] = $orderId;
        $metadata['completed_via'] = 'hosted_checkout';

        BillingIntent::query()->whereKey($intent->id)->update([
            'membership_id' => $membership->id,
            'status' => 'completed',
            'completed_at' => now(),
            'metadata' => json_encode($metadata),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function capturedOrder(string $orderId, string $customId): array
    {
        return [
            'id' => $orderId,
            'status' => 'COMPLETED',
            'payer' => ['payer_id' => 'PAYER_REFRESH'],
            'purchase_units' => [[
                'custom_id' => $customId,
                'amount' => ['currency_code' => 'GBP', 'value' => '18.00'],
                'payments' => ['captures' => [[
                    'id' => 'CAPTURE_'.$orderId,
                    'status' => 'COMPLETED',
                    'amount' => ['currency_code' => 'GBP', 'value' => '18.00'],
                ]]],
            ]],
        ];
    }
}
