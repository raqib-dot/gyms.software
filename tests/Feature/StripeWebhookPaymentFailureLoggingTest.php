<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class StripeWebhookPaymentFailureLoggingTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_payment_failed_webhook_is_persisted_for_admin_audit(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_payment_failed');

        $gym = Gym::factory()->create([
            'stripe_customer_id' => 'cus_failed_123',
            'stripe_subscription_id' => 'sub_failed_123',
            'subscription_status' => 'active',
        ]);

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_failed_123',
            'type' => 'invoice.payment_failed',
            'created' => now()->timestamp,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'in_failed_123',
                    'subscription' => 'sub_failed_123',
                    'customer' => 'cus_failed_123',
                    'amount_due' => 5999,
                    'currency' => 'gbp',
                    'attempt_count' => 1,
                ],
            ],
        ]);

        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertOk()
            ->assertSee('OK');

        $gym->refresh();
        $this->assertSame('past_due', (string) $gym->subscription_status);

        $this->assertDatabaseHas('stripe_payment_failures', [
            'gym_id' => $gym->id,
            'stripe_event_id' => 'evt_failed_123',
            'stripe_invoice_id' => 'in_failed_123',
            'stripe_subscription_id' => 'sub_failed_123',
            'stripe_customer_id' => 'cus_failed_123',
        ]);
    }

    public function test_connected_account_invoice_payment_failed_requires_strict_gym_mapping(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_payment_failed');

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_failed_connect_unmapped',
            'account' => 'acct_connect_missing_1',
            'type' => 'invoice.payment_failed',
            'created' => now()->timestamp,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'in_failed_connect_unmapped',
                    'subscription' => 'sub_failed_connect_unmapped',
                    'customer' => 'cus_failed_connect_unmapped',
                    'amount_due' => 1999,
                    'currency' => 'gbp',
                ],
            ],
        ]);

        // An account no gym on this node uses belongs to a gym on another
        // node: nothing is recorded, and Stripe is told it arrived so it does
        // not retry a delivery this node can never act on.
        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertStatus(200)
            ->assertSeeText('Account is not held on this node');

        $this->assertDatabaseCount('stripe_payment_failures', 0);
    }

    public function test_connected_account_invoice_payment_failed_does_not_update_platform_subscription_state(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_payment_failed');

        $gym = Gym::factory()->create([
            'stripe_customer_id' => 'cus_platform_123',
            'stripe_subscription_id' => 'sub_platform_123',
            'subscription_status' => 'active',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_connect_1',
            'access_token' => 'access_connect_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_failed_connect_123',
            'account' => 'acct_connect_1',
            'type' => 'invoice.payment_failed',
            'created' => now()->timestamp,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'in_failed_connect_123',
                    'subscription' => 'sub_platform_123',
                    'customer' => 'cus_platform_123',
                    'amount_due' => 2999,
                    'currency' => 'gbp',
                ],
            ],
        ]);

        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertOk();

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertDatabaseCount('stripe_payment_failures', 0);
    }
}
