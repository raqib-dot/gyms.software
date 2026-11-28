<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Stripe\StripeObject;
use Tests\TestCase;

class MembershipStripeCardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_page_shows_the_last_card_used_when_none_is_saved(): void
    {
        [$owner, $membership] = $this->membershipWithOwner();
        $this->kioskCardPayment($membership);

        $this->actingAs($owner)
            ->get(route('memberships.show', $membership))
            ->assertOk()
            ->assertViewHas('membershipShowPayload', function (array $payload) use ($membership): bool {
                return data_get($payload, 'stripeCard.stored.last4') === '4242'
                    && data_get($payload, 'stripeCard.stored.brand') === 'Visa'
                    && data_get($payload, 'stripeCard.stored.source') === 'last_payment'
                    && data_get($payload, 'stripeCard.liveUrl') === route('memberships.stripe-card', $membership);
            });
    }

    #[Test]
    public function a_saved_card_wins_over_the_last_payment(): void
    {
        [$owner, $membership] = $this->membershipWithOwner();
        $this->kioskCardPayment($membership);
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_saved',
            'metadata' => ['payment_method_id' => 'pm_saved', 'card_brand' => 'mastercard', 'card_last4' => '4444'],
        ]);

        $this->actingAs($owner)
            ->get(route('memberships.show', $membership))
            ->assertViewHas('membershipShowPayload', fn (array $payload): bool => data_get($payload, 'stripeCard.stored.last4') === '4444'
                && data_get($payload, 'stripeCard.stored.source') === 'saved');
    }

    #[Test]
    public function there_is_nothing_to_look_up_without_a_stripe_record(): void
    {
        [$owner, $membership] = $this->membershipWithOwner();

        $this->actingAs($owner)
            ->get(route('memberships.show', $membership))
            ->assertViewHas('membershipShowPayload', fn (array $payload): bool => data_get($payload, 'stripeCard.stored') === null
                && data_get($payload, 'stripeCard.liveUrl') === null);
    }

    #[Test]
    public function live_details_say_a_card_used_once_cannot_be_charged_for_the_renewal(): void
    {
        [$owner, $membership] = $this->membershipWithOwner();
        $this->kioskCardPayment($membership);

        $stripe = $this->mockStripe();
        $stripe->shouldReceive('retrieveForDisplay')
            ->with(Mockery::type(Gym::class), 'paymentIntents', 'pi_kiosk', ['payment_method', 'latest_charge'])
            ->once()
            ->andReturn(StripeObject::constructFrom([
                'id' => 'pi_kiosk',
                'setup_future_usage' => null,
                'payment_method' => [
                    'id' => 'pm_once',
                    'customer' => null,
                    'billing_details' => ['name' => 'Jo Member'],
                    'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => (int) now()->addYears(2)->format('Y'), 'funding' => 'credit', 'country' => 'gb'],
                ],
            ]));

        $this->actingAs($owner)
            ->getJson(route('memberships.stripe-card', $membership))
            ->assertOk()
            ->assertJsonPath('card.last4', '4242')
            ->assertJsonPath('card.brand', 'Visa')
            ->assertJsonPath('card.expired', false)
            ->assertJsonPath('card.holder', 'Jo Member')
            ->assertJsonPath('chargeable', false)
            ->assertJsonPath('subscription', null)
            ->assertJsonPath('error', null)
            ->assertJsonCount(1, 'notes');
    }

    #[Test]
    public function live_details_include_the_stripe_subscription(): void
    {
        [$owner, $membership] = $this->membershipWithOwner();
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_sub',
            'provider_subscription_id' => 'sub_123',
        ]);
        $periodEnd = now()->addDays(12)->startOfDay();

        $stripe = $this->mockStripe();
        $stripe->shouldReceive('retrieveForDisplay')
            ->with(Mockery::type(Gym::class), 'subscriptions', 'sub_123', ['default_payment_method', 'latest_invoice'])
            ->once()
            ->andReturn(StripeObject::constructFrom([
                'id' => 'sub_123',
                'status' => 'active',
                'customer' => 'cus_sub',
                'cancel_at_period_end' => false,
                'start_date' => now()->subMonth()->timestamp,
                'items' => ['data' => [[
                    'current_period_end' => $periodEnd->timestamp,
                    'price' => ['unit_amount' => 3000, 'currency' => 'gbp', 'recurring' => ['interval' => 'month', 'interval_count' => 1]],
                ]]],
                'default_payment_method' => [
                    'id' => 'pm_sub',
                    'customer' => 'cus_sub',
                    'card' => ['brand' => 'visa', 'last4' => '1881', 'exp_month' => 1, 'exp_year' => 2020],
                ],
                'latest_invoice' => ['status' => 'paid', 'amount_due' => 3000, 'currency' => 'gbp', 'created' => now()->subMonth()->timestamp, 'attempt_count' => 1],
            ]));

        $this->actingAs($owner)
            ->getJson(route('memberships.stripe-card', $membership))
            ->assertOk()
            ->assertJsonPath('card.last4', '1881')
            ->assertJsonPath('card.expired', true)
            ->assertJsonPath('chargeable', true)
            ->assertJsonPath('subscription.statusLabel', 'Active')
            ->assertJsonPath('subscription.renewsLabel', $periodEnd->format('M j, Y'))
            ->assertJsonPath('subscription.amountLabel', '£30.00 every month')
            ->assertJsonPath('subscription.latestInvoice.statusLabel', 'Paid');
    }

    #[Test]
    public function a_yen_subscription_is_shown_in_whole_yen(): void
    {
        // Stripe counts yen in whole yen, so 5000 is the price, not 50.00.
        [$owner, $membership] = $this->membershipWithOwner();
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_yen',
            'provider_subscription_id' => 'sub_yen',
        ]);

        $stripe = $this->mockStripe();
        $stripe->shouldReceive('retrieveForDisplay')
            ->with(Mockery::type(Gym::class), 'subscriptions', 'sub_yen', ['default_payment_method', 'latest_invoice'])
            ->once()
            ->andReturn(StripeObject::constructFrom([
                'id' => 'sub_yen',
                'status' => 'active',
                'customer' => 'cus_yen',
                'cancel_at_period_end' => false,
                'start_date' => now()->subMonth()->timestamp,
                'items' => ['data' => [[
                    'current_period_end' => now()->addDays(12)->timestamp,
                    'price' => ['unit_amount' => 5000, 'currency' => 'jpy', 'recurring' => ['interval' => 'month', 'interval_count' => 1]],
                ]]],
                'latest_invoice' => ['status' => 'paid', 'amount_due' => 5000, 'currency' => 'jpy', 'created' => now()->subMonth()->timestamp, 'attempt_count' => 1],
            ]));

        $this->actingAs($owner)
            ->getJson(route('memberships.stripe-card', $membership))
            ->assertOk()
            ->assertJsonPath('subscription.amountLabel', '¥5,000 every month')
            ->assertJsonPath('subscription.latestInvoice.amountLabel', '¥5,000');
    }

    #[Test]
    public function a_stripe_failure_is_reported_not_thrown(): void
    {
        [$owner, $membership] = $this->membershipWithOwner();
        $this->kioskCardPayment($membership);

        $stripe = $this->mockStripe();
        $stripe->shouldReceive('retrieveForDisplay')->andThrow(new \RuntimeException('timeout'));

        $this->actingAs($owner)
            ->getJson(route('memberships.stripe-card', $membership))
            ->assertOk()
            ->assertJsonPath('card', null)
            ->assertJsonPath('error', 'Stripe could not be reached: timeout');
    }

    #[Test]
    public function another_gym_cannot_read_the_card(): void
    {
        [, $membership] = $this->membershipWithOwner();
        [$otherOwner] = $this->membershipWithOwner();

        $this->actingAs($otherOwner)
            ->getJson(route('memberships.stripe-card', $membership))
            ->assertNotFound();
    }

    private function mockStripe(): Mockery\MockInterface
    {
        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('isAvailableForGym')->andReturn(true);
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        return $stripe;
    }

    private function kioskCardPayment(Membership $membership): Payment
    {
        return Payment::factory()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'cs_test_kiosk',
            'status' => 'succeeded',
            'card_brand' => null,
            'card_last_four' => null,
            'metadata' => [
                'source' => 'kiosk_checkin_renewal',
                'stripe_card_brand' => 'visa',
                'stripe_card_last4' => '4242',
                'stripe_payment_intent_id' => 'pi_kiosk',
            ],
        ]);
    }

    /**
     * @return array{0: User, 1: Membership}
     */
    private function membershipWithOwner(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'stripe-card-'.uniqid(),
            'name' => 'Stripe Card',
            'description' => 'Stripe card package',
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
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'active',
            'auto_renew' => true,
        ]);

        return [$owner, $membership];
    }
}
