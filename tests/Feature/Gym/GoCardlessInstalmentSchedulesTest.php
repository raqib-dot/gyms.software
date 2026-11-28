<?php

namespace Tests\Feature\Gym;

use App\Models\Gym;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessInstalmentScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\CreatesGoCardlessMemberProfiles;
use Tests\Support\FakeGoCardlessMemberClientFactory;
use Tests\TestCase;

class GoCardlessInstalmentSchedulesTest extends TestCase
{
    use CreatesGoCardlessMemberProfiles;
    use RefreshDatabase;

    private FakeGoCardlessMemberClientFactory $gocardless;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gocardless.success_plus_enabled' => false,
            'services.gocardless.app_fees_enabled' => false,
        ]);

        $this->gocardless = new FakeGoCardlessMemberClientFactory;
        $this->app->instance(GoCardlessClientFactory::class, $this->gocardless);
    }

    public function test_amounts_are_split_so_they_add_up_to_the_total_with_the_remainder_first(): void
    {
        $this->assertSame([3334, 3333, 3333], GoCardlessInstalmentScheduleService::splitAmounts(10000, 3));
        $this->assertSame([1433, 1428, 1428, 1428, 1428, 1428, 1428], GoCardlessInstalmentScheduleService::splitAmounts(10001, 7));

        foreach ([[10000, 3], [10001, 7], [99999, 24], [2, 2], [4999, 12]] as [$total, $count]) {
            $amounts = GoCardlessInstalmentScheduleService::splitAmounts($total, $count);
            $this->assertCount($count, $amounts);
            $this->assertSame($total, array_sum($amounts));
        }
    }

    public function test_owner_sets_up_an_instalment_plan_and_it_is_stored_on_the_profile(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();
        $start = Carbon::today()->addDays(10)->toDateString();

        $response = $this->actingAs($owner)->postJson(
            route('gym.payments.gocardless-members.instalment-schedules.store', $profile),
            [
                'name' => 'Annual in 3 parts',
                'total_amount' => '100.00',
                'instalment_count' => 3,
                'interval_unit' => 'monthly',
                'interval' => 1,
                'start_date' => $start,
            ],
        );

        $response->assertOk();
        $this->assertCount(1, $this->gocardless->calls['instalment_schedules.create'] ?? []);

        $call = $this->gocardless->calls['instalment_schedules.create'][0];
        $params = $call['params'];
        $this->assertSame('Annual in 3 parts', $params['name']);
        $this->assertSame('GBP', $params['currency']);
        $this->assertSame(10000, $params['total_amount']);
        $this->assertSame([
            'start_date' => $start,
            'interval_unit' => 'monthly',
            'interval' => 1,
            'amounts' => [3334, 3333, 3333],
        ], $params['instalments']);
        $this->assertSame(['mandate' => (string) $profile->provider_mandate_id], $params['links']);
        $this->assertLessThanOrEqual(3, count($params['metadata']));
        $this->assertSame((string) $profile->id, $params['metadata']['profile_id']);
        $this->assertContainsOnly('string', $params['metadata']);
        $this->assertArrayNotHasKey('retry_if_possible', $params);
        $this->assertArrayNotHasKey('app_fee', $params);
        $this->assertNotEmpty($call['headers']['Idempotency-Key'] ?? null);

        $entry = $profile->fresh()->metadata['instalment_schedules']['IS_TEST_1'] ?? null;
        $this->assertIsArray($entry);
        $this->assertSame('IS_TEST_1', $entry['id']);
        $this->assertSame('Annual in 3 parts', $entry['name']);
        $this->assertSame('pending', $entry['status']);
        $this->assertSame(10000, $entry['total_amount_minor']);
        $this->assertSame('GBP', $entry['currency']);
        $this->assertSame(3, $entry['instalment_count']);
        $this->assertSame('monthly', $entry['interval_unit']);
        $this->assertSame(1, $entry['interval']);
        $this->assertSame($start, $entry['start_date']);
        $this->assertSame($owner->id, $entry['created_by_user_id']);
        $this->assertSame('Olivia Owner', $entry['created_by_name']);
        $this->assertNull($entry['status_reason']);
        $this->assertNotEmpty($entry['created_at']);
        $this->assertNotEmpty($entry['updated_at']);

        $row = $response->json('payload.instalment_schedules.0');
        $this->assertSame('IS_TEST_1', $row['id']);
        $this->assertSame('Pending', $row['status']['label']);
        $this->assertSame('£100.00', $row['total']);
        $this->assertSame(3, $row['count']);
        $this->assertSame('Every month', $row['cadence']);
        $this->assertTrue($row['can_cancel']);
    }

    public function test_success_plus_and_app_fees_are_passed_on_per_instalment(): void
    {
        config([
            'services.gocardless.success_plus_enabled' => true,
            'services.gocardless.app_fees_enabled' => true,
            'services.gocardless.app_fee_percent' => 10,
            'services.gocardless.app_fee_fixed_minor' => 0,
            'services.gocardless.app_fee_max_minor' => 0,
        ]);

        [$owner, $profile] = $this->createGoCardlessMember();

        $this->actingAs($owner)->postJson(
            route('gym.payments.gocardless-members.instalment-schedules.store', $profile),
            [
                'name' => 'Course fee',
                'total_amount' => '100.00',
                'instalment_count' => 3,
                'interval_unit' => 'weekly',
                'interval' => 2,
                'start_date' => Carbon::today()->addWeek()->toDateString(),
            ],
        )->assertOk();

        $params = $this->gocardless->calls['instalment_schedules.create'][0]['params'];
        $this->assertTrue($params['retry_if_possible']);
        // 10% of the smallest instalment (£33.33).
        $this->assertSame(333, $params['app_fee']);
        $this->assertSame('weekly', $params['instalments']['interval_unit']);
        $this->assertSame(2, $params['instalments']['interval']);
    }

    public function test_owner_can_cancel_an_instalment_plan(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember([
            'metadata' => ['instalment_schedules' => ['IS_OLD_1' => $this->storedSchedule('IS_OLD_1', 'active')]],
        ]);

        $response = $this->actingAs($owner)->postJson(route('gym.payments.gocardless-members.instalment-schedules.cancel', [
            'profile' => $profile,
            'schedule' => 'IS_OLD_1',
        ]));

        $response->assertOk();
        $this->assertSame(['IS_OLD_1'], $this->gocardless->calls['instalment_schedules.cancel'] ?? []);
        $this->assertSame('cancelled', $profile->fresh()->metadata['instalment_schedules']['IS_OLD_1']['status']);
        $this->assertSame('Cancelled', $response->json('payload.instalment_schedules.0.status.label'));
        $this->assertFalse($response->json('payload.instalment_schedules.0.can_cancel'));
    }

    public function test_a_finished_or_unknown_plan_cannot_be_cancelled(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember([
            'metadata' => ['instalment_schedules' => ['IS_DONE_1' => $this->storedSchedule('IS_DONE_1', 'completed')]],
        ]);

        foreach (['IS_DONE_1', 'IS_SOMEONE_ELSES'] as $scheduleId) {
            $this->actingAs($owner)->postJson(route('gym.payments.gocardless-members.instalment-schedules.cancel', [
                'profile' => $profile,
                'schedule' => $scheduleId,
            ]))->assertStatus(422);
        }

        $this->assertArrayNotHasKey('instalment_schedules.cancel', $this->gocardless->calls);
    }

    public function test_invalid_plans_are_rejected_before_reaching_gocardless(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();
        $valid = [
            'name' => 'Plan',
            'total_amount' => '60.00',
            'instalment_count' => 3,
            'interval_unit' => 'monthly',
            'interval' => 1,
            'start_date' => Carbon::today()->addDays(7)->toDateString(),
        ];

        $cases = [
            'instalment_count' => ['instalment_count' => 1],
            'instalment_count ' => ['instalment_count' => 25],
            'interval_unit' => ['interval_unit' => 'daily'],
            'start_date' => ['start_date' => Carbon::yesterday()->toDateString()],
            'total_amount' => ['total_amount' => '0'],
            'name' => ['name' => ''],
        ];

        foreach ($cases as $field => $change) {
            $this->actingAs($owner)
                ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), array_merge($valid, $change))
                ->assertStatus(422)
                ->assertJsonValidationErrors(trim($field));
        }

        $this->assertArrayNotHasKey('instalment_schedules.create', $this->gocardless->calls);
    }

    public function test_a_plan_needs_a_live_mandate(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember(['mandate_status' => 'cancelled']);

        $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), [
                'name' => 'Plan',
                'total_amount' => '60.00',
                'instalment_count' => 3,
                'interval_unit' => 'monthly',
                'start_date' => Carbon::today()->addDays(7)->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This member needs an active Direct Debit mandate before an instalment plan can be set up.');

        $this->assertArrayNotHasKey('instalment_schedules.create', $this->gocardless->calls);
    }

    public function test_gocardless_errors_are_shown_to_staff(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();
        $this->gocardless->failures['instalment_schedules.create'] = 'GoCardless API request failed (HTTP 422). Start date must be on or after the mandate\'s next possible charge date';

        $response = $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), [
                'name' => 'Plan',
                'total_amount' => '60.00',
                'instalment_count' => 3,
                'interval_unit' => 'monthly',
                'start_date' => Carbon::today()->toDateString(),
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('next possible charge date', (string) $response->json('message'));
        $this->assertArrayNotHasKey('instalment_schedules', (array) $profile->fresh()->metadata);
    }

    public function test_a_plan_on_a_mandate_in_another_currency_than_the_gyms_is_refused(): void
    {
        // Staff type the total in euros (the form shows the gym's symbol).
        // Sending those numbers on a pounds mandate would collect £100 x3
        // instead of €100 x3.
        [$owner, $profile] = $this->createGoCardlessMember();
        Gym::query()->whereKey($profile->gym_id)->update(['currency' => 'EUR']);
        $this->gocardless->mandateScheme = 'bacs';

        $response = $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), [
                'name' => 'Plan',
                'total_amount' => '300.00',
                'instalment_count' => 3,
                'interval_unit' => 'monthly',
                'start_date' => Carbon::today()->addDays(7)->toDateString(),
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Direct Debit is in GBP', (string) $response->json('message'));
        $this->assertStringContainsString("gym's currency is EUR", (string) $response->json('message'));
        // The gym's currency setting may be the thing that is wrong.
        $this->assertStringContainsString('change it in Settings', (string) $response->json('message'));
        $this->assertArrayNotHasKey('instalment_schedules.create', $this->gocardless->calls);
        $this->assertArrayNotHasKey('instalment_schedules', (array) $profile->fresh()->metadata);
    }

    public function test_a_plan_on_a_mandate_in_the_gyms_currency_is_set_up_in_that_currency(): void
    {
        [$owner, $profile] = $this->createGoCardlessMember();
        Gym::query()->whereKey($profile->gym_id)->update(['currency' => 'EUR']);
        $this->gocardless->mandateScheme = 'sepa_core';

        $response = $this->actingAs($owner)
            ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), [
                'name' => 'Plan',
                'total_amount' => '300.00',
                'instalment_count' => 3,
                'interval_unit' => 'monthly',
                'start_date' => Carbon::today()->addDays(7)->toDateString(),
            ]);

        $response->assertOk();
        $params = $this->gocardless->calls['instalment_schedules.create'][0]['params'];
        $this->assertSame('EUR', $params['currency']);
        $this->assertSame(30000, $params['total_amount']);
        $this->assertSame('EUR', $profile->fresh()->metadata['instalment_schedules']['IS_TEST_1']['currency']);
        $this->assertSame('€300.00', $response->json('payload.instalment_schedules.0.total'));
    }

    public function test_a_plan_stored_in_another_currency_shows_that_currency(): void
    {
        // Plans set up in the mandate's currency before the check above
        // must not be shown with the gym's symbol.
        [$owner, $profile] = $this->createGoCardlessMember([
            'metadata' => ['instalment_schedules' => ['IS_GBP_1' => $this->storedSchedule('IS_GBP_1', 'active')]],
        ]);
        Gym::query()->whereKey($profile->gym_id)->update(['currency' => 'EUR']);

        $response = $this->actingAs($owner)->getJson(route('gym.payments.gocardless-members.show.data', $profile));

        $response->assertOk();
        $this->assertSame('€', $response->json('payload.meta.currency_symbol'));
        $this->assertSame('£60.00', $response->json('payload.instalment_schedules.0.total'));
    }

    public function test_plans_already_set_up_in_another_currency_are_listed_so_the_gym_can_be_told(): void
    {
        $wrong = $this->storedSchedule('IS_WRONG_1', 'active');
        $wrong['created_at'] = '2026-09-26T21:00:00+01:00';
        $older = $this->storedSchedule('IS_OLDER_1', 'active');
        $older['created_at'] = '2026-09-01T10:00:00+01:00';
        $ended = $this->storedSchedule('IS_ENDED_1', 'cancelled');
        $ended['created_at'] = '2026-09-26T21:00:00+01:00';
        $euros = $this->storedSchedule('IS_EUR_1', 'pending');
        $euros['currency'] = 'EUR';
        $euros['created_at'] = '2026-09-26T21:00:00+01:00';
        [, $profile] = $this->createGoCardlessMember([
            'metadata' => ['instalment_schedules' => [
                'IS_WRONG_1' => $wrong,
                'IS_OLDER_1' => $older,
                'IS_ENDED_1' => $ended,
                'IS_EUR_1' => $euros,
            ]],
        ]);
        Gym::query()->whereKey($profile->gym_id)->update(['currency' => 'EUR']);
        $metadataBefore = $profile->fresh()->metadata;

        Log::spy();
        $check = require base_path('database/migrations/2026_09_27_190600_list_gocardless_instalment_plans_in_another_currency.php');
        $check->up();

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context) use ($profile): bool {
                $ids = array_column($context['plans'] ?? [], 'schedule_id');

                return str_contains($message, 'GoCardless instalment plans set up in a different currency')
                    && $ids === ['IS_WRONG_1']
                    && $context['plans'][0]['gym_id'] === (int) $profile->gym_id
                    && $context['plans'][0]['plan_currency'] === 'GBP'
                    && $context['plans'][0]['gym_currency'] === 'EUR';
            })
            ->once();
        $this->assertSame($metadataBefore, $profile->fresh()->metadata);
    }
    public function test_staff_without_console_access_or_from_another_gym_cannot_create_plans(): void
    {
        [, $profile] = $this->createGoCardlessMember();
        $body = [
            'name' => 'Plan',
            'total_amount' => '60.00',
            'instalment_count' => 3,
            'interval_unit' => 'monthly',
            'start_date' => Carbon::today()->addDays(7)->toDateString(),
        ];

        $trainer = User::factory()->trainer()->create(['gym_id' => $profile->gym_id, 'approved_at' => now(), 'is_active' => true]);
        $this->actingAs($trainer)
            ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), $body)
            ->assertForbidden();

        [$otherOwner] = $this->createGoCardlessMember();
        $this->actingAs($otherOwner)
            ->postJson(route('gym.payments.gocardless-members.instalment-schedules.store', $profile), $body)
            ->assertNotFound();

        $this->assertArrayNotHasKey('instalment_schedules.create', $this->gocardless->calls);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedSchedule(string $id, string $status): array
    {
        return [
            'id' => $id,
            'name' => 'Older plan',
            'status' => $status,
            'total_amount_minor' => 6000,
            'currency' => 'GBP',
            'instalment_count' => 3,
            'interval_unit' => 'monthly',
            'interval' => 1,
            'start_date' => now()->toDateString(),
            'created_at' => now()->subDay()->toIso8601String(),
            'updated_at' => now()->subDay()->toIso8601String(),
            'created_by_user_id' => 1,
            'created_by_name' => 'Olivia Owner',
            'status_reason' => null,
        ];
    }
}
