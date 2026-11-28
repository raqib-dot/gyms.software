<?php

namespace Tests\Feature\Gym;

use App\Models\MemberBillingProfile;
use App\Models\Payment;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessMembersPayload;
use App\Services\PaymentDetailPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesGoCardlessMemberProfiles;
use Tests\Support\FakeGoCardlessMemberClientFactory;
use Tests\TestCase;

class GoCardlessStatusDisplayTest extends TestCase
{
    use CreatesGoCardlessMemberProfiles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(GoCardlessClientFactory::class, new FakeGoCardlessMemberClientFactory);
    }

    public function test_member_payment_rows_show_the_gocardless_status_next_to_ours(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();

        $submitted = $this->payment($profile, 'GC-SUBMITTED', 'pending', ['gocardless_status' => 'submitted']);
        $paidOut = $this->payment($profile, 'GC-PAIDOUT', 'succeeded', ['gocardless_status' => 'paid_out', 'gocardless_payout_id' => 'PO_1']);
        $retrying = $this->payment($profile, 'GC-RETRY', 'pending', ['gocardless_status' => 'failed', 'success_plus_retry_pending' => true]);
        $unknown = $this->payment($profile, 'GC-UNKNOWN', 'pending', []);

        $rows = collect($this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->assertOk()
            ->json('payload.payments.rows'))
            ->keyBy('id');

        $this->assertSame('Submitted to the bank', $rows[$submitted->id]['gocardless_status']['label']);
        $this->assertSame('Pending', $rows[$submitted->id]['status']['label']);
        $this->assertSame('Paid out', $rows[$paidOut->id]['gocardless_status']['label']);
        $this->assertSame('Retrying with Success+', $rows[$retrying->id]['gocardless_status']['label']);
        $this->assertNull($rows[$unknown->id]['gocardless_status']);
    }

    public function test_mandate_statuses_have_human_labels_on_the_member_and_list_pages(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();

        $expected = [
            'pending_submission' => 'Pending submission',
            'submitted' => 'Submitted to the bank',
            'active' => 'Active',
            'cancelled' => 'Cancelled',
            'failed' => 'Failed',
            'expired' => 'Expired',
            'blocked' => 'Blocked',
            'consumed' => 'Used up',
            'suspended_by_payer' => 'Suspended by payer',
        ];

        foreach ($expected as $status => $label) {
            $profile->forceFill(['mandate_status' => $status])->save();

            $payload = $this->actingAs($owner)
                ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
                ->assertOk()
                ->json('payload');

            $this->assertSame($label, $payload['details']['mandate_status']['label'], $status);
            $this->assertSame($label, collect($payload['cards'])->firstWhere('key', 'mandate')['value'], $status);

            $listRow = collect(app(GoCardlessMembersPayload::class)->build($owner, [])['rows'])->firstWhere('id', $profile->id);
            $this->assertSame($label, $listRow['mandate']['label'], $status);
        }

        // A mandate that can no longer collect cannot be cancelled or carry a plan.
        $profile->forceFill(['mandate_status' => 'blocked'])->save();
        $payload = $this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->json('payload');
        $this->assertFalse($payload['actions']['mandate']['can_cancel']);
        $this->assertFalse($payload['actions']['instalments']['can_create']);
        $this->assertSame('bad', $payload['risk']['tone']);
    }

    public function test_payment_detail_page_shows_the_gocardless_status_and_refund_statuses(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();

        $payment = $this->payment($profile, 'GC-DETAIL', 'succeeded', [
            'gocardless_status' => 'paid_out',
            'gocardless_status_at' => '2026-09-20T10:00:00Z',
            'gocardless_payout_id' => 'PO_123',
            'provider_instalment_schedule_id' => 'IS_9',
            'provider_refund_statuses' => ['RF_1' => 'refund_settled', 'RF_2' => 'failed'],
            'refund_events' => [
                ['at' => '2026-09-21T09:00:00Z', 'amount' => 5.0, 'provider_refund_id' => 'RF_1', 'provider_status' => 'refund_settled'],
            ],
        ]);

        $gocardless = app(PaymentDetailPayload::class)->build($owner, $payment)['overview']['gocardless'];

        $this->assertSame('Paid out', $gocardless['status']['label']);
        $this->assertSame('good', $gocardless['status']['tone']);
        $this->assertSame('PO_123', $gocardless['payout_id']);
        $this->assertSame('IS_9', $gocardless['instalment_schedule_id']);
        $this->assertFalse($gocardless['success_plus_retry']);

        $refunds = collect($gocardless['refunds'])->keyBy('id');
        $this->assertSame('Settled', $refunds['RF_1']['status']['label']);
        $this->assertSame('£5.00', $refunds['RF_1']['amount']);
        $this->assertSame('Failed', $refunds['RF_2']['status']['label']);

        $stripe = $this->payment($profile, 'ST-1', 'succeeded', [], 'stripe');
        $this->assertNull(app(PaymentDetailPayload::class)->build($owner, $stripe)['overview']['gocardless']);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function payment(MemberBillingProfile $profile, string $reference, string $status, array $metadata, string $provider = 'gocardless'): Payment
    {
        return Payment::factory()->create([
            'gym_id' => $profile->gym_id,
            'user_id' => $profile->user_id,
            'payment_reference' => $reference,
            'payment_provider' => $provider,
            'payment_method' => $provider === 'gocardless' ? 'direct_debit' : 'card',
            'status' => $status,
            'amount' => 20,
            'processed_at' => $status === 'succeeded' ? now()->subDay() : null,
            'metadata' => $metadata,
        ]);
    }
}
