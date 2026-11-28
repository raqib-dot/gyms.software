<?php

namespace Tests\Feature\MemberPortal;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Member portal billing actions that used to charge a member twice, or
 * charge a member on a freeze, and the card save that never reached the
 * member's Stripe subscription.
 */
class MemberBillingDoubleChargeGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://flexfitness.gyms.software';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);

        // Nothing here may reach Stripe: an unstubbed call fails the test.
        FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_a_member_billed_by_a_stripe_subscription_cannot_switch_to_direct_debit_on_top(): void
    {
        [$member, $membership] = $this->scenario([
            'payment_method' => 'card',
            'next_billing_date' => now()->addWeeks(2)->toDateString(),
        ]);

        // A recurring plan bought on the website: Stripe bills the card, and
        // no card was saved on the profile.
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_website_1',
            'provider_subscription_id' => 'sub_website_1',
            'subscription_status' => 'active',
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new RefusingGoCardlessClientFactory);

        $payload = $this->billingProps($member);
        $this->assertNull($payload['payment_method']['cta']);
        $this->assertTrue($payload['payment_method']['autopay']['on']);
        $this->assertSame(__('member_portal.billing.card_subscription_copy'), $payload['payment_method']['setup_copy']);
        $this->assertNull($payload['membership']['manage']);
        $this->assertTrue($payload['renewal']['has_payment_method']);
        $this->assertNull($payload['renewal']['add_method']['direct_debit']);

        // The switch page itself sends them back with the reason.
        $this->actingAs($member)
            ->get(self::HOST.'/member/billing/setup')
            ->assertRedirect(self::HOST.'/member/billing')
            ->assertSessionHasErrors(['billing' => __('member_portal.billing.switch_card_subscription')]);

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/setup')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHasErrors(['billing' => __('member_portal.billing.switch_card_subscription')]);

        $this->assertDatabaseCount('billing_intents', 0);
        $this->assertSame('card', $membership->fresh()->payment_method);
    }

    public function test_a_paused_member_is_not_called_overdue_and_cannot_start_a_switch(): void
    {
        [$member, $membership] = $this->scenario([
            'status' => Membership::STATUS_PAUSED,
            'payment_method' => 'direct_debit',
            // Left where it was when the freeze started, and now passed.
            'next_billing_date' => now()->subDays(5)->toDateString(),
            'paused_at' => now()->subDays(20),
            'pause_resume_date' => now()->addDays(10)->toDateString(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_PAUSED_1',
            'provider_subscription_id' => 'SB_PAUSED_1',
            'mandate_status' => 'active',
            'subscription_status' => 'cancelled',
            'next_billing_date' => null,
            'action_required' => false,
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new RefusingGoCardlessClientFactory);

        $payload = $this->billingProps($member);
        $this->assertNull($payload['payment_method']['cta']);
        $this->assertSame(__('member_portal.billing.paused_copy'), $payload['payment_method']['setup_copy']);
        $this->assertNull($payload['payment_method']['alert']);
        $this->assertNotSame(__('member_portal.billing.status_action_needed'), collect($payload['stats'])->firstWhere('key', 'status')['value']);
        $this->assertNotSame(__('member_portal.billing.overdue'), collect($payload['stats'])->firstWhere('key', 'next')['sub']);

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/setup')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHasErrors(['billing' => __('website.notices.membership_paused')]);

        $this->assertDatabaseCount('billing_intents', 0);
        $fresh = $membership->fresh();
        $this->assertSame(Membership::STATUS_PAUSED, $fresh->status);
        $this->assertNotNull($fresh->paused_at);
    }

    public function test_pay_now_is_not_offered_or_taken_while_the_retry_is_already_with_the_bank(): void
    {
        [$member, $membership] = $this->pastDueScenario();

        // The nightly retry replaced the failed payment with a new Direct
        // Debit for the same period, and GoCardless has it.
        $failed = $this->recurringPayment($membership, 'failed', 'PM_FIRST_TRY');
        $failed->forceFill(['status' => 'cancelled', 'metadata' => ['superseded_by_payment_id' => 0]])->save();
        $retry = $this->recurringPayment($membership, 'pending', 'PM_RETRY_1');

        $stripe = $this->stripeAvailable();
        $stripe->shouldNotReceive('createPayNowSession');

        $payload = $this->billingProps($member);
        $this->assertNull($payload['past_due']['pay_now']);
        $this->assertSame(
            __('member_portal.billing.past_due_retry_on_its_way', ['amount' => '£49.99']),
            $payload['past_due']['copy']
        );

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/pay-outstanding')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHasErrors(['billing' => __('member_portal.billing.pay_now_on_its_way')]);

        $this->assertSame('pending', $retry->fresh()->status);
    }

    public function test_pay_now_still_settles_a_failed_payment(): void
    {
        [$member, $membership] = $this->pastDueScenario();
        $this->recurringPayment($membership, 'failed', 'PM_FAILED_1');

        $stripe = $this->stripeAvailable();
        $stripe->shouldReceive('createPayNowSession')
            ->once()
            ->withArgs(fn (Membership $for, float $amount): bool => (int) $for->id === (int) $membership->id && abs($amount - 49.99) < 0.001)
            ->andReturn(['url' => 'https://checkout.stripe.com/c/pay/cs_test_paynow', 'session_id' => 'cs_test_paynow']);

        $payload = $this->billingProps($member);
        $this->assertNotNull($payload['past_due']['pay_now']);

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/pay-outstanding')
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_paynow');
    }

    public function test_a_card_saved_in_the_portal_becomes_the_card_the_stripe_subscription_charges(): void
    {
        [$member, $membership] = $this->scenario(['payment_method' => 'card']);
        $stripe = $this->connectStripe($membership->gym);

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_portal_1',
            'provider_subscription_id' => 'sub_portal_1',
            'subscription_status' => 'past_due',
            'metadata' => [StripeMemberBillingService::PROFILE_ACCOUNT_KEY => 'acct_portal_gym'],
        ]);

        $this->stubCardSetupSession($stripe, $member, 'cs_setup_portal_1', 'cus_portal_1', 'pm_new_card');
        $stripe->stub('POST', '/v1/subscriptions/sub_portal_1', ['id' => 'sub_portal_1', 'object' => 'subscription', 'default_payment_method' => 'pm_new_card']);
        $stripe->stub('POST', '/v1/customers/cus_portal_1', ['id' => 'cus_portal_1', 'object' => 'customer']);

        $this->actingAs($member)
            ->get(self::HOST.'/member/billing/card/return?setup=1&session_id=cs_setup_portal_1')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHas('billing_status', 'card_saved');

        $subscriptionUpdate = $stripe->assertCalled('POST', '/v1/subscriptions/sub_portal_1');
        $this->assertSame('pm_new_card', $subscriptionUpdate['params']['default_payment_method'] ?? null);
        $this->assertSame('acct_portal_gym', $stripe->accountHeaderFor('POST', '/v1/subscriptions/sub_portal_1'));

        $customerUpdate = $stripe->assertCalled('POST', '/v1/customers/cus_portal_1');
        $this->assertSame('pm_new_card', data_get($customerUpdate['params'], 'invoice_settings.default_payment_method'));

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $member->id, 'stripe');
        $this->assertSame('pm_new_card', data_get($profile->metadata, 'payment_method_id'));
    }

    public function test_a_card_saved_without_a_stripe_subscription_changes_nothing_at_stripe_beyond_the_save(): void
    {
        [$member, $membership] = $this->scenario(['payment_method' => 'card']);
        $stripe = $this->connectStripe($membership->gym);

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_portal_2',
            'metadata' => [StripeMemberBillingService::PROFILE_ACCOUNT_KEY => 'acct_portal_gym'],
        ]);

        $this->stubCardSetupSession($stripe, $member, 'cs_setup_portal_2', 'cus_portal_2', 'pm_other_card');

        $this->actingAs($member)
            ->get(self::HOST.'/member/billing/card/return?setup=1&session_id=cs_setup_portal_2')
            ->assertSessionHas('billing_status', 'card_saved');

        $this->assertSame(['GET /v1/checkout/sessions/cs_setup_portal_2'], array_map(
            static fn (array $request): string => $request['method'].' '.$request['path'],
            $stripe->requests,
        ));
    }

    /**
     * @param array<string, mixed> $membershipOverrides
     * @return array{0: User, 1: Membership}
     */
    private function scenario(array $membershipOverrides = []): array
    {
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
            'price' => 49.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'next_billing_date' => now()->addMonth()->toDateString(),
        ], $membershipOverrides));

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        return [$member, $membership];
    }

    /**
     * @return array{0: User, 1: Membership}
     */
    private function pastDueScenario(): array
    {
        [$member, $membership] = $this->scenario([
            'payment_method' => 'direct_debit',
            'start_date' => now()->subMonths(2)->toDateString(),
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(3),
            'last_payment_failure_reason' => 'Insufficient funds',
        ])->save();

        return [$member, $membership->fresh()];
    }

    private function recurringPayment(Membership $membership, string $status, string $providerPaymentId): Payment
    {
        return Payment::factory()->forMembership($membership)->create([
            'status' => $status,
            'provider_payment_id' => $providerPaymentId,
            'amount' => 49.99,
            'currency' => 'GBP',
            'is_recurring' => true,
            'scheduled_date' => now()->subDays(3)->toDateString(),
            'billing_period_start' => now()->subDays(3)->startOfDay(),
            'billing_period_end' => now()->subDays(3)->addMonth()->subDay()->startOfDay(),
        ]);
    }

    private function stripeAvailable(): \Mockery\MockInterface
    {
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('isAvailableForGym')->andReturn(true);
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        return $stripe;
    }

    private function connectStripe(Gym $gym): FakeStripeHttpClient
    {
        config()->set('services.stripe.secret', 'sk_test_member_portal');

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_portal_gym',
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => ['connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM],
        ]);

        return FakeStripeHttpClient::install();
    }

    private function stubCardSetupSession(FakeStripeHttpClient $stripe, User $member, string $sessionId, string $customerId, string $paymentMethodId): void
    {
        $stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => 'setup',
            'customer' => $customerId,
            'metadata' => [
                'gym_id' => (string) $member->gym_id,
                'member_id' => (string) $member->id,
                'source' => 'member_portal_card_setup',
            ],
            'setup_intent' => [
                'id' => 'seti_'.$sessionId,
                'object' => 'setup_intent',
                'status' => 'succeeded',
                'customer' => $customerId,
                'payment_method' => [
                    'id' => $paymentMethodId,
                    'object' => 'payment_method',
                    'card' => ['brand' => 'visa', 'last4' => '4242'],
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function billingProps(User $member): array
    {
        $response = $this->actingAs($member)->get(self::HOST.'/member/billing');
        $response->assertOk();

        $pattern = '/<script[^>]*\bid="member-billing-props"[^>]*>(.*?)<\/script>/s';
        $this->assertMatchesRegularExpression($pattern, $response->getContent());
        preg_match($pattern, $response->getContent(), $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}

/**
 * Fails the test if anything tries to start a GoCardless checkout.
 */
class RefusingGoCardlessClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        throw new \LogicException('No GoCardless checkout should be started here.');
    }
}
