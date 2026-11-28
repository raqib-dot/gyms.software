<?php

namespace Tests\Feature\Gym;

use App\Models\Gym;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesGoCardlessMemberProfiles;
use Tests\Support\FakeGoCardlessMemberClientFactory;
use Tests\TestCase;

class GoCardlessOutboundPaymentsTest extends TestCase
{
    use CreatesGoCardlessMemberProfiles;
    use RefreshDatabase;

    private FakeGoCardlessMemberClientFactory $gocardless;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gocardless.outbound_payments_enabled' => true]);

        $this->gocardless = new FakeGoCardlessMemberClientFactory;
        $this->app->instance(GoCardlessClientFactory::class, $this->gocardless);
    }

    public function test_owner_sends_money_to_the_bank_account_on_the_members_mandate(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();

        $response = $this->actingAs($owner)->postJson(
            route('gym.payments.gocardless-members.outbound-payments.store', $profile),
            ['amount' => '25.00', 'description' => 'Overpayment returned', 'reference' => 'FLEX REFUND'],
        );

        $response->assertOk();
        $this->assertSame([(string) $profile->provider_mandate_id], $this->gocardless->calls['mandates.get'] ?? []);

        $params = $this->gocardless->calls['outbound_payments.create'][0]['params'] ?? [];
        $this->assertSame(2500, $params['amount']);
        $this->assertSame('Overpayment returned', $params['description']);
        $this->assertSame('FLEX REFUND', $params['reference']);
        $this->assertSame('BA_MEMBER_1', $params['links']['recipient_bank_account']);
        $this->assertSame('CR_TEST_1', $params['links']['creditor']);

        $entry = $profile->fresh()->metadata['outbound_payments']['OUT_TEST_1'] ?? null;
        $this->assertIsArray($entry);
        $this->assertSame('OUT_TEST_1', $entry['id']);
        $this->assertSame('pending_approval', $entry['status']);
        $this->assertSame(2500, $entry['amount_minor']);
        $this->assertSame('GBP', $entry['currency']);
        $this->assertSame('Overpayment returned', $entry['description']);
        $this->assertSame('FLEX REFUND', $entry['reference']);
        $this->assertSame($owner->id, $entry['created_by_user_id']);
        $this->assertSame('Olivia Owner', $entry['created_by_name']);
        $this->assertNull($entry['status_reason']);

        $row = $response->json('payload.outbound_payments.0');
        $this->assertSame('£25.00', $row['amount']);
        $this->assertSame('Awaiting approval', $row['status']['label']);
        $this->assertTrue($row['awaiting_approval']);
        $this->assertTrue($row['can_cancel']);
        $this->assertTrue($response->json('payload.actions.outbound.enabled'));
    }

    public function test_sending_money_is_off_when_the_platform_toggle_is_off(): void
    {
        config(['services.gocardless.outbound_payments_enabled' => false]);
        [$owner, $profile] = $this->createGoCardlessMember();

        $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.outbound-payments.store', $profile), [
                'amount' => '25.00',
                'description' => 'Overpayment returned',
            ])
            ->assertStatus(422);

        $this->assertSame([], $this->gocardless->calls);
        $this->assertArrayNotHasKey('outbound_payments', (array) $profile->fresh()->metadata);

        $payload = $this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->assertOk()
            ->json('payload');

        $this->assertFalse($payload['actions']['outbound']['enabled']);
        $this->assertFalse($payload['actions']['outbound']['can_send']);
    }

    public function test_a_gym_in_another_currency_cannot_send_money(): void
    {
        // Send money always goes out as a GBP Faster Payment. At a EUR gym
        // "50" typed under a euro sign went out as 50 pounds.
        [$owner, $profile] = $this->createGoCardlessMember();
        Gym::query()->whereKey($profile->gym_id)->update(['currency' => 'EUR']);
        $this->gocardless->mandateScheme = 'bacs';

        $response = $this->actingAs($owner)->postJson(
            route('gym.payments.gocardless-members.outbound-payments.store', $profile),
            ['amount' => '50.00', 'description' => 'Overpayment returned'],
        );

        $response->assertStatus(422);
        $this->assertStringContainsString('EUR', (string) $response->json('message'));
        $this->assertStringContainsString('Nothing was sent', (string) $response->json('message'));
        $this->assertArrayNotHasKey('outbound_payments.create', $this->gocardless->calls);
        $this->assertArrayNotHasKey('outbound_payments', (array) $profile->fresh()->metadata);

        $outbound = $this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->assertOk()
            ->json('payload.actions.outbound');

        $this->assertTrue($outbound['enabled']);
        $this->assertFalse($outbound['can_send']);
        $this->assertStringContainsString('EUR', (string) $outbound['blocked_reason']);
    }

    public function test_money_is_not_sent_to_a_mandate_outside_the_uk(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();
        $this->gocardless->mandateScheme = 'sepa_core';

        $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.outbound-payments.store', $profile), [
                'amount' => '50.00',
                'description' => 'Overpayment returned',
            ])
            ->assertStatus(422);

        $this->assertArrayNotHasKey('outbound_payments.create', $this->gocardless->calls);
        $this->assertArrayNotHasKey('outbound_payments', (array) $profile->fresh()->metadata);
    }

    public function test_a_payment_sent_in_pounds_is_listed_in_pounds_at_a_gym_in_another_currency(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember([
            'metadata' => ['outbound_payments' => [
                'OUT_GBP' => $this->storedOutbound('OUT_GBP', 'executed'),
            ]],
        ]);
        Gym::query()->whereKey($profile->gym_id)->update(['currency' => 'EUR']);

        $row = $this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->assertOk()
            ->json('payload.outbound_payments.0');

        $this->assertSame('£10.00', $row['amount']);
    }

    public function test_the_bank_reference_is_limited_to_eighteen_characters(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();

        $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.outbound-payments.store', $profile), [
                'amount' => '25.00',
                'description' => 'Overpayment returned',
                'reference' => str_repeat('A', 19),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reference');

        $this->assertSame([], $this->gocardless->calls);
    }

    public function test_a_pending_payment_can_be_cancelled_but_a_sent_one_cannot(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember([
            'metadata' => ['outbound_payments' => [
                'OUT_PENDING' => $this->storedOutbound('OUT_PENDING', 'pending_approval'),
                'OUT_SENT' => $this->storedOutbound('OUT_SENT', 'executed'),
            ]],
        ]);

        $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.outbound-payments.cancel', ['profile' => $profile, 'outbound' => 'OUT_PENDING']))
            ->assertOk();

        $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.outbound-payments.cancel', ['profile' => $profile, 'outbound' => 'OUT_SENT']))
            ->assertStatus(422);

        $this->assertSame(['OUT_PENDING'], $this->gocardless->calls['outbound_payments.cancel'] ?? []);
        $stored = $profile->fresh()->metadata['outbound_payments'];
        $this->assertSame('cancelled', $stored['OUT_PENDING']['status']);
        $this->assertSame('executed', $stored['OUT_SENT']['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedOutbound(string $id, string $status): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'amount_minor' => 1000,
            'currency' => 'GBP',
            'description' => 'Earlier payment',
            'reference' => null,
            'created_at' => now()->subDay()->toIso8601String(),
            'updated_at' => now()->subDay()->toIso8601String(),
            'created_by_user_id' => 1,
            'created_by_name' => 'Olivia Owner',
            'status_reason' => null,
        ];
    }
}
