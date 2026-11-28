<?php

namespace Tests\Feature;

use App\Http\Controllers\Webhooks\StripeWebhookController;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\SmsTopupProduct;
use App\Services\ClusterSyncJobService;
use App\Services\GymBillingSyncService;
use App\Services\GymStaffNotifier;
use App\Services\ServerConnector;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\PlatformGymLocator;
use App\Support\Billing\PlatformTrialUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Platform Stripe webhooks (a gym's own plan, its invoices, SMS credit) land
 * on the admin node. These cover finding the right gym across nodes, passing
 * the event to the node that hosts it, events that arrive out of order, and
 * trials that have renewed for months.
 */
class StripePlatformWebhookHostingTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_platform_hosting';

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing here may reach Stripe: an unstubbed API call fails the test.
        $this->stripe = FakeStripeHttpClient::install();
        config()->set('services.stripe.webhook_secret', self::WEBHOOK_SECRET);
        config()->set('services.stripe.secret', '');
        config()->set('cluster.node_role', 'admin');
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro', 'trial', 'grow'])->delete();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_subscription_event_for_a_gym_on_another_node_is_passed_there_and_not_written_to_the_gym_here_with_the_same_id(): void
    {
        [, $client] = $this->cluster();
        $paid = $this->paidPackage();
        // The other node's gym had this id when its owner checked out.
        $gymHere = Gym::factory()->create(['subscription_status' => 'active', 'gym_package_id' => $paid->id]);
        $remote = Gym::factory()->create([
            'server_node_id' => $client->id,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_remote',
        ]);

        $this->mock(ClusterSyncJobService::class, function ($mock) use ($client, $remote): void {
            $mock->shouldReceive('dispatchToNodeOrQueue')
                ->once()
                ->withArgs(fn (ServerNode $node, string $eventType, string $endpoint, array $payload): bool => (int) $node->id === (int) $client->id
                    && $endpoint === StripeWebhookController::FORWARD_ENDPOINT
                    && $payload === ['event_id' => 'evt_remote_updated', 'gym_uuid' => (string) $remote->uuid])
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.', 'idempotency_key' => 'k']);
        });

        $this->postEvent([
            'id' => 'evt_remote_updated',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'sub_remote',
                'object' => 'subscription',
                'status' => 'canceled',
                'cancel_at_period_end' => false,
                'metadata' => ['gym_id' => (string) $gymHere->id, 'gym_uuid' => (string) $remote->uuid, 'package_id' => (string) $paid->id],
            ]],
        ])->assertOk();

        $this->assertSame('active', (string) $gymHere->fresh()->subscription_status);
        $this->assertSame((int) $paid->id, (int) $gymHere->fresh()->gym_package_id);
        $this->assertSame('active', (string) $remote->fresh()->subscription_status);
        $this->assertSame('sub_remote', (string) $remote->fresh()->stripe_subscription_id);
    }

    #[Test]
    public function a_subscription_event_naming_an_unknown_gym_changes_nothing_here(): void
    {
        $paid = $this->paidPackage();
        $gymHere = Gym::factory()->create(['subscription_status' => 'active', 'gym_package_id' => $paid->id]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.deleted', [
            'id' => 'sub_unknown',
            'status' => 'canceled',
            'metadata' => ['gym_id' => (string) $gymHere->id, 'gym_uuid' => (string) Str::uuid()],
        ]))->assertOk();

        $this->assertSame('active', (string) $gymHere->fresh()->subscription_status);
        $this->assertSame((int) $paid->id, (int) $gymHere->fresh()->gym_package_id);
    }

    #[Test]
    public function a_late_end_of_an_old_subscription_does_not_end_the_plan_the_gym_is_on_now(): void
    {
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'gym_package_id' => $paid->id,
            'stripe_subscription_id' => 'sub_new',
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.deleted', [
            'id' => 'sub_old',
            'status' => 'canceled',
            'metadata' => ['gym_id' => (string) $gym->id, 'gym_uuid' => (string) $gym->uuid],
        ]))->assertOk();

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame('sub_new', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $paid->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function the_node_that_hosts_the_gym_reads_a_passed_on_event_back_from_stripe_and_writes_it(): void
    {
        $local = $this->node('client-local', false);
        // How a joined client node knows itself: the runtime settings the
        // cluster sync writes, which win over config.
        Setting::set('cluster.runtime_role', 'client');
        Setting::set('cluster.node_uuid', (string) $local->uuid);
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'server_node_id' => $local->id,
            'subscription_status' => 'active',
            'gym_package_id' => $paid->id,
            'stripe_subscription_id' => 'sub_on_client',
        ]);
        Gym::rememberHostedGymUuidsFromAdmin([(string) $gym->uuid]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_passed_on', [
            'id' => 'evt_passed_on',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'sub_on_client',
                'object' => 'subscription',
                'status' => 'past_due',
                'cancel_at_period_end' => false,
                // The admin node's id for this gym, which is not ours.
                'metadata' => ['gym_id' => '999999', 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
            ]],
        ]);
        // A passed-on update writes the subscription as Stripe has it now.
        $this->stripe->stub('GET', '/v1/subscriptions/sub_on_client', [
            'id' => 'sub_on_client',
            'object' => 'subscription',
            'status' => 'past_due',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_id' => '999999', 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);

        $this->mock(GymBillingSyncService::class, function ($mock) use ($gym): void {
            $mock->shouldReceive('syncToAdmin')
                ->once()
                ->withArgs(fn (Gym $synced): bool => (int) $synced->id === (int) $gym->id);
        });

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, [
                'event_id' => 'evt_passed_on',
                'gym_uuid' => (string) $gym->uuid,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('past_due', (string) $gym->fresh()->subscription_status);
        $this->stripe->assertCalled('GET', '/v1/events/evt_passed_on');
        $this->stripe->assertCalled('GET', '/v1/subscriptions/sub_on_client');
    }

    #[Test]
    public function a_paid_sms_top_up_for_a_gym_on_another_node_is_passed_to_that_node(): void
    {
        [, $client] = $this->cluster();
        $gymHere = Gym::factory()->create(['billing_currency' => 'GBP']);
        $remote = Gym::factory()->create(['server_node_id' => $client->id, 'billing_currency' => 'GBP']);
        $product = SmsTopupProduct::query()->create([
            'name' => 'GBP 10 SMS Credits',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_sms_topup_1000',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $this->mock(ClusterSyncJobService::class, function ($mock) use ($client): void {
            $mock->shouldReceive('dispatchToNodeOrQueue')
                ->once()
                ->withArgs(fn (ServerNode $node, string $eventType, string $endpoint, array $payload): bool => (int) $node->id === (int) $client->id
                    && ($payload['event_id'] ?? null) === 'evt_sms_remote')
                // The node is down: the hand-over waits in the retry queue.
                ->andReturn(['success' => false, 'queued' => true, 'message' => 'Queued for retry.', 'idempotency_key' => 'k']);
        });

        $this->postEvent([
            'id' => 'evt_sms_remote',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'cs_sms_remote',
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'customer' => null,
                'metadata' => [
                    'gym_id' => (string) $gymHere->id,
                    'gym_uuid' => (string) $remote->uuid,
                    'sms_topup_product_id' => (string) $product->id,
                ],
            ]],
        ])->assertOk();

        $this->assertNull(GymSmsAddon::query()->where('gym_id', $gymHere->id)->first());
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function a_failed_payment_reported_after_the_invoice_was_paid_leaves_the_gym_active(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_paid_late',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/invoices/in_paid_late', [
            'id' => 'in_paid_late',
            'object' => 'invoice',
            'status' => 'paid',
        ]);
        $this->mock(GymStaffNotifier::class, fn ($mock) => $mock->shouldNotReceive('send'));

        $this->postEvent($this->failedInvoiceEvent('evt_failed_late', 'in_paid_late', 'sub_paid_late'))->assertOk();

        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
        // Still kept for the record.
        $this->assertDatabaseHas('stripe_payment_failures', ['stripe_event_id' => 'evt_failed_late', 'gym_id' => $gym->id]);
    }

    #[Test]
    public function a_failed_payment_on_an_invoice_still_owed_makes_the_gym_past_due(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_still_owed',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/invoices/in_still_owed', [
            'id' => 'in_still_owed',
            'object' => 'invoice',
            'status' => 'open',
        ]);
        $this->mock(GymStaffNotifier::class, fn ($mock) => $mock->shouldReceive('send')->once());

        $this->postEvent($this->failedInvoiceEvent('evt_failed_owed', 'in_still_owed', 'sub_still_owed'))->assertOk();

        $this->assertSame('past_due', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_trial_that_has_renewed_for_months_is_not_ended_without_warning(): void
    {
        $trial = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_months',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_months', $this->trialSubscription('sub_trial_months', $trial, [
            'start_date' => now()->subMonthsNoOverflow(3)->timestamp,
            'current_period_start' => now()->subDays(5)->timestamp,
        ]));

        $this->postEvent([
            'id' => 'evt_trial_months_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_trial_months',
                'object' => 'invoice',
                'subscription' => 'sub_trial_months',
                'amount_paid' => 99,
            ]],
        ])->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_months');
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_first_month_trial_turned_back_on_is_still_set_to_end(): void
    {
        $trial = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addWeeks(3),
            'stripe_subscription_id' => 'sub_trial_first',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $startedAt = now()->subDays(7)->timestamp;
        $subscription = $this->trialSubscription('sub_trial_first', $trial, [
            'start_date' => $startedAt,
            'current_period_start' => $startedAt,
        ]);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_first', $subscription);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_trial_first', ['cancel_at_period_end' => true] + $subscription);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_trial_first',
            'metadata' => ['gym_id' => (string) $gym->id, 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $trial->id],
        ]))->assertOk();

        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_trial_first');
        $this->assertSame('trial', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_past_due_trial_set_to_end_stays_past_due(): void
    {
        $trial = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_owed',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_owed', $this->trialSubscription('sub_trial_owed', $trial, [
            'status' => 'past_due',
            'cancel_at_period_end' => true,
        ]));

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_trial_owed',
            'status' => 'past_due',
            'cancel_at_period_end' => true,
            'metadata' => ['gym_id' => (string) $gym->id, 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $trial->id],
        ]))->assertOk();

        $gym->refresh();
        // Not "trial" with a new end date, and not "cancelling" with a Resume button.
        $this->assertSame('past_due', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_plan_switch_made_while_the_trial_was_being_checked_is_not_overwritten(): void
    {
        $trial = $this->trialPackage();
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addWeeks(3),
            'stripe_subscription_id' => 'sub_trial_race',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');

        // The owner switches to a paid plan in the moment the webhook tells
        // Stripe to end the trial.
        $stripe = new class extends FakeStripeHttpClient
        {
            public ?\Closure $beforePost = null;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                if (strtoupper((string) $method) === 'POST' && $this->beforePost !== null) {
                    ($this->beforePost)();
                }

                return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
            }
        };
        ApiRequestor::setHttpClient($stripe);
        $subscription = $this->trialSubscription('sub_trial_race', $trial);
        $stripe->stub('GET', '/v1/subscriptions/sub_trial_race', $subscription);
        $stripe->stub('POST', '/v1/subscriptions/sub_trial_race', ['cancel_at_period_end' => true] + $subscription);
        $stripe->beforePost = function () use ($gym, $paid, $stripe, $subscription): void {
            // The in-place switch reached Stripe first: the subscription now
            // bills the paid plan, and the webhook's "end after this month"
            // lands on it.
            Gym::query()->whereKey($gym->id)->update([
                'gym_package_id' => $paid->id,
                'subscription_status' => 'active',
                'trial_ends_at' => null,
            ]);
            $stripe->stub('GET', '/v1/subscriptions/sub_trial_race', array_merge($subscription, [
                'cancel_at_period_end' => true,
                'metadata' => ['package_id' => (string) $paid->id],
                'items' => ['object' => 'list', 'data' => [['id' => 'si_race', 'object' => 'subscription_item', 'price' => ['id' => 'price_grow', 'object' => 'price']]]],
            ]));
        };

        $this->postEvent([
            'id' => 'evt_trial_race',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_trial_race',
                'object' => 'invoice',
                'subscription' => 'sub_trial_race',
                'amount_paid' => 99,
            ]],
        ])->assertStatus(500);

        // Stripe sends the event again and it is checked afresh.
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $paid->id, (int) $gym->gym_package_id);
        $this->assertNull($gym->trial_ends_at);

        // The paid plan is set back to renew, so it does not end at the
        // period end without the owner knowing.
        $posts = $stripe->requestsFor('POST', '/v1/subscriptions/sub_trial_race');
        $this->assertCount(2, $posts);
        $this->assertContains($posts[0]['params']['cancel_at_period_end'] ?? null, [true, 'true']);
        $this->assertContains($posts[1]['params']['cancel_at_period_end'] ?? null, [false, 'false']);
    }

    #[Test]
    public function a_trial_stop_is_not_undone_when_stripe_still_bills_the_trial(): void
    {
        $trial = $this->trialPackage();
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addWeeks(3),
            'stripe_subscription_id' => 'sub_trial_changed',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');

        // Something else changed the gym here (an admin edit, say), but the
        // subscription is still the trial in Stripe.
        $stripe = new class extends FakeStripeHttpClient
        {
            public ?\Closure $beforePost = null;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                if (strtoupper((string) $method) === 'POST' && $this->beforePost !== null) {
                    ($this->beforePost)();
                }

                return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
            }
        };
        ApiRequestor::setHttpClient($stripe);
        $subscription = $this->trialSubscription('sub_trial_changed', $trial);
        $stripe->stub('GET', '/v1/subscriptions/sub_trial_changed', $subscription);
        $stripe->stub('POST', '/v1/subscriptions/sub_trial_changed', ['cancel_at_period_end' => true] + $subscription);
        $stripe->beforePost = function () use ($gym, $paid, $stripe, $subscription): void {
            Gym::query()->whereKey($gym->id)->update(['gym_package_id' => $paid->id]);
            $stripe->stub('GET', '/v1/subscriptions/sub_trial_changed', ['cancel_at_period_end' => true] + $subscription);
        };

        $this->postEvent([
            'id' => 'evt_trial_changed',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_trial_changed',
                'object' => 'invoice',
                'subscription' => 'sub_trial_changed',
                'amount_paid' => 99,
            ]],
        ])->assertStatus(500);

        $this->assertCount(1, $stripe->requestsFor('POST', '/v1/subscriptions/sub_trial_changed'));
    }

    #[Test]
    public function a_failed_payment_for_a_gym_on_another_node_is_passed_there_and_kept_in_the_admin_failure_list(): void
    {
        [, $client] = $this->cluster();
        $remote = Gym::factory()->create([
            'server_node_id' => $client->id,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_remote_failed',
        ]);

        $this->mock(ClusterSyncJobService::class, function ($mock) use ($client, $remote): void {
            $mock->shouldReceive('dispatchToNodeOrQueue')
                ->once()
                ->withArgs(fn (ServerNode $node, string $eventType, string $endpoint, array $payload): bool => (int) $node->id === (int) $client->id
                    && $payload === ['event_id' => 'evt_remote_failed', 'gym_uuid' => (string) $remote->uuid])
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.', 'idempotency_key' => 'k']);
        });
        // The node that hosts the gym tells its staff.
        $this->mock(GymStaffNotifier::class, fn ($mock) => $mock->shouldNotReceive('send'));

        $this->postEvent($this->failedInvoiceEvent('evt_remote_failed', 'in_remote_failed', 'sub_remote_failed'))->assertOk();

        // The admin's failure list, 30-day count and retry tool read this.
        $this->assertDatabaseHas('stripe_payment_failures', [
            'stripe_event_id' => 'evt_remote_failed',
            'gym_id' => $remote->id,
            'stripe_invoice_id' => 'in_remote_failed',
            'stripe_subscription_id' => 'sub_remote_failed',
            'amount_due_minor' => 4900,
        ]);
        // The status comes back from the hosting node's plan sync.
        $this->assertSame('active', (string) $remote->fresh()->subscription_status);
    }

    #[Test]
    public function a_paid_invoice_for_a_gym_on_another_node_is_passed_there_and_ends_the_skip_on_the_admin_copy(): void
    {
        [, $client] = $this->cluster();
        $remote = Gym::factory()->create([
            'server_node_id' => $client->id,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_remote_paid',
            'settings' => ['billing' => ['skipped' => ['skipped_at' => now()->subMonth()->toIso8601String()]]],
        ]);

        $this->mock(ClusterSyncJobService::class, function ($mock) use ($client): void {
            $mock->shouldReceive('dispatchToNodeOrQueue')
                ->once()
                ->withArgs(fn (ServerNode $node, string $eventType, string $endpoint, array $payload): bool => (int) $node->id === (int) $client->id
                    && ($payload['event_id'] ?? null) === 'evt_remote_paid')
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.', 'idempotency_key' => 'k']);
        });

        $this->postEvent([
            'id' => 'evt_remote_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_remote_paid',
                'object' => 'invoice',
                'subscription' => 'sub_remote_paid',
                'amount_paid' => 4900,
            ]],
        ])->assertOk();

        $settings = $remote->fresh()->settings;
        $this->assertNull(data_get($settings, 'billing.skipped'));
        $this->assertSame('sub_remote_paid', data_get($settings, 'billing.skip_ended_by_stripe.stripe_subscription_id'));
    }

    #[Test]
    public function a_passed_on_invoice_is_written_to_the_gym_the_admin_named_when_the_gym_here_does_not_store_the_subscription(): void
    {
        $gym = $this->clientNodeGym(['subscription_status' => 'past_due', 'stripe_subscription_id' => null]);
        $paid = $this->paidPackage();
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_legacy_paid', [
            'id' => 'evt_legacy_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            // An older subscription: no gym uuid anywhere on the invoice.
            'data' => ['object' => [
                'id' => 'in_legacy_paid',
                'object' => 'invoice',
                'subscription' => 'sub_legacy',
                'amount_paid' => 4900,
            ]],
        ]);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_legacy', [
            'id' => 'sub_legacy',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_id' => '999999', 'package_id' => (string) $paid->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin')->once());

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, [
                'event_id' => 'evt_legacy_paid',
                'gym_uuid' => (string) $gym->uuid,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_passed_on_invoice_is_not_written_to_a_gym_that_is_on_another_subscription(): void
    {
        $gym = $this->clientNodeGym(['subscription_status' => 'active', 'stripe_subscription_id' => 'sub_current']);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_other_failed', $this->failedInvoiceEvent('evt_other_failed', 'in_other_failed', 'sub_other'));
        $this->mock(GymStaffNotifier::class, fn ($mock) => $mock->shouldNotReceive('send'));
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, [
                'event_id' => 'evt_other_failed',
                'gym_uuid' => (string) $gym->uuid,
            ])
            ->assertOk();

        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
        $this->assertDatabaseMissing('stripe_payment_failures', ['stripe_event_id' => 'evt_other_failed']);
    }

    #[Test]
    public function an_event_for_a_node_that_is_down_is_retried_for_about_a_week(): void
    {
        [, $client] = $this->cluster();
        $remote = Gym::factory()->create([
            'server_node_id' => $client->id,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_node_down',
        ]);
        // The node cannot be reached, so the event waits in the retry queue.
        $this->mock(ServerConnector::class, fn ($mock) => $mock->shouldReceive('postToNode')
            ->andThrow(new \RuntimeException('Connection refused')));

        // Stripe is told it arrived, so it will not send it again.
        $this->postEvent($this->failedInvoiceEvent('evt_node_down', 'in_node_down', 'sub_node_down'))->assertOk();

        $job = ClusterSyncJob::query()->where('event_type', 'stripe_platform_event')->sole();
        $this->assertSame(ClusterSyncJob::STATUS_PENDING, $job->status);
        $this->assertSame(['event_id' => 'evt_node_down', 'gym_uuid' => (string) $remote->uuid], array_diff_key($job->payload, ['idempotency_key' => true]));
        $this->assertSame(StripeWebhookController::FORWARD_MAX_ATTEMPTS, (int) $job->max_attempts);
        $this->assertGreaterThan(ClusterSyncJobService::DEFAULT_MAX_ATTEMPTS, (int) $job->max_attempts);

        // Run the queue as cluster:process-sync-jobs does, each time the job
        // is next due, until it gives up.
        $queuedAt = now()->getTimestamp();
        $service = app(ClusterSyncJobService::class);
        $runs = 0;
        while ($job->status !== ClusterSyncJob::STATUS_FAILED && $runs <= StripeWebhookController::FORWARD_MAX_ATTEMPTS) {
            $this->travelTo($job->next_attempt_at ?? now());
            $service->processDueJobs();
            $job->refresh();
            $runs++;
        }
        $this->travelBack();

        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $job->status);
        $this->assertSame(StripeWebhookController::FORWARD_MAX_ATTEMPTS, (int) $job->attempts);
        $this->assertSame(StripeWebhookController::FORWARD_MAX_ATTEMPTS, $runs);
        // The last try comes about a week after Stripe sent the event.
        $secondsUntilLastTry = $job->last_attempt_at->getTimestamp() - $queuedAt;
        $this->assertGreaterThan(6 * 86400, $secondsUntilLastTry);
        $this->assertLessThan(8 * 86400, $secondsUntilLastTry);
    }

    #[Test]
    public function a_late_passed_on_invoice_does_not_change_a_gym_whose_plan_has_ended(): void
    {
        // customer.subscription.deleted has already run: the gym stores no
        // subscription and is cancelled.
        $gym = $this->clientNodeGym(['subscription_status' => 'cancelled', 'stripe_subscription_id' => null]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_old_failed', $this->failedInvoiceEvent('evt_old_failed', 'in_old', 'sub_ended'));
        $this->stripe->stub('GET', '/v1/events/evt_old_paid', [
            'id' => 'evt_old_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_old_paid',
                'object' => 'invoice',
                'subscription' => 'sub_ended',
                'amount_paid' => 4900,
            ]],
        ]);
        // What Stripe says now, if it were asked: the invoice is still open
        // and the subscription has ended.
        $this->stripe->stub('GET', '/v1/invoices/in_old', ['id' => 'in_old', 'object' => 'invoice', 'status' => 'open']);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_ended', [
            'id' => 'sub_ended',
            'object' => 'subscription',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'metadata' => [],
        ]);
        $this->mock(GymStaffNotifier::class, fn ($mock) => $mock->shouldNotReceive('send'));
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        foreach (['evt_old_failed', 'evt_old_paid'] as $eventId) {
            $this->withoutMiddleware(ValidateInternalApiRequest::class)
                ->postJson(StripeWebhookController::FORWARD_ENDPOINT, [
                    'event_id' => $eventId,
                    'gym_uuid' => (string) $gym->uuid,
                ])
                ->assertOk();
        }

        $this->assertSame('cancelled', (string) $gym->fresh()->subscription_status);
        $this->assertDatabaseMissing('stripe_payment_failures', ['stripe_event_id' => 'evt_old_failed']);
    }

    #[Test]
    public function a_created_event_passed_on_again_after_the_plan_ended_leaves_the_gym_cancelled(): void
    {
        $paid = $this->paidPackage();
        // customer.subscription.deleted has already run: the gym stores no
        // subscription, no plan, and is cancelled.
        $gym = $this->clientNodeGym([
            'subscription_status' => 'cancelled',
            'stripe_subscription_id' => null,
            'gym_package_id' => null,
            'trial_ends_at' => null,
        ]);
        $this->stripeConfig();

        // The admin node gave up passing this on weeks ago and sends it again.
        $this->stripe->stub('GET', '/v1/events/evt_created_replayed', array_merge($this->subscriptionEvent('customer.subscription.created', [
            'id' => 'sub_ended_since',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]), ['id' => 'evt_created_replayed', 'created' => now()->subDays(20)->getTimestamp()]));
        $this->stripe->stub('GET', '/v1/subscriptions/sub_ended_since', [
            'id' => 'sub_ended_since',
            'object' => 'subscription',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_created_replayed', $gym)->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNull($gym->gym_package_id);
    }

    #[Test]
    public function a_created_event_passed_on_late_does_not_put_back_an_older_plan_or_clear_a_missed_payment(): void
    {
        $paid = $this->paidPackage();
        $bigger = $this->biggerPackage();
        // Since the event was sent the owner moved up a plan and the latest
        // payment failed.
        $gym = $this->clientNodeGym([
            'subscription_status' => 'past_due',
            'stripe_subscription_id' => 'sub_same_plan',
            'gym_package_id' => $bigger->id,
            'trial_ends_at' => null,
        ]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_created_late', array_merge($this->subscriptionEvent('customer.subscription.created', [
            'id' => 'sub_same_plan',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]), ['id' => 'evt_created_late', 'created' => now()->subDays(3)->getTimestamp()]));
        $this->stripe->stub('GET', '/v1/subscriptions/sub_same_plan', [
            'id' => 'sub_same_plan',
            'object' => 'subscription',
            'status' => 'past_due',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $bigger->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_created_late', $gym)->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('past_due', (string) $gym->subscription_status);
        $this->assertSame((int) $bigger->id, (int) $gym->gym_package_id);
        $this->assertSame('sub_same_plan', (string) $gym->stripe_subscription_id);
    }

    #[Test]
    public function a_new_plan_passed_on_late_is_written_as_stripe_has_it_now(): void
    {
        $paid = $this->paidPackage();
        // A cancelled gym whose owner has subscribed again. The gym was saved
        // after the event was sent, which says nothing about the new plan.
        $gym = $this->clientNodeGym([
            'subscription_status' => 'cancelled',
            'stripe_subscription_id' => null,
            'gym_package_id' => null,
            'trial_ends_at' => null,
        ]);
        $this->stripeConfig();

        // Sent before the first payment went through.
        $this->stripe->stub('GET', '/v1/events/evt_created_again', array_merge($this->subscriptionEvent('customer.subscription.created', [
            'id' => 'sub_again',
            'status' => 'incomplete',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]), ['id' => 'evt_created_again', 'created' => now()->subHours(2)->getTimestamp()]));
        $this->stripe->stub('GET', '/v1/subscriptions/sub_again', [
            'id' => 'sub_again',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addDays(28)->getTimestamp(),
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_created_again', $gym)->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame('sub_again', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $paid->id, (int) $gym->gym_package_id);
        $this->assertNotNull($gym->subscription_ends_at);
    }

    #[Test]
    public function an_older_invoice_paid_late_leaves_a_gym_whose_latest_invoice_is_unpaid_past_due(): void
    {
        $gym = $this->clientNodeGym([
            'subscription_status' => 'past_due',
            'stripe_subscription_id' => 'sub_owing',
            'trial_ends_at' => null,
        ]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_old_invoice_paid', [
            'id' => 'evt_old_invoice_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => now()->subDays(5)->getTimestamp(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_last_month',
                'object' => 'invoice',
                'subscription' => 'sub_owing',
                'amount_paid' => 4900,
            ]],
        ]);
        // This month's invoice is still unpaid.
        $this->stripe->stub('GET', '/v1/subscriptions/sub_owing', [
            'id' => 'sub_owing',
            'object' => 'subscription',
            'status' => 'past_due',
            'cancel_at_period_end' => false,
            'metadata' => [],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_old_invoice_paid', $gym)->assertOk()->assertJson(['success' => true]);

        $this->assertSame('past_due', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function the_first_paid_invoice_of_a_new_plan_counts_before_its_created_event_arrives(): void
    {
        // A cancelled gym that has subscribed again: invoice.paid can arrive
        // before customer.subscription.created stores the new subscription.
        $gym = $this->clientNodeGym([
            'subscription_status' => 'cancelled',
            'stripe_subscription_id' => null,
            'trial_ends_at' => null,
        ]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_new_plan_paid', [
            'id' => 'evt_new_plan_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_new_plan',
                'object' => 'invoice',
                'subscription' => 'sub_new_plan',
                'amount_paid' => 4900,
            ]],
        ]);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_new_plan', [
            'id' => 'sub_new_plan',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'metadata' => [],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_new_plan_paid', $gym)->assertOk()->assertJson(['success' => true]);

        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function passed_on_events_that_arrive_out_of_order_leave_a_gym_that_has_paid_active(): void
    {
        $paid = $this->paidPackage();
        $periodEnd = now()->addDays(20)->startOfSecond();
        // Active here. This node was down for two days while the payment was
        // chased, so it never saw the subscription go unpaid.
        $gym = $this->clientNodeGym([
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_chased',
            'gym_package_id' => $paid->id,
            'subscription_ends_at' => $periodEnd,
            'trial_ends_at' => null,
        ]);
        Gym::query()->whereKey($gym->id)->update(['updated_at' => now()->subDays(3)]);
        $gym->refresh();
        $this->stripeConfig();

        $subscription = fn (string $status): array => [
            'id' => 'sub_chased',
            'object' => 'subscription',
            'status' => $status,
            'cancel_at_period_end' => false,
            'current_period_end' => $periodEnd->getTimestamp(),
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ];
        // Sent two days ago, when the payment failed for the last time.
        $this->stripe->stub('GET', '/v1/events/evt_went_unpaid', [
            'id' => 'evt_went_unpaid',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => now()->subDays(2)->getTimestamp(),
            'livemode' => false,
            'data' => ['object' => $subscription('unpaid')],
        ]);
        // Sent a day later, when the owner paid.
        $this->stripe->stub('GET', '/v1/events/evt_owner_paid', [
            'id' => 'evt_owner_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => now()->subDay()->getTimestamp(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_chased',
                'object' => 'invoice',
                'subscription' => 'sub_chased',
                'amount_paid' => 4900,
            ]],
        ]);
        $this->stripe->stub('GET', '/v1/events/evt_active_again', [
            'id' => 'evt_active_again',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'created' => now()->subDay()->getTimestamp(),
            'livemode' => false,
            'data' => ['object' => $subscription('active')],
        ]);
        // What Stripe says now.
        $this->stripe->stub('GET', '/v1/subscriptions/sub_chased', $subscription('active'));
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        // Each waited in the retry queue on its own schedule, and the two
        // newer ones got through first.
        foreach (['evt_owner_paid', 'evt_active_again', 'evt_went_unpaid'] as $eventId) {
            $this->postForwarded($eventId, $gym)->assertOk()->assertJson(['success' => true]);
        }

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame('sub_chased', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $paid->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function a_passed_on_update_ends_the_plan_here_when_stripe_says_it_has_ended(): void
    {
        $paid = $this->paidPackage();
        $gym = $this->clientNodeGym([
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_ended_meanwhile',
            'gym_package_id' => $paid->id,
            'trial_ends_at' => null,
        ]);
        Gym::query()->whereKey($gym->id)->update(['updated_at' => now()->subDays(3)]);
        $this->stripeConfig();

        // Sent when the owner asked to stop at the end of the month. The
        // month has ended since, and the event saying so has not arrived.
        $this->stripe->stub('GET', '/v1/events/evt_set_to_end', array_merge($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_ended_meanwhile',
            'cancel_at_period_end' => true,
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]), ['id' => 'evt_set_to_end', 'created' => now()->subDays(2)->getTimestamp()]));
        $this->stripe->stub('GET', '/v1/subscriptions/sub_ended_meanwhile', [
            'id' => 'sub_ended_meanwhile',
            'object' => 'subscription',
            'status' => 'canceled',
            'cancel_at_period_end' => true,
            'current_period_end' => now()->subHour()->getTimestamp(),
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_set_to_end', $gym)->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNull($gym->gym_package_id);
    }

    #[Test]
    public function a_passed_on_update_about_an_ended_plan_leaves_a_gym_no_longer_on_it_alone(): void
    {
        $paid = $this->paidPackage();
        // The old plan's end cleared the subscription here, and the gym has
        // since been put on a plan that Stripe does not bill.
        $gym = $this->clientNodeGym([
            'subscription_status' => 'active',
            'stripe_subscription_id' => null,
            'gym_package_id' => $paid->id,
            'trial_ends_at' => null,
        ]);
        Gym::query()->whereKey($gym->id)->update(['updated_at' => now()->subDays(3)]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_old_plan_unpaid', array_merge($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_old_plan',
            'status' => 'unpaid',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]), ['id' => 'evt_old_plan_unpaid', 'created' => now()->subDays(2)->getTimestamp()]));
        $this->stripe->stub('GET', '/v1/subscriptions/sub_old_plan', [
            'id' => 'sub_old_plan',
            'object' => 'subscription',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_old_plan_unpaid', $gym)->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $paid->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function a_passed_on_update_that_waited_in_the_retry_queue_still_writes_stripes_state(): void
    {
        $paid = $this->paidPackage();
        $gym = $this->clientNodeGym([
            'subscription_status' => 'past_due',
            'stripe_subscription_id' => 'sub_queued_update',
            'gym_package_id' => $paid->id,
            'trial_ends_at' => null,
        ]);
        // The failed payment from the same step reached the gym first and
        // wrote it just now. This update waited two days in the retry queue.
        Gym::query()->whereKey($gym->id)->update(['updated_at' => now()]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_queued_unpaid', array_merge($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_queued_update',
            'status' => 'unpaid',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]), ['id' => 'evt_queued_unpaid', 'created' => now()->subDays(2)->getTimestamp()]));
        $this->stripe->stub('GET', '/v1/subscriptions/sub_queued_update', [
            'id' => 'sub_queued_update',
            'object' => 'subscription',
            'status' => 'unpaid',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addDays(5)->getTimestamp(),
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_queued_unpaid', $gym)->assertOk()->assertJson(['success' => true]);

        $this->stripe->assertCalled('GET', '/v1/subscriptions/sub_queued_update');
        $gym->refresh();
        // Past due keeps access; unpaid, which Stripe has now, does not.
        $this->assertSame('unpaid', (string) $gym->subscription_status);
        $this->assertFalse($gym->hasCurrentPlan());
    }

    #[Test]
    public function a_passed_on_sms_top_up_is_credited_before_the_heartbeat_lists_the_gym(): void
    {
        $gym = $this->gymJustPlacedOnThisClientNode();
        $product = $this->smsTopUpProduct();
        $this->stripeConfig();
        $this->stripe->stub('GET', '/v1/events/evt_sms_new_node', $this->smsTopUpEvent('evt_sms_new_node', 'cs_sms_new_node', $gym, $product));
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_sms_new_node', $gym)->assertOk()->assertJson(['success' => true]);

        $addon = GymSmsAddon::query()->where('gym_id', $gym->id)->sole();
        $this->assertSame(1000, (int) $addon->credit_balance_pence);
        $this->assertDatabaseHas('sms_credit_ledger', [
            'gym_sms_addon_id' => $addon->id,
            'type' => 'topup',
            'amount_pence' => 1000,
            'reference' => 'cs_sms_new_node',
        ]);
    }

    #[Test]
    public function a_passed_on_sms_top_up_is_not_credited_when_the_admin_named_another_gym(): void
    {
        $gym = $this->gymJustPlacedOnThisClientNode();
        $other = Gym::factory()->create(['server_node_id' => $gym->server_node_id, 'billing_currency' => 'GBP']);
        $product = $this->smsTopUpProduct();
        $this->stripeConfig();
        $this->stripe->stub('GET', '/v1/events/evt_sms_other_gym', $this->smsTopUpEvent('evt_sms_other_gym', 'cs_sms_other_gym', $gym, $product));
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        $this->postForwarded('evt_sms_other_gym', $other)->assertOk();

        $this->assertNull(GymSmsAddon::query()->whereIn('gym_id', [$gym->id, $other->id])->first());
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function the_forwarded_endpoint_refuses_events_on_the_admin_node(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, ['event_id' => 'evt_on_admin'])
            ->assertStatus(400)
            ->assertJson(['success' => false]);

        $this->stripe->assertNotCalled('GET', '/v1/events/evt_on_admin');
    }

    #[Test]
    public function the_forwarded_endpoint_asks_the_admin_to_try_again_when_stripe_is_not_set_up_here(): void
    {
        $this->clientNodeGym();
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn(['billing_enabled' => false, 'key' => '', 'secret' => '', 'webhook_secret' => '']);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, ['event_id' => 'evt_no_secret'])
            ->assertStatus(503)
            ->assertJson(['success' => false]);
    }

    #[Test]
    public function a_passed_on_event_that_fails_here_is_reported_so_the_admin_tries_again(): void
    {
        $trial = $this->trialPackage();
        $gym = $this->clientNodeGym([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addWeeks(3),
            'stripe_subscription_id' => 'sub_trial_unreachable',
        ]);
        $this->stripeConfig();

        $this->stripe->stub('GET', '/v1/events/evt_trial_unreachable', array_merge($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_trial_unreachable',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $trial->id],
        ]), ['id' => 'evt_trial_unreachable']));
        // Stripe cannot be read back, so the trial cannot be checked.
        $this->stripe->stubError('GET', '/v1/subscriptions/sub_trial_unreachable', ['type' => 'api_error', 'message' => 'Stripe is down'], 500);
        $this->mock(GymBillingSyncService::class, fn ($mock) => $mock->shouldNotReceive('syncToAdmin'));

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, [
                'event_id' => 'evt_trial_unreachable',
                'gym_uuid' => (string) $gym->uuid,
            ])
            ->assertStatus(502)
            ->assertJson(['success' => false]);

        $this->assertSame('trial', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_late_created_event_for_a_subscription_that_has_ended_does_not_replace_the_gyms_current_one(): void
    {
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'gym_package_id' => $paid->id,
            'stripe_subscription_id' => 'sub_live',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/subscriptions/sub_dead', [
            'id' => 'sub_dead',
            'object' => 'subscription',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', [
            'id' => 'sub_dead',
            'status' => 'incomplete',
            'metadata' => ['gym_id' => (string) $gym->id, 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]))->assertOk();

        $gym->refresh();
        $this->assertSame('sub_live', (string) $gym->stripe_subscription_id);
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $paid->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function a_new_subscription_created_after_the_gyms_last_change_is_still_written(): void
    {
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'gym_package_id' => $paid->id,
            'stripe_subscription_id' => 'sub_before',
        ]);
        Gym::query()->whereKey($gym->id)->update(['updated_at' => now()->subHour()]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/subscriptions/sub_after', [
            'id' => 'sub_after',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', [
            'id' => 'sub_after',
            'metadata' => ['gym_id' => (string) $gym->id, 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]))->assertOk();

        $this->assertSame('sub_after', (string) $gym->fresh()->stripe_subscription_id);
    }

    #[Test]
    public function an_update_to_a_subscription_the_gym_has_left_changes_nothing(): void
    {
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'gym_package_id' => $paid->id,
            'stripe_subscription_id' => 'sub_now',
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_before_now',
            'status' => 'past_due',
            'metadata' => ['gym_id' => (string) $gym->id, 'gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $paid->id],
        ]))->assertOk();

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame('sub_now', (string) $gym->stripe_subscription_id);
    }

    #[Test]
    public function a_renewed_trial_seen_in_a_subscription_update_is_left_running_and_support_is_told(): void
    {
        $trial = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_update_months',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_update_months', $this->trialSubscription('sub_trial_update_months', $trial, [
            'start_date' => now()->subMonthsNoOverflow(4)->timestamp,
            'current_period_start' => now()->subDays(3)->timestamp,
        ]));
        Log::spy();

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', [
            'id' => 'sub_trial_update_months',
            'metadata' => ['gym_uuid' => (string) $gym->uuid, 'package_id' => (string) $trial->id],
        ]))->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_update_months');
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'renewed past its first month')
                && (int) ($context['gym_id'] ?? 0) === (int) $gym->id
                && ($context['event_type'] ?? null) === 'customer.subscription.updated')
            ->once();
    }

    #[Test]
    public function a_trial_bought_after_trials_started_ending_is_ended_even_if_it_renewed(): void
    {
        Setting::set(PlatformTrialUsage::TRIAL_STOP_STARTED_SETTING, now()->subMonthsNoOverflow(3)->toIso8601String());
        $trial = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_missed',
        ]);
        config()->set('services.stripe.secret', 'sk_test_platform_hosting');
        // Bought after the change, and renewed because its stop was missed.
        $subscription = $this->trialSubscription('sub_trial_missed', $trial, [
            'start_date' => now()->subMonthsNoOverflow(2)->timestamp,
            'current_period_start' => now()->subDays(5)->timestamp,
        ]);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_missed', $subscription);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_trial_missed', ['cancel_at_period_end' => true] + $subscription);

        $this->postEvent([
            'id' => 'evt_trial_missed_paid',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_trial_missed',
                'object' => 'invoice',
                'subscription' => 'sub_trial_missed',
                'amount_paid' => 99,
            ]],
        ])->assertOk();

        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_trial_missed');
        $this->assertSame('trial', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_gym_on_the_admin_node_row_is_written_here_even_when_this_nodes_uuid_does_not_match_it(): void
    {
        $admin = $this->node('admin-01', true);
        $this->node('client-01', false);
        // The known misconfiguration: this node's uuid resolves to no row.
        config()->set('cluster.node_id', (string) Str::uuid());
        $gym = Gym::factory()->create([
            'server_node_id' => $admin->id,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_on_admin_row',
        ]);
        $this->mock(ClusterSyncJobService::class, fn ($mock) => $mock->shouldNotReceive('dispatchToNodeOrQueue'));
        $this->mock(GymStaffNotifier::class, fn ($mock) => $mock->shouldReceive('send')->once());

        $this->postEvent($this->failedInvoiceEvent('evt_admin_row_failed', 'in_admin_row', 'sub_on_admin_row'))->assertOk();

        $this->assertSame('past_due', (string) $gym->fresh()->subscription_status);
        $this->assertDatabaseHas('stripe_payment_failures', ['stripe_event_id' => 'evt_admin_row_failed', 'gym_id' => $gym->id]);
    }

    #[Test]
    public function an_older_subscription_is_matched_by_the_subscription_id_the_gym_stores(): void
    {
        $this->cluster();
        $gym = Gym::factory()->create(['stripe_subscription_id' => 'sub_stored']);

        $found = PlatformGymLocator::hostedGymForSubscription((object) [
            'id' => 'sub_stored',
            'metadata' => (object) ['gym_id' => '999999'],
        ]);

        $this->assertSame((int) $gym->id, (int) $found?->id);
    }

    #[Test]
    public function an_older_subscription_is_matched_by_gym_id_only_when_its_stripe_customer_is_that_gyms(): void
    {
        $this->cluster();
        $gym = Gym::factory()->create(['stripe_customer_id' => 'cus_this_gym', 'stripe_subscription_id' => null]);

        $matching = PlatformGymLocator::hostedGymForSubscription((object) [
            'id' => 'sub_by_id',
            'customer' => 'cus_this_gym',
            'metadata' => (object) ['gym_id' => (string) $gym->id],
        ]);
        // With another node in the cluster the id alone could be that
        // node's gym, so a different customer is not trusted.
        $otherCustomer = PlatformGymLocator::hostedGymForSubscription((object) [
            'id' => 'sub_by_id',
            'customer' => 'cus_someone_else',
            'metadata' => (object) ['gym_id' => (string) $gym->id],
        ]);

        $this->assertSame((int) $gym->id, (int) $matching?->id);
        $this->assertNull($otherCustomer);
    }


    /**
     * An admin node and one client node, with this node as the admin.
     *
     * @return array{0: ServerNode, 1: ServerNode}
     */
    private function cluster(): array
    {
        $admin = $this->node('admin-01', true);
        $client = $this->node('client-01', false);
        config()->set('cluster.node_id', (string) $admin->uuid);

        return [$admin, $client];
    }

    /**
     * This node as a client node, with a gym it hosts.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function clientNodeGym(array $attributes = []): Gym
    {
        $local = $this->node('client-local', false);
        // How a joined client node knows itself: the runtime settings the
        // cluster sync writes, which win over config.
        Setting::set('cluster.runtime_role', 'client');
        Setting::set('cluster.node_uuid', (string) $local->uuid);

        $gym = Gym::factory()->create(array_merge(['server_node_id' => $local->id], $attributes));
        // A client node only treats a gym as its own once the admin node's
        // heartbeat has said it is hosted here.
        Gym::rememberHostedGymUuidsFromAdmin([(string) $gym->uuid]);

        return $gym;
    }

    /**
     * This node as a client node, with a gym just placed on it: the admin
     * node's last heartbeat answer does not list the gym yet.
     */
    private function gymJustPlacedOnThisClientNode(): Gym
    {
        $local = $this->node('client-local', false);
        Setting::set('cluster.runtime_role', 'client');
        Setting::set('cluster.node_uuid', (string) $local->uuid);

        $gym = Gym::factory()->create(['server_node_id' => $local->id, 'billing_currency' => 'GBP']);
        Gym::rememberHostedGymUuidsFromAdmin([(string) Str::uuid()]);
        $this->assertFalse(Gym::query()->hostedOnThisNode()->whereKey($gym->id)->exists());

        return $gym;
    }

    private function smsTopUpProduct(): SmsTopupProduct
    {
        return SmsTopupProduct::query()->create([
            'name' => 'GBP 10 SMS Credits',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_sms_topup_1000',
            'is_active' => true,
            'display_order' => 1,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function smsTopUpEvent(string $eventId, string $sessionId, Gym $gym, SmsTopupProduct $product): array
    {
        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'customer' => null,
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'gym_uuid' => (string) $gym->uuid,
                    'sms_topup_product_id' => (string) $product->id,
                ],
            ]],
        ];
    }

    private function node(string $name, bool $isAdmin): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-'.$name),
            'api_token_encrypted' => encrypt('token-'.$name),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }

    private function stripeConfig(): void
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_hosting',
            'secret' => 'sk_test_hosting',
            'webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    /**
     * @param  array<string, mixed>  $subscription
     * @return array<string, mixed>
     */
    private function subscriptionEvent(string $type, array $subscription): array
    {
        return [
            'id' => 'evt_'.$type.'_'.($subscription['id'] ?? 'sub'),
            'object' => 'event',
            'type' => $type,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => array_merge([
                'object' => 'subscription',
                'status' => 'active',
                'cancel_at_period_end' => false,
                'current_period_end' => now()->addMonthNoOverflow()->timestamp,
            ], $subscription)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedInvoiceEvent(string $eventId, string $invoiceId, string $subscriptionId): array
    {
        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => 'invoice.payment_failed',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $invoiceId,
                'object' => 'invoice',
                'subscription' => $subscriptionId,
                'customer' => 'cus_platform_hosting',
                'amount_due' => 4900,
                'currency' => 'gbp',
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function trialSubscription(string $subscriptionId, GymPackage $trial, array $overrides = []): array
    {
        return array_merge([
            'id' => $subscriptionId,
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addDays(25)->timestamp,
            'metadata' => ['package_id' => (string) $trial->id],
        ], $overrides);
    }

    private function trialPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);
    }

    private function paidPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
    }

    private function biggerPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'scale',
            'name' => 'Scale',
            'description' => 'Bigger paid package',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_scale',
            'features' => [],
            'limits' => [],
        ]);
    }

    /**
     * The admin node passing an event on to this node, as the retry queue
     * does.
     */
    private function postForwarded(string $eventId, Gym $gym): TestResponse
    {
        return $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(StripeWebhookController::FORWARD_ENDPOINT, [
                'event_id' => $eventId,
                'gym_uuid' => (string) $gym->uuid,
            ]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        return $this->call(
            'POST',
            route('webhooks.stripe'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            ],
            $payload
        );
    }
}
