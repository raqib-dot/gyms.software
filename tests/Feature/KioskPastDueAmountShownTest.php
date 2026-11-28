<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A member whose last payment failed is asked to pay at the kiosk. The price
 * on screen must be what the reader or card checkout will take, which is the
 * plan's current price, even when the failed payment was for another amount.
 */
class KioskPastDueAmountShownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);
    }

    #[Test]
    public function the_price_shown_is_the_amount_that_will_be_charged(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->pastDueMembership(planPrice: 35.00);

        // Failed at the old price, before the gym raised it.
        Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'failed',
            'is_recurring' => true,
            'billing_period_start' => today()->toDateString(),
        ]);

        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => '24680'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1']
        );

        $response->assertStatus(400)
            ->assertJsonPath('failure_reason', 'payment_failed')
            ->assertJsonPath('renewal.payment_failed', true)
            ->assertJsonPath('renewal.amount_due', 35)
            ->assertJsonPath('renewal.amount_due_label', '£35.00');

        $message = (string) $response->json('renewal.message');
        $this->assertStringContainsString('£30.00', $message);
        $this->assertStringContainsString('Pay £35.00 now', $message);
    }

    #[Test]
    public function the_message_is_unchanged_when_the_amounts_agree(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->pastDueMembership(planPrice: 39.99);

        Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 39.99,
            'currency' => 'GBP',
            'status' => 'failed',
            'is_recurring' => true,
            'billing_period_start' => today()->toDateString(),
        ]);

        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => '24680'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1']
        );

        $response->assertStatus(400)->assertJsonPath('renewal.amount_due_label', '£39.99');
        $this->assertStringEndsWith('. Pay now to carry on.', (string) $response->json('renewal.message'));
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function pastDueMembership(float $planPrice): array
    {
        $package = GymPackage::query()->create([
            'code' => 'past-due-'.uniqid(),
            'name' => 'Past due test package',
            'description' => 'Test package',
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
                'classes_enabled' => false,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'currency' => 'GBP',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'pin_code' => User::encodePinForStorage('24680'),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Gold',
            'price' => $planPrice,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'roll_monthly',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'start_date' => today()->subMonths(2)->toDateString(),
            'contract_ends_at' => today()->addMonths(10)->toDateString(),
            'next_billing_date' => today()->toDateString(),
        ]);

        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now(),
            'last_payment_failure_reason' => 'The card was declined.',
        ])->save();

        return [$gym, $member, $membership->fresh()];
    }
}
