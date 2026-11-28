<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Services\StripeBillingConfigService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class AdminStripePaymentsOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_stripe_payments_overview_and_failed_payments(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Edge Strength',
        ]);

        DB::table('stripe_payment_failures')->insert([
            'gym_id' => $gym->id,
            'stripe_event_id' => 'evt_fail_overview_1',
            'stripe_invoice_id' => 'in_fail_overview_1',
            'stripe_subscription_id' => 'sub_fail_overview_1',
            'stripe_customer_id' => 'cus_fail_overview_1',
            'amount_due_minor' => 5999,
            'currency' => 'gbp',
            'failure_code' => 'card_declined',
            'failure_message' => 'Card was declined',
            'payment_method_reference' => 'VISA **** 4242',
            'occurred_at' => now(),
            'payload' => json_encode(['test' => true], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.payments'));

        $response->assertOk();
        $response->assertSee('Platform Billing');

        $payload = $response->viewData('platformBillingPayload');
        $failure = collect($payload['failedPayments'])->firstWhere('invoiceId', 'in_fail_overview_1');

        $this->assertNotNull($failure);
        $this->assertSame('Edge Strength', $failure['gymName']);
        $this->assertSame('card_declined', $failure['failureCode']);
        $this->assertSame(5999, $failure['amountMinor']);
        $this->assertSame(1, $payload['metrics']['failures7d']['count']);
    }

    public function test_payments_page_handles_legacy_gyms_without_slugs(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Legacy Payments Gym',
            'stripe_customer_id' => 'cus_legacy_payments',
            'stripe_subscription_id' => 'sub_legacy_payments',
            'subscription_status' => 'active',
        ]);

        DB::table('gyms')
            ->where('id', $gym->id)
            ->update(['slug' => '']);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig
            ->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'billing_enabled' => true,
                'key' => 'pk_test_123',
                'secret' => 'sk_test_123',
                'webhook_secret' => 'whsec_test_123',
            ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_legacy_payments', ['expand' => ['default_payment_method']])
            ->andReturn((object) [
                'id' => 'sub_legacy_payments',
                'customer' => 'cus_legacy_payments',
                'status' => 'active',
                'current_period_end' => now()->addDays(7)->timestamp,
                'default_payment_method' => null,
            ]);

        $stripeCustomer = Mockery::mock('alias:Stripe\\Customer');
        $stripeCustomer
            ->shouldReceive('retrieve')
            ->once()
            ->with('cus_legacy_payments', ['expand' => ['invoice_settings.default_payment_method']])
            ->andReturn((object) [
                'id' => 'cus_legacy_payments',
                'invoice_settings' => (object) [
                    'default_payment_method' => null,
                ],
            ]);

        $stripeInvoice = Mockery::mock('alias:Stripe\\Invoice');
        $stripeInvoice
            ->shouldReceive('createPreview')
            ->once()
            ->with([
                'customer' => 'cus_legacy_payments',
                'subscription' => 'sub_legacy_payments',
            ])
            ->andReturn((object) [
                'amount_due' => 4999,
                'currency' => 'gbp',
                'next_payment_attempt' => now()->addDays(7)->timestamp,
            ]);
        $stripeInvoice
            ->shouldReceive('all')
            ->andReturn((object) ['data' => [], 'has_more' => false]);

        $response = $this->actingAs($admin)->get(route('admin.billing.payments'));

        $response->assertOk();

        $payload = $response->viewData('platformBillingPayload');
        $row = collect($payload['subscriptions'])->firstWhere('gymName', 'Legacy Payments Gym');

        $this->assertNotNull($row);
        $this->assertSame(4999, $row['amountDueMinor']);
        $this->assertSame(route('admin.gyms.show', $gym->id), $row['gymUrl']);
    }

    public function test_due_snapshot_includes_subscriptions_charging_on_fourteenth_calendar_day(): void
    {
        config()->set('cluster.node_role', 'admin');
        Carbon::setTestNow(Carbon::create(2026, 5, 9, 9, 0, 0));

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Fourteenth Day Fitness',
            'stripe_customer_id' => 'cus_fourteenth_day',
            'stripe_subscription_id' => 'sub_fourteenth_day',
            'subscription_status' => 'trialing',
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig
            ->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'billing_enabled' => true,
                'key' => 'pk_test_123',
                'secret' => 'sk_test_123',
                'webhook_secret' => 'whsec_test_123',
            ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $chargeAt = Carbon::now()->addDays(14)->endOfDay();

        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_fourteenth_day', ['expand' => ['default_payment_method']])
            ->andReturn((object) [
                'id' => 'sub_fourteenth_day',
                'customer' => 'cus_fourteenth_day',
                'status' => 'trialing',
                'current_period_end' => $chargeAt->timestamp,
                'default_payment_method' => null,
            ]);

        $stripeCustomer = Mockery::mock('alias:Stripe\\Customer');
        $stripeCustomer
            ->shouldReceive('retrieve')
            ->once()
            ->with('cus_fourteenth_day', ['expand' => ['invoice_settings.default_payment_method']])
            ->andReturn((object) [
                'id' => 'cus_fourteenth_day',
                'invoice_settings' => (object) [
                    'default_payment_method' => null,
                ],
            ]);

        $stripeInvoice = Mockery::mock('alias:Stripe\\Invoice');
        $stripeInvoice
            ->shouldReceive('createPreview')
            ->once()
            ->with([
                'customer' => 'cus_fourteenth_day',
                'subscription' => 'sub_fourteenth_day',
            ])
            ->andReturn((object) [
                'amount_due' => 30800,
                'currency' => 'gbp',
                'next_payment_attempt' => $chargeAt->timestamp,
            ]);
        $stripeInvoice
            ->shouldReceive('all')
            ->andReturn((object) ['data' => [], 'has_more' => false]);

        $response = $this->actingAs($admin)->get(route('admin.billing.payments'));

        $response->assertOk();

        $payload = $response->viewData('platformBillingPayload');
        $row = collect($payload['subscriptions'])->firstWhere('gymName', 'Fourteenth Day Fitness');

        $this->assertNotNull($row);
        $this->assertTrue($row['isDueSoon']);
        $this->assertSame(30800, $row['amountDueMinor']);
        $this->assertSame(1, $payload['metrics']['amountDue14d']['count']);
        $this->assertSame(30800, $payload['metrics']['amountDue14d']['amountMinor']);
    }
}
