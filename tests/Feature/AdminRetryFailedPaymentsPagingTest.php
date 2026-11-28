<?php

namespace Tests\Feature;

use App\Models\StripePaymentFailure;
use App\Models\User;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * "Retry Failed Payments" on Platform Billing promised every open failed
 * invoice from the last 30 days but only ever tried the 10 newest, and every
 * click picked the same 10.
 */
class AdminRetryFailedPaymentsPagingTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        // Any Stripe call a test did not stub fails the test.
        $this->stripe = FakeStripeHttpClient::install();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_retry_paging',
            'secret' => 'sk_test_retry_paging',
            'webhook_secret' => 'whsec_retry_paging',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function every_failed_invoice_is_reached_by_following_the_cursor(): void
    {
        $admin = $this->admin();

        for ($i = 1; $i <= 25; $i++) {
            $this->recordFailure('in_retry_'.$i, now()->subDays(26 - $i));
            $this->stubOpenInvoice('in_retry_'.$i);
        }

        $first = $this->actingAs($admin)->postJson(route('admin.billing.payments.retry-failures'));
        $first->assertOk()
            ->assertJsonPath('attempted', 10)
            ->assertJsonPath('paid', 10)
            ->assertJsonPath('remaining', 15);

        // A retry that fails again arrives as a new failure row for the same
        // invoice. It must not put that invoice back in front of the cursor.
        $this->recordFailure('in_retry_3', now());

        $second = $this->actingAs($admin)->postJson(route('admin.billing.payments.retry-failures'), [
            'after' => $first->json('next_after'),
        ]);
        $second->assertOk()
            ->assertJsonPath('attempted', 10)
            ->assertJsonPath('remaining', 5);

        $third = $this->actingAs($admin)->postJson(route('admin.billing.payments.retry-failures'), [
            'after' => $second->json('next_after'),
        ]);
        $third->assertOk()
            ->assertJsonPath('attempted', 5)
            ->assertJsonPath('remaining', 0);

        for ($i = 1; $i <= 25; $i++) {
            $this->assertCount(
                1,
                $this->stripe->requestsFor('POST', '/v1/invoices/in_retry_'.$i.'/pay'),
                'in_retry_'.$i.' should be retried exactly once.'
            );
        }
    }

    #[Test]
    public function ten_or_fewer_failed_invoices_finish_in_one_request(): void
    {
        $this->recordFailure('in_retry_paid', now()->subDays(2));
        $this->recordFailure('in_retry_open', now()->subDay());
        $this->recordFailure('in_retry_too_old', now()->subDays(40));

        $this->stripe->stub('GET', '/v1/invoices/in_retry_paid', ['id' => 'in_retry_paid', 'object' => 'invoice', 'status' => 'paid']);
        $this->stubOpenInvoice('in_retry_open');

        $response = $this->actingAs($this->admin())->postJson(route('admin.billing.payments.retry-failures'));

        $response->assertOk()
            ->assertJsonPath('attempted', 2)
            ->assertJsonPath('paid', 1)
            ->assertJsonPath('skipped', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('remaining', 0);

        $this->stripe->assertNotCalled('POST', '/v1/invoices/in_retry_paid/pay');
        $this->stripe->assertNotCalled('GET', '/v1/invoices/in_retry_too_old');
    }

    private function admin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function recordFailure(string $invoiceId, \DateTimeInterface $occurredAt): void
    {
        StripePaymentFailure::query()->create([
            'stripe_event_id' => 'evt_'.$invoiceId.'_'.StripePaymentFailure::query()->count(),
            'stripe_invoice_id' => $invoiceId,
            'amount_due_minor' => 5999,
            'currency' => 'gbp',
            'failure_code' => 'card_declined',
            'occurred_at' => $occurredAt,
        ]);
    }

    private function stubOpenInvoice(string $invoiceId): void
    {
        $this->stripe
            ->stub('GET', '/v1/invoices/'.$invoiceId, ['id' => $invoiceId, 'object' => 'invoice', 'status' => 'open'])
            ->stub('POST', '/v1/invoices/'.$invoiceId.'/pay', ['id' => $invoiceId, 'object' => 'invoice', 'status' => 'paid']);
    }
}
