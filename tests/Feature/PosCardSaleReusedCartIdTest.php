<?php

namespace Tests\Feature;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The till charges the card, then records the sale. A checkout that arrived
 * under the id of a sale already on file used to be answered "already
 * recorded" whatever it carried, so a new card payment on a till that reused
 * the id left the customer charged with no sale, no payment row and nothing
 * in the reports. A real resend carries the same card payment; a different
 * one is a new sale.
 */
class PosCardSaleReusedCartIdTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

    private PosRegister $till;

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

        $this->staff = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function a_new_card_payment_under_a_reused_cart_id_is_recorded_as_its_own_sale(): void
    {
        $cartId = 'cart-'.Str::random(10);

        $this->actingAs($this->staff)
            ->postJson($this->checkoutUrl(), $this->sale($cartId, [['method' => 'cash', 'amount' => 10.00]], 10.00))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $intent = $this->paidReaderIntent('pi_test_new_card', 79.99);

        $this->actingAs($this->staff)
            ->postJson($this->checkoutUrl(), $this->sale($cartId, [[
                'method' => 'card',
                'amount' => 79.99,
                'stripe_payment_intent_id' => (string) $intent->uuid,
            ]], 79.99))
            ->assertOk()
            ->assertJson(['ok' => true, 'duplicate' => false]);

        $this->assertSame(2, $this->sales()->count());
        $this->assertTrue(
            Payment::query()->withoutGlobalScopes()
                ->where('gym_id', $this->gym->id)
                ->where('provider_payment_id', 'pi_test_new_card')
                ->where('status', 'succeeded')
                ->exists(),
            'the card payment must be on a payment row'
        );
        $this->assertSame(
            '79.99',
            (string) $this->sales()->where('status', 'completed')->latest('id')->value('total_amount')
        );
    }

    #[Test]
    public function resending_the_same_card_sale_is_still_answered_as_a_duplicate(): void
    {
        $cartId = 'cart-'.Str::random(10);
        $intent = $this->paidReaderIntent('pi_test_resent', 79.99);
        $body = $this->sale($cartId, [[
            'method' => 'card',
            'amount' => 79.99,
            'stripe_payment_intent_id' => (string) $intent->uuid,
        ]], 79.99);

        $this->actingAs($this->staff)->postJson($this->checkoutUrl(), $body)->assertOk();

        $this->actingAs($this->staff)
            ->postJson($this->checkoutUrl(), $body)
            ->assertOk()
            ->assertJson(['ok' => true, 'duplicate' => true]);

        $this->assertSame(1, $this->sales()->count());
    }

    private function checkoutUrl(): string
    {
        return '/pos/register/'.$this->till->id.'/orders/checkout';
    }

    /**
     * @param  array<int, array<string, mixed>>  $payments
     * @return array<string, mixed>
     */
    private function sale(string $cartId, array $payments, float $price): array
    {
        return [
            'cart_id' => $cartId,
            'items' => [[
                'product_name' => 'Supplement bundle',
                'quantity' => 1,
                'unit_price' => $price,
                'tax_rate_percent' => 0,
            ]],
            'payments' => $payments,
        ];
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

    private function sales()
    {
        return Transaction::query()->withoutGlobalScopes()->where('gym_id', $this->gym->id);
    }
}
