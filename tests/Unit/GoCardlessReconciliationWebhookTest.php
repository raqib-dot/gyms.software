<?php

namespace Tests\Unit;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessProfileSyncService;
use App\Services\GoCardlessWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * How GoCardless events move local payments, mandates, refunds, checkouts
 * and the gym's connection (the reconciliation part of the partner review).
 */
class GoCardlessReconciliationWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }

    public function test_a_payment_is_only_marked_paid_when_gocardless_confirms_it(): void
    {
        [$membership, $profile] = $this->scenario();
        $payment = $this->pendingPayment($membership, 'PM_CONFIRM_1');

        $this->service()->handleEvents([
            $this->paymentEvent('EV_C1', 'PM_CONFIRM_1', 'created'),
            $this->paymentEvent('EV_C2', 'PM_CONFIRM_1', 'submitted'),
        ]);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('submitted', data_get($payment->fresh()->metadata, 'gocardless_status'));

        $this->service()->handleEvents([
            $this->paymentEvent('EV_C3', 'PM_CONFIRM_1', 'confirmed'),
        ]);

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('confirmed', data_get($payment->fresh()->metadata, 'gocardless_status'));
        $this->assertNotNull($payment->fresh()->processed_at);
        $this->assertNotNull($profile->fresh()->last_successful_payment_at);

        $this->service()->handleEvents([
            $this->paymentEvent('EV_C4', 'PM_CONFIRM_1', 'paid_out', ['payout' => 'PO_1']),
        ]);

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('paid_out', data_get($payment->fresh()->metadata, 'gocardless_status'));
        $this->assertSame('PO_1', data_get($payment->fresh()->metadata, 'gocardless_payout_id'));
    }

    public function test_a_failure_success_plus_will_retry_is_not_treated_as_a_failure(): void
    {
        [$membership] = $this->scenario();
        $payment = $this->pendingPayment($membership, 'PM_RETRY_1');

        $event = $this->paymentEvent('EV_R1', 'PM_RETRY_1', 'failed');
        $event['details'] = [
            'description' => 'Insufficient funds',
            'cause' => 'insufficient_funds',
            'will_attempt_retry' => true,
        ];
        $this->service()->handleEvents([$event]);

        $payment->refresh();
        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->next_retry_at);
        $this->assertTrue((bool) data_get($payment->metadata, 'success_plus_retry_pending'));
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertNull($membership->fresh()->past_due_since ?? null);

        // Success+ ran out of retries: now it is a failure, and the gym's own
        // retry schedule must not charge the member a second round.
        $final = $this->paymentEvent('EV_R2', 'PM_RETRY_1', 'failed');
        $final['details'] = [
            'description' => 'Insufficient funds',
            'cause' => 'insufficient_funds',
            'will_attempt_retry' => false,
        ];
        $this->service()->handleEvents([$final]);

        $payment->refresh();
        $this->assertSame('failed', $payment->status);
        $this->assertFalse($payment->canBeRetried());
        $this->assertNull($payment->next_retry_at);
    }

    public function test_a_late_failure_after_confirmation_marks_the_payment_failed(): void
    {
        [$membership] = $this->scenario();
        $payment = $this->pendingPayment($membership, 'PM_LATE_1');

        $this->service()->handleEvents([
            $this->paymentEvent('EV_L1', 'PM_LATE_1', 'confirmed'),
            $this->paymentEvent('EV_L2', 'PM_LATE_1', 'late_failure'),
        ]);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('failed', data_get($payment->fresh()->metadata, 'gocardless_status'));
    }

    public function test_an_event_whose_handling_fails_is_processed_when_gocardless_retries_it(): void
    {
        [, $profile] = $this->scenario();
        $event = [
            'id' => 'EV_THROWS_1',
            'resource_type' => 'mandates',
            'action' => 'submitted',
            'links' => ['mandate' => 'MD_REVIEW_1'],
        ];

        $failingSync = new class(new GoCardlessClientFactory) extends GoCardlessProfileSyncService {
            public function syncProfile(MemberBillingProfile $profile): void
            {
                throw new RuntimeException('GoCardless unavailable');
            }
        };

        try {
            (new GoCardlessWebhookService(null, $failingSync))->handleEvents([$event]);
            $this->fail('Expected the first delivery to throw.');
        } catch (RuntimeException) {
            // The controller answers 500 and GoCardless redelivers.
        }

        $profile->forceFill(['mandate_status' => 'pending_submission'])->save();
        $this->service()->handleEvents([$event]);

        $this->assertSame('submitted', $profile->fresh()->mandate_status);
    }

    public function test_a_failed_refund_gives_the_payment_its_value_back(): void
    {
        [$membership] = $this->scenario();
        $payment = $this->pendingPayment($membership, 'PM_REFUND_1');
        $payment->forceFill([
            'status' => 'succeeded',
            'processed_at' => now(),
            'refund_amount' => 10.00,
            'refunded_at' => now(),
            'metadata' => [
                'provider_refund_ids' => ['RF_REVIEW_1'],
                'refund_events' => [
                    ['amount' => 10.00, 'provider_refund_id' => 'RF_REVIEW_1', 'reason' => 'Goodwill'],
                ],
            ],
        ])->save();
        $ledgerRow = Payment::factory()->forMembership($membership)->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'RF_REVIEW_1',
            'amount' => -10.00,
            'status' => 'refunded',
            'metadata' => ['refund_entry' => true, 'refund_for_payment_id' => $payment->id],
        ]);

        $this->service()->handleEvents([
            ['id' => 'EV_RF1', 'resource_type' => 'refunds', 'action' => 'created', 'links' => ['refund' => 'RF_REVIEW_1']],
        ]);
        $this->assertSame(10.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame('created', data_get($payment->fresh()->metadata, 'provider_refund_statuses.RF_REVIEW_1'));

        $this->service()->handleEvents([
            ['id' => 'EV_RF2', 'resource_type' => 'refunds', 'action' => 'failed', 'links' => ['refund' => 'RF_REVIEW_1']],
        ]);

        $this->assertSame(0.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('failed', data_get($payment->fresh()->metadata, 'refund_events.0.provider_status'));
        $this->assertSame('failed', $ledgerRow->fresh()->status);
    }

    public function test_a_replaced_mandate_moves_the_member_to_the_new_mandate(): void
    {
        [$membership, $profile] = $this->scenario();

        $this->service()->handleEvents([
            [
                'id' => 'EV_REPLACED_1',
                'resource_type' => 'mandates',
                'action' => 'replaced',
                'links' => ['mandate' => 'MD_REVIEW_1', 'new_mandate' => 'MD_REVIEW_2'],
            ],
        ]);

        $this->assertSame('MD_REVIEW_2', $profile->fresh()->provider_mandate_id);
        $this->assertSame('MD_REVIEW_2', $membership->fresh()->gocardless_mandate_id);
    }

    public function test_a_reinstated_mandate_can_be_charged_again(): void
    {
        [$membership, $profile] = $this->scenario();

        $this->service()->handleEvents([
            ['id' => 'EV_M1', 'resource_type' => 'mandates', 'action' => 'cancelled', 'links' => ['mandate' => 'MD_REVIEW_1']],
        ]);
        $this->assertNull($membership->fresh()->gocardless_mandate_id);
        $this->assertTrue((bool) $profile->fresh()->action_required);

        $this->service()->handleEvents([
            ['id' => 'EV_M2', 'resource_type' => 'mandates', 'action' => 'reinstated', 'links' => ['mandate' => 'MD_REVIEW_1']],
        ]);

        $this->assertSame('active', $profile->fresh()->mandate_status);
        $this->assertFalse((bool) $profile->fresh()->action_required);
        $this->assertSame('MD_REVIEW_1', $membership->fresh()->gocardless_mandate_id);
    }

    public function test_a_blocked_mandate_needs_a_new_payment_method(): void
    {
        [$membership, $profile] = $this->scenario();

        $this->service()->handleEvents([
            ['id' => 'EV_B1', 'resource_type' => 'mandates', 'action' => 'blocked', 'links' => ['mandate' => 'MD_REVIEW_1']],
        ]);

        $this->assertSame('blocked', $profile->fresh()->mandate_status);
        $this->assertTrue((bool) $profile->fresh()->action_required);
        $this->assertNull($membership->fresh()->gocardless_mandate_id);
    }

    public function test_a_fulfilled_billing_request_completes_the_checkout_without_the_redirect(): void
    {
        [$membership] = $this->scenario(withProfile: false);
        $this->connection($membership->gym_id);

        $intent = BillingIntent::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_WEBHOOK_1',
            'provider_flow_id' => 'BRF_WEBHOOK_1',
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeReconciliationClientFactory);

        $this->service()->handleEvents([
            ['id' => 'EV_BRQ_1', 'resource_type' => 'billing_requests', 'action' => 'fulfilled', 'links' => ['billing_request' => 'BRQ_WEBHOOK_1']],
        ]);

        $this->assertSame('completed', $intent->fresh()->status);
        $this->assertSame('MD_WEBHOOK_1', $membership->fresh()->gocardless_mandate_id);
        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'provider_payment_id' => 'PM_WEBHOOK_1',
            'status' => 'pending',
        ]);

        // The member arrives back afterwards: nothing is done twice.
        $this->service()->handleEvents([
            ['id' => 'EV_BRQ_2', 'resource_type' => 'billing_requests', 'action' => 'fulfilled', 'links' => ['billing_request' => 'BRQ_WEBHOOK_1']],
        ]);
        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'PM_WEBHOOK_1')->count());
    }

    public function test_an_instant_bank_payment_confirmed_before_the_redirect_is_caught_up(): void
    {
        [$membership] = $this->scenario(withProfile: false);
        $this->connection($membership->gym_id);

        BillingIntent::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_WEBHOOK_1',
            'provider_flow_id' => 'BRF_WEBHOOK_1',
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeReconciliationClientFactory(paymentStatus: 'confirmed'));

        $this->service()->handleEvents([
            ['id' => 'EV_BRQ_3', 'resource_type' => 'billing_requests', 'action' => 'fulfilled', 'links' => ['billing_request' => 'BRQ_WEBHOOK_1']],
        ]);

        $this->assertDatabaseHas('payments', [
            'provider_payment_id' => 'PM_WEBHOOK_1',
            'status' => 'succeeded',
        ]);
    }

    public function test_a_gym_disconnecting_the_app_revokes_the_connection(): void
    {
        [$membership] = $this->scenario(withProfile: false);
        $connection = $this->connection($membership->gym_id);

        $this->service()->handleEvents([
            ['id' => 'EV_ORG_1', 'resource_type' => 'organisations', 'action' => 'disconnected', 'links' => ['organisation' => 'OR_REVIEW_1']],
        ]);

        $connection->refresh();
        $this->assertSame('revoked', $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertSame('webhook_disconnected', data_get($connection->metadata, 'revoked_reason'));
    }

    public function test_a_creditor_update_refreshes_the_verification_status(): void
    {
        [$membership] = $this->scenario(withProfile: false);
        $connection = $this->connection($membership->gym_id);

        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_REVIEW_1' => Http::response([
                'creditors' => ['id' => 'CR_REVIEW_1', 'verification_status' => 'action_required'],
            ]),
        ]);

        $this->service()->handleEvents([
            ['id' => 'EV_CR_1', 'resource_type' => 'creditors', 'action' => 'updated', 'links' => ['creditor' => 'CR_REVIEW_1']],
        ]);

        $this->assertSame('action_required', data_get($connection->fresh()->metadata, 'creditor_verification_status'));
    }

    public function test_instalment_schedule_and_outbound_payment_events_update_their_status(): void
    {
        [, $profile] = $this->scenario();
        $profile->forceFill([
            'metadata' => [
                'instalment_schedules' => ['IS_REVIEW_1' => ['id' => 'IS_REVIEW_1', 'status' => 'pending']],
                'outbound_payments' => ['OUT_REVIEW_1' => ['id' => 'OUT_REVIEW_1', 'status' => 'pending_approval']],
            ],
        ])->save();

        $this->service()->handleEvents([
            ['id' => 'EV_IS_1', 'resource_type' => 'instalment_schedules', 'action' => 'created', 'links' => ['instalment_schedule' => 'IS_REVIEW_1']],
            ['id' => 'EV_OUT_1', 'resource_type' => 'outbound_payments', 'action' => 'executed', 'links' => ['outbound_payment' => 'OUT_REVIEW_1']],
        ]);

        $this->assertSame('active', data_get($profile->fresh()->metadata, 'instalment_schedules.IS_REVIEW_1.status'));
        $this->assertSame('executed', data_get($profile->fresh()->metadata, 'outbound_payments.OUT_REVIEW_1.status'));

        $this->service()->handleEvents([
            ['id' => 'EV_IS_2', 'resource_type' => 'instalment_schedules', 'action' => 'completed', 'links' => ['instalment_schedule' => 'IS_REVIEW_1']],
        ]);
        $this->assertSame('completed', data_get($profile->fresh()->metadata, 'instalment_schedules.IS_REVIEW_1.status'));
    }

    /**
     * @return array{0: Membership, 1: ?MemberBillingProfile}
     */
    private function scenario(bool $withProfile = true): array
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'auto_renew' => true,
            'gocardless_mandate_id' => $withProfile ? 'MD_REVIEW_1' : null,
        ]);

        $profile = $withProfile
            ? MemberBillingProfile::query()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'provider' => 'gocardless',
                'payment_mode' => 'direct_debit',
                'provider_customer_id' => 'CU_REVIEW_1',
                'provider_mandate_id' => 'MD_REVIEW_1',
                'mandate_status' => 'active',
            ])
            : null;

        return [$membership, $profile];
    }

    private function connection(int $gymId): GymPaymentConnection
    {
        return GymPaymentConnection::query()->create([
            'gym_id' => $gymId,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_organisation_id' => 'OR_REVIEW_1',
            'provider_creditor_id' => 'CR_REVIEW_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function pendingPayment(Membership $membership, string $providerPaymentId): Payment
    {
        return Payment::factory()->forMembership($membership)->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => $providerPaymentId,
            'provider_mandate_id' => 'MD_REVIEW_1',
            'amount' => 49.99,
            'status' => 'pending',
            'processed_at' => null,
            'is_recurring' => true,
        ]);
    }

    /**
     * @param array<string, string> $extraLinks
     * @return array<string, mixed>
     */
    private function paymentEvent(string $id, string $paymentId, string $action, array $extraLinks = []): array
    {
        return [
            'id' => $id,
            'resource_type' => 'payments',
            'action' => $action,
            'links' => array_merge(['payment' => $paymentId, 'mandate' => 'MD_REVIEW_1'], $extraLinks),
            'details' => ['description' => ucfirst(str_replace('_', ' ', $action))],
        ];
    }

    private function service(): GoCardlessWebhookService
    {
        return new GoCardlessWebhookService(null, new class(new GoCardlessClientFactory) extends GoCardlessProfileSyncService {
            public function syncProfile(MemberBillingProfile $profile): void
            {
                // No provider round-trip in these tests.
            }
        });
    }
}

