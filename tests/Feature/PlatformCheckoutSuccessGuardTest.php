<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * The billing success page turns a Stripe Checkout into a plan. It may only
 * do that for a checkout the gym has paid for, and the £0.99 trial may only
 * ever run for one month.
 */
class PlatformCheckoutSuccessGuardTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro', 'trial'])->delete();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_guard',
            'secret' => 'sk_test_guard',
            'webhook_secret' => 'whsec_guard',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function an_unpaid_checkout_does_not_give_the_gym_a_plan(): void
    {
        $package = $this->paidPackage();
        [$gym, $owner] = $this->gymWithoutPlan();

        // The session id is in the checkout.stripe.com address the owner was
        // sent to, so it can be pasted into the success page without paying.
        $this->stubSession('cs_open_unpaid', $gym, $package, [
            'status' => 'open',
            'payment_status' => 'unpaid',
            'subscription' => null,
        ]);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_open_unpaid']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $gym->refresh();
        $this->assertSame('none', (string) $gym->subscription_status);
        $this->assertNull($gym->gym_package_id);
        $this->assertFalse($gym->hasCurrentPlan());
    }

    #[Test]
    public function an_unpaid_trial_checkout_does_not_start_the_trial(): void
    {
        $trial = $this->trialPackage();
        [$gym, $owner] = $this->gymWithoutPlan();

        $this->stubSession('cs_open_trial', $gym, $trial, [
            'status' => 'open',
            'payment_status' => 'unpaid',
            'subscription' => null,
        ]);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_open_trial']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $gym->refresh();
        $this->assertSame('none', (string) $gym->subscription_status);
        $this->assertNull($gym->gym_package_id);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function another_gyms_checkout_cannot_be_used(): void
    {
        $package = $this->paidPackage();
        [$gym, $owner] = $this->gymWithoutPlan();
        [$otherGym] = $this->gymWithoutPlan();

        $this->stubSession('cs_other_gym', $otherGym, $package);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_other_gym']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $this->assertSame('none', (string) $gym->fresh()->subscription_status);
        $this->assertSame('none', (string) $otherGym->fresh()->subscription_status);
        $this->assertNull($otherGym->fresh()->gym_package_id);
    }

    #[Test]
    public function an_old_checkout_whose_subscription_has_ended_does_not_bring_the_plan_back(): void
    {
        $package = $this->paidPackage();
        [$gym, $owner] = $this->gymWithoutPlan();

        $this->stubSession('cs_old_replay', $gym, $package, [
            'subscription' => $this->subscription('sub_long_gone', 'canceled'),
        ]);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_old_replay']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $gym->refresh();
        $this->assertSame('none', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);
    }

    #[Test]
    public function a_paid_checkout_gives_the_gym_its_plan(): void
    {
        $package = $this->paidPackage();
        [$gym, $owner] = $this->gymWithoutPlan();

        $this->stubSession('cs_paid', $gym, $package);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_paid']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Subscription activated successfully!');

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);
        $this->assertSame('sub_cs_paid', (string) $gym->stripe_subscription_id);
        $this->assertNotNull($gym->subscription_ends_at);

        // Without "expand" Stripe sends the subscription back as a bare id,
        // and the checks on this page have nothing to read.
        $retrieve = $this->stripe->assertCalled('GET', '/v1/checkout/sessions/cs_paid');
        $this->assertSame(['subscription', 'customer'], data_get($retrieve, 'params.expand'));
    }

    #[Test]
    public function an_old_trial_checkout_changes_nothing_when_stripe_sends_only_the_subscription_id(): void
    {
        $trial = $this->trialPackage();
        $grow = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $grow->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_customer_id' => 'cus_cs_bare_id',
            'stripe_subscription_id' => 'sub_cs_bare_id',
        ]);
        $owner = $this->owner($gym);

        // The subscription was not expanded, so the page cannot tell that it
        // has since become a paid plan.
        $this->stubSession('cs_bare_id', $gym, $trial, [
            'customer' => 'cus_cs_bare_id',
            'subscription' => 'sub_cs_bare_id',
        ]);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_cs_bare_id', $this->subscription('sub_cs_bare_id', 'active'));

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_bare_id']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_cs_bare_id');
        $gym->refresh();
        $this->assertSame((int) $grow->id, (int) $gym->gym_package_id);
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_session_id_sent_as_a_list_is_refused(): void
    {
        [$gym, $owner] = $this->gymWithoutPlan();

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => ['expand' => ['customer']]]))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'Invalid checkout session.');

        $this->assertSame([], $this->stripe->requests);
        $this->assertSame('none', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function the_trial_cannot_be_resumed_into_a_plan_that_renews_every_month(): void
    {
        $trial = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'cancelling',
            'trial_ends_at' => now()->addWeeks(2),
            'subscription_ends_at' => now()->addWeeks(2),
            'stripe_customer_id' => 'cus_trial_resume',
            'stripe_subscription_id' => 'sub_trial_resume',
        ]);
        $owner = $this->owner($gym);

        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_resume', $this->subscription('sub_trial_resume', 'active') + [
            'cancel_at_period_end' => true,
        ]);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.resume-subscription'))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_resume');
        $this->assertNotSame('active', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function an_old_checkout_for_a_plan_the_gym_has_since_left_does_not_put_that_plan_back(): void
    {
        $grow = $this->paidPackage();
        $basic = $this->paidPackage('basic_guard', 'price_basic_guard', 19);
        $gym = Gym::factory()->create([
            'gym_package_id' => $basic->id,
            'subscription_status' => 'active',
            'stripe_customer_id' => 'cus_cs_downgraded',
            'stripe_subscription_id' => 'sub_cs_downgraded',
        ]);
        $owner = $this->owner($gym);

        // The gym bought Grow here, then moved down to Basic in place: same
        // subscription, new package and price.
        $this->stubSession('cs_downgraded', $gym, $grow, [
            'subscription' => $this->subscription('sub_cs_downgraded', 'active') + [
                'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $basic->id],
                'items' => $this->items('price_basic_guard'),
            ],
        ]);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_downgraded']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $gym->refresh();
        $this->assertSame((int) $basic->id, (int) $gym->gym_package_id);
        $this->assertSame('active', (string) $gym->subscription_status);
    }

    #[Test]
    public function an_old_trial_checkout_does_not_set_the_paid_plan_it_became_to_end(): void
    {
        $trial = $this->trialPackage();
        $grow = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $grow->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_customer_id' => 'cus_cs_old_trial',
            'stripe_subscription_id' => 'sub_cs_old_trial',
        ]);
        $owner = $this->owner($gym);

        $this->stubSession('cs_old_trial', $gym, $trial, [
            'subscription' => $this->subscription('sub_cs_old_trial', 'active') + [
                'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $grow->id],
                'items' => $this->items('price_grow'),
            ],
        ]);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_cs_old_trial', $this->subscription('sub_cs_old_trial', 'active'));

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_old_trial']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_cs_old_trial');
        $gym->refresh();
        $this->assertSame((int) $grow->id, (int) $gym->gym_package_id);
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_paid_trial_checkout_still_starts_the_trial(): void
    {
        $trial = $this->trialPackage();
        [$gym, $owner] = $this->gymWithoutPlan();

        $this->stubSession('cs_trial_paid', $gym, $trial, [
            'subscription' => $this->subscription('sub_cs_trial_paid', 'active') + [
                'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $trial->id],
                'items' => $this->items('price_trial_099'),
            ],
        ]);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_cs_trial_paid', ['cancel_at_period_end' => true] + $this->subscription('sub_cs_trial_paid', 'active'));

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_trial_paid']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success');

        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_cs_trial_paid');
        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertSame((int) $trial->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function a_paid_plan_can_be_resumed_when_the_gym_still_shows_the_trial_package_here(): void
    {
        // Admin-created gyms start on the trial package here, while Stripe
        // bills them for a real plan.
        $trial = $this->trialPackage();
        $grow = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'cancelling',
            'trial_ends_at' => null,
            'subscription_ends_at' => now()->addWeeks(2),
            'stripe_customer_id' => 'cus_paid_resume',
            'stripe_subscription_id' => 'sub_paid_resume',
        ]);
        $owner = $this->owner($gym);

        $paidSubscription = $this->subscription('sub_paid_resume', 'active') + [
            'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $grow->id],
            'items' => $this->items('price_grow'),
        ];
        $this->stripe->stub('GET', '/v1/subscriptions/sub_paid_resume', ['cancel_at_period_end' => true] + $paidSubscription);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_paid_resume', $paidSubscription);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.resume-subscription'))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success');

        $update = $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_paid_resume');
        $this->assertSame('false', (string) data_get($update, 'params.cancel_at_period_end'));
        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_trial_stripe_shows_as_the_trial_cannot_be_resumed_whatever_the_package_here(): void
    {
        $trial = $this->trialPackage();
        $grow = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $grow->id,
            'subscription_status' => 'cancelling',
            'subscription_ends_at' => now()->addWeeks(2),
            'stripe_customer_id' => 'cus_trial_resume_2',
            'stripe_subscription_id' => 'sub_trial_resume_2',
        ]);
        $owner = $this->owner($gym);

        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_resume_2', $this->subscription('sub_trial_resume_2', 'active') + [
            'cancel_at_period_end' => true,
            'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $trial->id],
            'items' => $this->items('price_trial_099'),
        ]);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.resume-subscription'))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_resume_2');
    }

    /**
     * @return array<string, mixed>
     */
    private function items(string $priceId): array
    {
        return [
            'object' => 'list',
            'data' => [[
                'id' => 'si_' . $priceId,
                'object' => 'subscription_item',
                'price' => ['id' => $priceId, 'object' => 'price'],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function stubSession(string $sessionId, Gym $gym, GymPackage $package, array $overrides = []): void
    {
        $this->stripe->stub('GET', '/v1/checkout/sessions/' . $sessionId, array_merge([
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'status' => 'complete',
            'payment_status' => 'paid',
            'customer' => ['id' => 'cus_' . $sessionId, 'object' => 'customer'],
            'subscription' => $this->subscription('sub_' . $sessionId, 'active'),
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'package_id' => (string) $package->id,
                'billing_period' => 'monthly',
            ],
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function subscription(string $id, string $status): array
    {
        return [
            'id' => $id,
            'object' => 'subscription',
            'status' => $status,
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addMonthNoOverflow()->timestamp,
        ];
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithoutPlan(): array
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
        ]);

        return [$gym, $this->owner($gym)];
    }

    private function owner(Gym $gym): User
    {
        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);
    }

    private function paidPackage(string $code = 'grow', string $priceId = 'price_grow', float $price = 49): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
            'name' => ucfirst($code),
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => $price,
            'billing_period' => 'monthly',
            'stripe_price_id' => $priceId,
            'features' => [],
            'limits' => [],
        ]);
    }

    private function trialPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);
    }
}
