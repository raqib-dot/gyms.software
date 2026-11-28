<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ReadsPaymentsPayload;
use Tests\TestCase;

class PaymentsLedgerRefundsTest extends TestCase
{
    use RefreshDatabase, ReadsPaymentsPayload;

    public function test_owner_can_open_payment_detail_screen_from_ledger(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $indexResponse = $this->actingAs($owner)->get(route('payments.index'));
        $indexResponse->assertOk();

        $row = $this->paymentRow($this->paymentsPayload($indexResponse), $payment->payment_reference);
        $this->assertNotNull($row, 'The payment was missing from the ledger.');
        $this->assertSame(route('payments.show', $payment), $row['urls']['view']);

        $showResponse = $this->actingAs($owner)->get(route('payments.show', $payment));
        $showResponse->assertOk();

        $detail = $this->paymentDetailPayload($showResponse);
        $this->assertSame($payment->payment_reference, $detail['meta']['reference']);
        $this->assertSame('GoCardless', $detail['meta']['provider']);
        $this->assertTrue($detail['refund']['can'], 'The owner should be offered the refund form.');
        $this->assertSame(49.99, $detail['refund']['available']);
        $this->assertSame(route('payments.refund', $payment), $detail['routes']['refund']);
        $this->assertSame(route('payments.receipt', $payment), $detail['routes']['receipt']);
        $this->assertNotEmpty($detail['timeline']);
    }

    public function test_refund_from_detail_screen_returns_json_payload_when_asked(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $fakeService = new class extends GoCardlessService {
            public function refundGymPayment(\App\Models\Gym $gym, string $paymentId, float $amount, ?float $totalRefundedIncludingThis = null, ?string $idempotencyKey = null, array $metadata = []): array
            {
                return [
                    'success' => true,
                    'refund_id' => 'RF_LEDGER_JSON_1',
                ];
            }
        };

        $this->app->instance(GoCardlessService::class, $fakeService);

        $response = $this->actingAs($owner)->postJson(route('payments.refund', $payment), [
            'amount' => '10.00',
            'reason' => 'Requested by member',
        ]);

        $response->assertOk();
        $response->assertJsonPath('payload.meta.reference', $payment->payment_reference);
        $this->assertSame(39.99, $response->json('payload.refund.available'));
        $this->assertCount(1, $response->json('payload.refund_entries'));
    }

    public function test_owner_can_save_and_clear_the_internal_note(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $response = $this->actingAs($owner)->postJson(route('payments.note', $payment), [
            'note' => 'Chased the member about the failed mandate.',
        ]);

        $response->assertOk();
        $this->assertSame(
            'Chased the member about the failed mandate.',
            $response->json('payload.note.text')
        );
        $this->assertSame(
            'Chased the member about the failed mandate.',
            (string) $payment->fresh()->notes
        );

        $cleared = $this->actingAs($owner)->postJson(route('payments.note', $payment), ['note' => '']);
        $cleared->assertOk();
        $this->assertNull($payment->fresh()->notes);
    }

    public function test_trainer_cannot_edit_the_internal_note(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $owner->gym_id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($trainer)
            ->postJson(route('payments.note', $payment), ['note' => 'Nope'])
            ->assertForbidden();
    }

    public function test_receipt_screen_renders_for_the_payment(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $response = $this->actingAs($owner)->get(route('payments.receipt', $payment));

        $response->assertOk();
        $response->assertSeeText($payment->payment_reference);
        $response->assertSeeText('Direct Debit');
    }

