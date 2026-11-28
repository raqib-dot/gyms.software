<?php

namespace Tests\Feature;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosOfflineEvent;
use App\Models\PosRegister;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pos\PosSaleService;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A membership the gym's rules refuse is refused with the reason.
 *
 * Selling a membership to a member with no date of birth used to answer
 * "check the cart and try once more", which can never work, and the offline
 * queue filed it as an error and kept sending it. The cashier now gets the
 * reason, and the queue settles it as a conflict so it stops.
 */
class PosMembershipSaleRefusalTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private PosRegister $till;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->owner = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Iron Foundation',
            'price' => 39.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);
    }

    #[Test]
    public function the_till_says_the_member_needs_a_date_of_birth(): void
    {
        $member = $this->memberWithoutBirthday();

        $response = $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            $this->sale($member)
        );

        $response->assertStatus(422)->assertJson(['ok' => false, 'reason' => 'membership_refused', 'card_charged' => false]);

        $message = (string) $response->json('message');
        $this->assertStringContainsString('date of birth', $message);
        $this->assertStringNotContainsString('try once more', $message);

        $this->assertFalse(Transaction::query()->withoutGlobalScopes()->where('user_id', $member->id)->exists());
        $this->assertFalse(Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->exists());
    }

    #[Test]
    public function a_refused_card_sale_says_the_card_was_charged_so_it_is_not_charged_twice(): void
    {
        $member = $this->memberWithoutBirthday();
        $intent = $this->paidReaderIntent('pi_test_membership_refused', 39.00);

        $sale = $this->sale($member);
        $sale['payments'] = [[
            'method' => 'card',
            'amount' => 39.00,
            'stripe_payment_intent_id' => (string) $intent->uuid,
        ]];

        $response = $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            $sale
        );

        $response->assertStatus(422)->assertJson(['ok' => false, 'reason' => 'membership_refused', 'card_charged' => true]);

        $message = (string) $response->json('message');
        $this->assertStringContainsString('date of birth', $message);
        $this->assertStringContainsString('The card has already been charged, so refund it in Stripe before you ring the sale up again.', $message);

        $this->assertFalse(Transaction::query()->withoutGlobalScopes()->where('user_id', $member->id)->exists());
        $this->assertFalse(Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->exists());
    }

    #[Test]
    public function a_card_taken_for_a_reception_bill_voided_meanwhile_says_to_refund_it(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        // The kiosk bill was voided because the member paid another way while
        // it was open on this till.
        $bill = Transaction::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'source' => PosSaleService::RECALL_SOURCE,
            'status' => 'voided',
            'payment_status' => 'pending',
            'total_amount' => 39.00,
        ]);
        $intent = $this->paidReaderIntent('pi_test_voided_bill', 39.00);

        $response = $this->actingAs($this->owner)->postJson('/pos/register/'.$this->till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'hold_sale_id' => $bill->id,
            'items' => $this->sale($member)['items'],
            'payments' => [[
                'method' => 'card',
                'amount' => 39.00,
                'stripe_payment_intent_id' => (string) $intent->uuid,
            ]],
            'total' => 39.00,
        ]);

        $response->assertStatus(422)->assertJson(['ok' => false, 'reason' => 'sale_not_recorded', 'card_charged' => true]);
        $message = (string) $response->json('message');
        $this->assertStringContainsString('already paid another way', $message);
        $this->assertStringContainsString('The card has already been charged, so refund it in Stripe', $message);
        $this->assertSame('pending', (string) $bill->fresh()->payment_status);
    }

    #[Test]
    public function a_queued_sale_the_rules_refuse_settles_as_a_conflict_with_the_reason(): void
    {
        $member = $this->memberWithoutBirthday();
        $eventId = 'evt-'.Str::random(10);

        $response = $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/sync',
            [
                'device_id' => 'dev-1',
                'events' => [[
                    'event_id' => $eventId,
                    'event_type' => 'sale.checkout',
                    'sequence_no' => 1,
                    'payload' => $this->sale($member) + ['local_sale_id' => 'local-'.Str::random(10)],
                ]],
            ]
        )->assertOk();

        $ack = $response->json('acks.0');
        $this->assertSame('conflict', $ack['status'] ?? null, 'A sale that can never be accepted must not be retried.');
        $this->assertStringContainsString('date of birth', (string) ($ack['error'] ?? ''));

        $row = PosOfflineEvent::query()->withoutGlobalScopes()->where('event_id', $eventId)->firstOrFail();
        $this->assertSame(PosOfflineEvent::STATUS_CONFLICT, $row->status);
        $this->assertFalse(Transaction::query()->withoutGlobalScopes()->where('user_id', $member->id)->exists());
    }

    /** A reader payment that has gone through, with Stripe mocked out. */
    private function paidReaderIntent(string $stripeId, float $amount): BillingIntent
    {
        $intent = BillingIntent::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => StripeTerminalPaymentService::PROVIDER,
            'flow_type' => 'pos_sale',
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'amount' => $amount,
            'currency' => 'GBP',
            'provider_billing_request_id' => $stripeId,
            'metadata' => ['surface' => 'pos_reader'],
        ]);

        $this->mock(StripeTerminalPaymentService::class, function (MockInterface $mock) use ($intent, $stripeId): void {
            $mock->shouldReceive('findByReference')->andReturnUsing(
                fn (Gym $gym, string $reference) => $reference === (string) $intent->uuid ? $intent : null
            );
            $mock->shouldReceive('refresh')->andReturnUsing(fn (BillingIntent $given) => $given);
            $mock->shouldReceive('providerMetadata')->andReturn([
                'stripe_payment_intent_id' => $stripeId,
                'stripe_card_brand' => 'visa',
                'stripe_card_last4' => '4242',
            ]);
        });

        return $intent;
    }

    private function memberWithoutBirthday(): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'date_of_birth' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sale(User $member): array
    {
        return [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'items' => [[
                'membership_plan_id' => $this->plan->id,
                'item_type' => 'membership',
                'product_name' => 'Iron Foundation',
                'quantity' => 1,
                'unit_price' => 39.00,
                'tax_rate_percent' => 0,
            ]],
            'payments' => [['method' => 'cash', 'amount' => 39.00, 'tendered' => 39.00]],
            'total' => 39.00,
        ];
    }
}
