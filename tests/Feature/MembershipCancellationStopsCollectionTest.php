<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\GoCardlessBillingService;
use App\Services\StripeMemberBillingService;
use GoCardlessPro\Core\Exception\InvalidApiUsageException;
use GoCardlessPro\Core\Exception\InvalidStateException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Stripe\Exception\InvalidRequestException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staff cancelling a membership only changed our own records. The member's
 * Direct Debit kept collecting, and a rolling membership cancelled "at the
 * end of the period" had no end date, so it stayed active and let the member
 * in for ever.
 */
class MembershipCancellationStopsCollectionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cancelling_now_stops_the_members_direct_debit(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->directDebitFor($gym, $member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing($this->stopsTheSubscription());
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $membership->fresh()->status);
    }

    #[Test]
    public function cancelling_at_period_end_stops_collection_and_ends_access_after_the_paid_period(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->directDebitFor($gym, $member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing($this->stopsTheSubscription());
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away'])
            ->assertSessionHas('success');

        $membership->refresh();
        $this->assertSame('active', $membership->status);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertNull($membership->next_billing_date);
        $this->assertSame(now()->addDays(9)->toDateString(), $membership->end_date->toDateString());

        // Still inside the paid period: in.
        $this->assertTrue($this->validate($member)['allowed']);

        // The day after the last paid day: out, and not told they owe money.
        $this->travel(11)->days();
        $result = $this->validate($member->fresh());
        $this->assertFalse($result['allowed']);
        $this->assertSame('membership_expired', $result['reason']);
    }

    #[Test]
    public function a_direct_debit_still_paying_for_another_membership_is_left_running(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->directDebitFor($gym, $member);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'next_billing_date' => now()->addDays(20)->toDateString(),
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Downgrading', 'immediate' => true])
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $membership->fresh()->status);
    }

    #[Test]
    public function a_deleted_membership_does_not_keep_the_direct_debit_running(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->directDebitFor($gym, $member);

        // Deleting a membership leaves its status and auto-renew as they
        // were, so the deleted row still looks like one that renews.
        $deleted = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'next_billing_date' => now()->addDays(20)->toDateString(),
        ]);
        $deleted->delete();
        $this->assertSoftDeleted($deleted);
        $this->assertSame(Membership::STATUS_ACTIVE, Membership::withTrashed()->withoutGlobalScope('gym')->find($deleted->id)->status);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing($this->stopsTheSubscription());
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $membership->fresh()->status);
        $this->assertSame('cancelled', MemberBillingProfile::query()->where('provider_subscription_id', 'SB_CANCEL_1')->value('subscription_status'));
    }

    #[Test]
    public function a_cancel_is_refused_when_the_direct_debit_cannot_be_stopped(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->directDebitFor($gym, $member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->twice()->andThrow(new \RuntimeException('GoCardless timed out'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        foreach ([true, false] as $immediate) {
            $this->actingAs($owner)
                ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => $immediate])
                ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'has not been cancelled'));

            // Still a paying member, not one who left while the Direct Debit
            // carried on.
            $membership->refresh();
            $this->assertSame('active', $membership->status);
            $this->assertTrue((bool) $membership->auto_renew);
            $this->assertNull($membership->cancelled_at);
            $this->assertNull($membership->cancellation_requested_at);
        }

        $this->assertSame('active', MemberBillingProfile::query()->where('provider_subscription_id', 'SB_CANCEL_1')->value('subscription_status'));
    }

    #[Test]
    public function a_direct_debit_gocardless_had_already_stopped_does_not_block_the_cancel(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->connect($gym, 'gocardless');
        $this->directDebitFor($gym, $member);

        // The gym cancelled it in their own GoCardless account and the
        // webhook never reached us: GoCardless refuses a second cancel.
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow($this->goCardlessError(InvalidStateException::class, 422, 'invalid_state', 'cancellation_failed'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $membership->fresh()->status);
        $this->assertSame('cancelled', MemberBillingProfile::query()->where('provider_subscription_id', 'SB_CANCEL_1')->value('subscription_status'));
    }

    #[Test]
    public function a_cancel_refused_while_gocardless_is_briefly_unreachable_asks_staff_to_try_again(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->connect($gym, 'gocardless');
        $this->directDebitFor($gym, $member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andThrow(new \RuntimeException('GoCardless timed out'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'has not been cancelled')
                && str_contains($message, 'Try again in a few minutes'));

        $this->assertSame('active', $membership->fresh()->status);
    }

    #[Test]
    public function a_cancel_refused_for_good_tells_staff_what_to_do_instead_of_trying_again(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->directDebitFor($gym, $member);

        // GoCardless is not connected any more: trying again cannot work.
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andThrow(new \RuntimeException('GoCardless is not connected for this gym.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'GoCardless is not connected')
                && str_contains($message, 'support team')
                && ! str_contains($message, 'Try again in a few minutes'));

        // Connected, but the subscription was set up in another GoCardless
        // account.
        $this->connect($gym, 'gocardless');
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow($this->goCardlessError(InvalidApiUsageException::class, 404, 'invalid_api_usage', 'resource_not_found'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'different GoCardless account')
                && str_contains($message, 'support team'));

        $this->assertSame('active', $membership->fresh()->status);
        $this->assertSame('active', MemberBillingProfile::query()->where('provider_subscription_id', 'SB_CANCEL_1')->value('subscription_status'));
    }

    #[Test]
    public function a_card_subscription_stripe_had_already_cancelled_does_not_block_the_cancel(): void
    {
        [$gym, $owner, $member, $membership] = $this->rollingMembership();
        $this->connect($gym, 'stripe');
        $card = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_CANCEL_1',
            'provider_subscription_id' => 'sub_CANCEL_1',
            'subscription_status' => 'active',
        ]);

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('cancelSubscription')->once()
            ->andThrow(InvalidRequestException::factory('A canceled subscription can only update its cancellation_details and metadata.', 400));
        $stripe->shouldReceive('retrieveForDisplay')->once()
            ->withArgs(fn (Gym $gym, string $resource, string $id): bool => $resource === 'subscriptions' && $id === 'sub_CANCEL_1')
            ->andReturn((object) ['id' => 'sub_CANCEL_1', 'status' => 'canceled']);
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($owner)
            ->post(route('memberships.cancel', $membership), ['reason' => 'Moving away', 'immediate' => true])
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $membership->fresh()->status);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
    }

    private function connect(Gym $gym, string $provider): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => $provider,
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    /**
     * The exception the GoCardless client throws, built from an API error body.
     *
     * @param  class-string<InvalidStateException|InvalidApiUsageException>  $class
     */
    private function goCardlessError(string $class, int $status, string $type, string $reason): \Throwable
    {
        return new $class((object) [
            'body' => (object) [
                'error' => (object) [
                    'message' => 'GoCardless said no',
                    'code' => $status,
                    'type' => $type,
                    'documentation_url' => 'https://developer.gocardless.com/api-reference#'.$reason,
                    'request_id' => 'RQ_CANCEL',
                    'errors' => [(object) ['reason' => $reason, 'message' => 'GoCardless said no']],
                ],
            ],
        ]);
    }

    /**
     * Does what the real call does once GoCardless has stopped it.
     */
    private function stopsTheSubscription(): \Closure
    {
        return function ($gym, MemberBillingProfile $profile): void {
            $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
        };
    }

    /**
     * @return array{0: Gym, 1: User, 2: User, 3: Membership}
     */
    private function rollingMembership(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'cancel-collection-'.uniqid(),
            'name' => 'Cancel Collection',
            'description' => 'Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'duration_days' => null,
            'is_active' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        return [$gym, $owner, $member, $membership];
    }

    private function directDebitFor(Gym $gym, User $member): void
    {
        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_CANCEL_1',
            'provider_mandate_id' => 'MD_CANCEL_1',
            'provider_subscription_id' => 'SB_CANCEL_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(User $member): array
    {
        $method = new \ReflectionMethod(CheckInService::class, 'validateMembership');

        return $method->invoke(app(CheckInService::class), $member);
    }
}