    public function test_owner_refund_from_payment_detail_creates_refund_ledger_entry_and_updates_original_note(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $fakeService = new class extends GoCardlessService {
            public array $refundCalls = [];

            public function refundGymPayment(\App\Models\Gym $gym, string $paymentId, float $amount, ?float $totalRefundedIncludingThis = null, ?string $idempotencyKey = null, array $metadata = []): array
            {
                $this->refundCalls[] = [
                    'gym_id' => $gym->id,
                    'payment_id' => $paymentId,
                    'amount' => $amount,
                ];

                return [
                    'success' => true,
                    'refund_id' => 'RF_LEDGER_1',
                ];
            }
        };

        $this->app->instance(GoCardlessService::class, $fakeService);

        $response = $this->actingAs($owner)->post(route('payments.refund', $payment), [
            'amount' => '12.50',
            'reason' => 'Customer requested refund',
        ]);

        $response->assertRedirect(route('payments.show', $payment));
        $response->assertSessionHas('success');

        $payment->refresh();

        $this->assertSame(12.5, (float) $payment->refund_amount);
        $this->assertSame('Customer requested refund', (string) $payment->refund_reason);
        $this->assertContains('RF_LEDGER_1', (array) data_get($payment->metadata, 'provider_refund_ids', []));

        $notes = (array) data_get($payment->metadata, 'refund_notes', []);
        $this->assertNotEmpty($notes);
        $this->assertStringContainsString('Customer requested refund', (string) ($notes[0] ?? ''));
        $this->assertStringContainsString('RF_LEDGER_1', (string) ($notes[0] ?? ''));

        $refundEntry = Payment::query()
            ->where('gym_id', $payment->gym_id)
            ->where('metadata->refund_entry', true)
            ->where('metadata->refund_for_payment_id', $payment->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($refundEntry);
        $this->assertSame(-12.5, (float) $refundEntry->amount);
        $this->assertSame('refunded', (string) $refundEntry->status);
        $this->assertSame('Customer requested refund', (string) $refundEntry->refund_reason);
        $this->assertSame('RF_LEDGER_1', (string) data_get($refundEntry->metadata, 'provider_refund_id'));
    }

    public function test_gym_admin_can_refund_from_payment_detail_screen(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $admin = User::factory()->create([
            'gym_id' => $owner->gym_id,
            'role' => 'gym_admin',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $fakeService = new class extends GoCardlessService {
            public function refundGymPayment(\App\Models\Gym $gym, string $paymentId, float $amount, ?float $totalRefundedIncludingThis = null, ?string $idempotencyKey = null, array $metadata = []): array
            {
                return [
                    'success' => true,
                    'refund_id' => 'RF_LEDGER_ADMIN_1',
                ];
            }
        };

        $this->app->instance(GoCardlessService::class, $fakeService);

        $response = $this->actingAs($admin)->post(route('payments.refund', $payment), [
            'amount' => '8.00',
            'reason' => 'Admin approved refund',
        ]);

        $response->assertRedirect(route('payments.show', $payment));
        $response->assertSessionHas('success');
    }

    public function test_trainer_cannot_refund_from_payment_detail_screen(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $owner->gym_id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($trainer)->post(route('payments.refund', $payment), [
            'amount' => '5.00',
            'reason' => 'Not allowed',
        ]);

        $response->assertForbidden();
    }

    public function test_owner_refund_from_payment_detail_shows_specific_error_when_provider_payment_id_is_missing(): void
    {
        [$owner, $payment] = $this->createGoCardlessPaymentScenario();

        $payment->update([
            'provider_payment_id' => null,
        ]);

        $response = $this->actingAs($owner)->post(route('payments.refund', $payment), [
            'amount' => '10.00',
            'reason' => 'Customer requested refund',
        ]);

        $response->assertRedirect(route('payments.show', $payment));
        $response->assertSessionHas(
            'error',
            'Refund failed: GoCardless refund is blocked: this payment is missing its GoCardless payment reference.'
        );
    }

    /**
     * @return array{0: User, 1: Payment}
     */
    private function createGoCardlessPaymentScenario(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'payments-ledger-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Payments Ledger Package',
            'description' => 'Billing-enabled package for payment ledger tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Ledger Fitness',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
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
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
        ]);

        $payment = Payment::factory()->forMembership($membership)->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'payment_reference' => 'PAY-GC-LEDGER-001',
            'provider_payment_id' => 'PM_LEDGER_1',
            'status' => 'succeeded',
            'processed_at' => now()->subDay(),
            'amount' => 49.99,
            'refund_amount' => 0,
            'metadata' => [],
        ]);

        return [$owner, $payment];
    }
}
