<?php

namespace Tests\Feature\Webhooks;

use App\Models\AuditLog;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoCardlessBillingWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'services.gocardless.webhook_secret' => 'whsec_test_123',
            'services.gocardless.webhook_secret_sandbox' => '',
            'services.gocardless.webhook_secret_live' => '',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_completed_billing_request_flow_updates_intent_and_membership(): void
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
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'auto_renew' => true,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_RETURN_1',
            'provider_flow_id' => 'BRF_RETURN_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'member_portal',
            ],
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeGoCardlessReturnClientFactory);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid);

        $response->assertRedirect('/member/billing');
        $this->assertSame('completed', $intent->fresh()->status);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertSame('MD_RETURN_1', $membership->fresh()->gocardless_mandate_id);
        $this->assertSame('SB_RETURN_1', $membership->fresh()->gocardless_subscription_id);
    }

    public function test_staff_purchase_return_creates_membership_and_redirects_back_to_staff_membership_show(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'is_active' => true,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'approved_at' => now(),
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
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_2',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'staff_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_RETURN_2',
            'provider_flow_id' => 'BRF_RETURN_2',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'staff_portal',
            ],
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeGoCardlessReturnClientFactory);

        $response = $this->actingAs($owner)->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid);

        $intent->refresh();
        $membership = Membership::query()->findOrFail($intent->membership_id);

        $response->assertRedirect(route('memberships.show', $membership, false));
        $this->assertSame('completed', $intent->status);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame($plan->id, $membership->membership_plan_id);
        $this->assertSame('MD_RETURN_1', $membership->gocardless_mandate_id);
        // Authorised is not paid: the first payment waits for payments.confirmed.
        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_RETURN_1',
            'status' => 'pending',
        ]);
        $this->assertSame('pending_submission', MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->value('mandate_status'));
    }

    public function test_payment_confirmed_webhook_marks_the_payment_as_succeeded(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_TEST_1',
            'provider_mandate_id' => 'MD_TEST_1',
            'status' => 'pending',
        ]);

        $payload = [
            'events' => [
                [
                    'id' => 'EV_PAY_CONFIRMED_1',
                    'resource_type' => 'payments',
                    'action' => 'confirmed',
                    'links' => [
                        'payment' => 'PM_TEST_1',
                        'mandate' => 'MD_TEST_1',
                    ],
                    'details' => [
                        'description' => 'Payment confirmed',
                    ],
                ],
            ],
        ];

        $response = $this->postJson(
            '/api/webhooks/gocardless',
            $payload,
            [
                'Webhook-Signature' => $this->signWebhookPayload($payload),
            ]
        );

        $response->assertOk();
        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->processed_at);
    }

    public function test_webhook_accepts_sandbox_specific_secret_and_logs_verification_details(): void
    {
        config([
            'services.gocardless.webhook_secret' => '',
            'services.gocardless.webhook_secret_sandbox' => 'whsec_sandbox_only',
            'services.gocardless.webhook_secret_live' => 'whsec_live_only',
        ]);

        $payload = [
            'events' => [
                [
                    'id' => 'EV_PAY_CONFIRMED_2',
                    'resource_type' => 'payments',
                    'action' => 'confirmed',
                    'links' => [
                        'payment' => 'PM_UNKNOWN',
                    ],
                ],
            ],
        ];

        $response = $this->postJson(
            '/api/webhooks/gocardless',
            $payload,
            [
                'Origin' => 'https://api-sandbox.gocardless.com',
                'Webhook-Signature' => $this->signWebhookPayload($payload, 'whsec_sandbox_only'),
            ]
        );

        $response->assertOk();

        $log = AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('verified', data_get($log->new_values, 'verification_status'));
        $this->assertSame('sandbox', data_get($log->new_values, 'environment_hint'));
        $this->assertSame('services.gocardless.webhook_secret_sandbox', data_get($log->new_values, 'matched_secret_key'));
        $this->assertSame(200, data_get($log->new_values, 'response_status'));
        $this->assertSame('services.gocardless.webhook_secret_sandbox', data_get($log->new_values, 'diagnostics.expected_secret_key'));
        $this->assertTrue((bool) data_get($log->new_values, 'diagnostics.expected_secret_configured'));
    }

    public function test_invalid_signature_is_logged_with_context(): void
    {
        config([
            'services.gocardless.webhook_secret' => 'whsec_known',
        ]);

        $payload = [
            'events' => [
                [
                    'id' => 'EV_INVALID_1',
                    'resource_type' => 'payments',
                    'action' => 'confirmed',
                    'links' => [
                        'payment' => 'PM_INVALID_1',
                    ],
                ],
            ],
            'meta' => [
                'webhook_id' => 'WB_INVALID_1',
            ],
        ];

        $response = $this->postJson(
            '/api/webhooks/gocardless',
            $payload,
            [
                'Origin' => 'https://api-sandbox.gocardless.com',
                'Webhook-Signature' => 'invalid',
            ]
        );

        $response->assertStatus(401);

        $log = AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('invalid_signature', data_get($log->new_values, 'verification_status'));
        $this->assertSame('sandbox', data_get($log->new_values, 'environment_hint'));
        $this->assertSame(401, data_get($log->new_values, 'response_status'));
        $this->assertSame('WB_INVALID_1', data_get($log->new_values, 'webhook_id'));
        $this->assertSame(['EV_INVALID_1'], data_get($log->new_values, 'event_ids'));
        $this->assertSame('services.gocardless.webhook_secret_sandbox', data_get($log->new_values, 'diagnostics.expected_secret_key'));
        $this->assertFalse((bool) data_get($log->new_values, 'diagnostics.expected_secret_configured'));
        $this->assertSame(['services.gocardless.webhook_secret'], data_get($log->new_values, 'diagnostics.candidate_secret_keys'));
        $this->assertSame(1, data_get($log->new_values, 'diagnostics.candidate_secret_count'));
    }

    private function signWebhookPayload(array $payload, ?string $secret = null): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac(
            'sha256',
            $json ?: '{}',
            $secret !== null ? $secret : (string) config('services.gocardless.webhook_secret')
        );
    }
}

class FakeGoCardlessReturnClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class {
            public function billingRequests(): object
            {
                return new class {
                    public function get(string $billingRequestId): object
                    {
                        return (object) [
                            'id' => $billingRequestId,
                            'status' => 'fulfilled',
                            'links' => (object) [
                                'customer' => 'CU_RETURN_1',
                                'mandate_request_mandate' => 'MD_RETURN_1',
                                'payment_request_payment' => 'PM_RETURN_1',
                            ],
                        ];
                    }
                };
            }

            public function mandates(): object
            {
                return new class {
                    public function get(string $mandateId): object
                    {
                        return (object) ['id' => $mandateId, 'status' => 'pending_submission'];
                    }
                };
            }

            public function payments(): object
            {
                return new class {
                    public function get(string $paymentId): object
                    {
                        return (object) ['id' => $paymentId, 'status' => 'pending_submission'];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'SB_RETURN_1',
                            'status' => 'active',
                            'next_payment_date' => now()->addMonth()->toDateString(),
                        ];
                    }
                };
            }
        };
    }
}