class FakeReconciliationClientFactory extends GoCardlessClientFactory
{
    public function __construct(private readonly string $paymentStatus = 'pending_submission') {}

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        $paymentStatus = $this->paymentStatus;

        return new class($paymentStatus) {
            public function __construct(private readonly string $paymentStatus) {}

            public function billingRequests(): object
            {
                return new class {
                    public function get(string $id): object
                    {
                        return (object) [
                            'id' => $id,
                            'status' => 'fulfilled',
                            'links' => (object) [
                                'customer' => 'CU_WEBHOOK_1',
                                'mandate_request_mandate' => 'MD_WEBHOOK_1',
                                'payment_request_payment' => 'PM_WEBHOOK_1',
                            ],
                        ];
                    }
                };
            }

            public function mandates(): object
            {
                return new class {
                    public function get(string $id): object
                    {
                        return (object) ['id' => $id, 'status' => 'pending_submission'];
                    }
                };
            }

            public function payments(): object
            {
                return new class($this->paymentStatus) {
                    public function __construct(private readonly string $status) {}

                    public function get(string $id): object
                    {
                        return (object) ['id' => $id, 'status' => $this->status];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'SB_WEBHOOK_1',
                            'status' => 'active',
                            'next_payment_date' => now()->addMonth()->toDateString(),
                        ];
                    }
                };
            }
        };
    }
}
