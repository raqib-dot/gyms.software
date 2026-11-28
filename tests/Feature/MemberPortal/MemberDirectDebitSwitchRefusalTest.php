<?php

namespace Tests\Feature\MemberPortal;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Setting up Direct Debit from the portal marks the membership active and
 * starts a subscription, and takes nothing when the next payment is not due
 * yet. A membership that was never paid for, or that the gym has cancelled,
 * must not be started that way.
 */
class MemberDirectDebitSwitchRefusalTest extends TestCase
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

    public function test_a_membership_waiting_to_be_paid_at_reception_cannot_be_started_by_setting_up_direct_debit(): void
    {
        // Joined on the website choosing "Pay at the gym counter".
        [$member, $membership] = $this->scenario([
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'end_date' => now()->addMonth()->toDateString(),
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        $factory = new RecordingSwitchGoCardlessClientFactory;
        $this->app->instance(GoCardlessClientFactory::class, $factory);

        $payload = $this->billingProps($member);
        $this->assertNull($payload['payment_method']['cta']);
        $this->assertSame(__('member_portal.billing.switch_not_paid'), $payload['payment_method']['setup_copy']);

        $this->actingAs($member)
            ->get(self::HOST.'/member/billing/setup')
            ->assertRedirect(self::HOST.'/member/billing')
            ->assertSessionHasErrors(['billing' => __('member_portal.billing.switch_not_paid')]);

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/setup')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHasErrors(['billing' => __('member_portal.billing.switch_not_paid')]);

        $this->assertDatabaseCount('billing_intents', 0);
        $this->assertSame(0, $factory->billingRequests);
        $this->assertSame(Membership::STATUS_AWAITING_RECEPTION_PAYMENT, $membership->fresh()->status);
    }

    public function test_a_membership_staff_cancelled_cannot_be_started_again_by_setting_up_direct_debit(): void
    {
        [$member, $membership] = $this->scenario([
            'status' => Membership::STATUS_CANCELLED,
            'payment_method' => 'cash',
            'cancelled_at' => now()->subDay(),
            // Cancelling leaves the due date where it was.
            'next_billing_date' => now()->addWeeks(2)->toDateString(),
        ]);

        $factory = new RecordingSwitchGoCardlessClientFactory;
        $this->app->instance(GoCardlessClientFactory::class, $factory);

        $payload = $this->billingProps($member);
        $this->assertNull($payload['payment_method']['cta']);

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/setup')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHasErrors(['billing' => __('member_portal.billing.renewal_cancelled')]);

        $this->assertDatabaseCount('billing_intents', 0);
        $this->assertSame(0, $factory->billingRequests);
        $this->assertSame(Membership::STATUS_CANCELLED, $membership->fresh()->status);
    }

    public function test_a_membership_cancelled_at_the_end_of_its_period_cannot_be_put_on_direct_debit(): void
    {
        [$member, $membership] = $this->cancelledAtPeriodEndScenario();
        $endsOn = $membership->end_date->translatedFormat('j M Y');

        $factory = new RecordingSwitchGoCardlessClientFactory;
        $this->app->instance(GoCardlessClientFactory::class, $factory);

        $payload = $this->billingProps($member);
        $this->assertNull($payload['payment_method']['cta']);
        $this->assertNull($payload['membership']['manage']);
        $this->assertNull($payload['renewal']['add_method']['direct_debit']);

        $notice = __('member_portal.billing.renewal_cancelled_ends', ['date' => $endsOn]);

        $this->actingAs($member)
            ->get(self::HOST.'/member/billing/setup')
            ->assertRedirect(self::HOST.'/member/billing')
            ->assertSessionHasErrors(['billing' => $notice]);

        $this->actingAs($member)
            ->post(self::HOST.'/member/billing/setup')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHasErrors(['billing' => $notice]);

        $this->assertDatabaseCount('billing_intents', 0);
        $this->assertSame(0, $factory->billingRequests);
        $this->assertFalse((bool) $membership->fresh()->auto_renew);
    }

    public function test_a_switch_already_open_when_the_gym_cancels_starts_no_subscription(): void
    {
        [$member, $membership] = $this->scenario([
            'payment_method' => 'cash',
            'auto_renew' => false,
            'end_date' => now()->addWeeks(3)->toDateString(),
            'next_billing_date' => null,
        ]);

        // The member opened the GoCardless page, and before they finished it
        // staff cancelled the membership at the end of the period.
        $intent = BillingIntent::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'mandate_only',
            'status' => 'pending',
            'amount' => 0,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_OPEN_SWITCH_1',
            'provider_flow_id' => 'BRF_OPEN_SWITCH_1',
            'metadata' => ['surface' => 'member_portal', 'purpose' => 'switch_to_direct_debit'],
        ]);

        $membership->forceFill([
            'cancellation_requested_at' => now(),
            'cancelled_at' => $membership->end_date,
        ])->save();

        $factory = new RecordingSwitchGoCardlessClientFactory;

        $result = (new GoCardlessBillingService($factory))->completeBillingIntent($intent->fresh(), [
            'provider_customer_id' => 'CU_OPEN_SWITCH_1',
            'provider_mandate_id' => 'MD_OPEN_SWITCH_1',
            'mandate_status' => 'pending_submission',
        ]);

        $this->assertSame([], $factory->subscriptionPayloads);
        $this->assertSame('failed', $result->status);

        $fresh = $membership->fresh();
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('cash', $fresh->payment_method);
        $this->assertNull($fresh->gocardless_subscription_id);
        $this->assertNull($fresh->renewed_at);
        $this->assertTrue($fresh->hasScheduledCancellation());
    }

    public function test_the_switch_stays_open_to_the_memberships_it_is_meant_for(): void
    {
        $block = static fn (array $attributes): ?string => (new Membership)->forceFill($attributes)->directDebitSwitchBlock();

        $this->assertNull($block(['status' => Membership::STATUS_ACTIVE, 'payment_method' => 'cash']));
        // Sold as Direct Debit by staff and waiting for this mandate.
        $this->assertNull($block(['status' => Membership::STATUS_PENDING, 'payment_method' => 'direct_debit']));
        // Lapsed after an old cancellation: the member pays for a new period.
        $this->assertNull($block([
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'cash',
            'cancellation_requested_at' => now()->subMonths(2),
            'cancelled_at' => now()->subMonth(),
        ]));

        $this->assertSame('unpaid', $block(['status' => Membership::STATUS_PENDING, 'payment_method' => 'card']));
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

        return [$member, $membership->fresh()];
    }

    /**
     * A cash member staff cancelled "at the end of the period": still active,
     * paid up to the end date, and not renewing.
     *
     * @return array{0: User, 1: Membership}
     */
    private function cancelledAtPeriodEndScenario(): array
    {
        $endsOn = now()->addWeeks(3)->startOfDay();

        return $this->scenario([
            'payment_method' => 'cash',
            'auto_renew' => false,
            'end_date' => $endsOn->toDateString(),
            'next_billing_date' => null,
            'cancellation_requested_at' => now()->subDay(),
            'cancelled_at' => $endsOn,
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
 * GoCardless as the switch sees it, counting what was asked of it.
 */
class RecordingSwitchGoCardlessClientFactory extends GoCardlessClientFactory
{
    public int $billingRequests = 0;

    /** @var array<int, array<string, mixed>> */
    public array $subscriptionPayloads = [];

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class($this) {
            public function __construct(private readonly RecordingSwitchGoCardlessClientFactory $factory) {}

            public function billingRequests(): object
            {
                return new class($this->factory) {
                    public function __construct(private readonly RecordingSwitchGoCardlessClientFactory $factory) {}

                    public function create(array $payload): object
                    {
                        $this->factory->billingRequests++;

                        return (object) ['id' => 'BRQ_SWITCH_'.$this->factory->billingRequests];
                    }
                };
            }

            public function billingRequestFlows(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'BRF_SWITCH_1',
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/switch-1',
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }

            public function mandates(): object
            {
                return new class {
                    public function get(string $mandateId): object
                    {
                        return (object) [
                            'id' => $mandateId,
                            'status' => 'pending_submission',
                            'next_possible_charge_date' => now()->addDays(5)->toDateString(),
                        ];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class($this->factory) {
                    public function __construct(private readonly RecordingSwitchGoCardlessClientFactory $factory) {}

                    public function create(array $payload): object
                    {
                        $this->factory->subscriptionPayloads[] = $payload['params'] ?? [];

                        return (object) [
                            'id' => 'SB_SWITCH_'.count($this->factory->subscriptionPayloads),
                            'status' => 'active',
                        ];
                    }
                };
            }
        };
    }
}
