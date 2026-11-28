<?php

namespace Tests\Feature;

use App\Jobs\MarkDormantMembers;
use App\Jobs\ProcessBilling;
use App\Jobs\ResumeDuePausedMemberships;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Pass;
use App\Models\User;
use App\Notifications\MembershipExpiringSoon;
use App\Notifications\UnpaidContractReminderNotification;
use App\Services\MembershipService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * On a node where each gym has a database of its own (TENANCY_MODE=multi_db)
 * the scheduled membership runs read the central database, where such a gym
 * has no memberships: nobody was charged, resumed, marked dormant or
 * reminded, and each run logged a normal quiet night.
 */
class ScheduledRunsGymDatabaseTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{connection: string, database: string, sql: string}> */
    private array $queries = [];

    private string $schema;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tenancy.mode', 'multi_db');
        $this->schema = (string) DB::connection()->getDatabaseName();

        // The gym's own database is this same schema, reached through the
        // tenant connection on the test's own PDO, so the rows a test makes
        // inside its transaction are there for the run to find.
        DB::extend('tenant', fn (array $config, string $name): MySqlConnection => new MySqlConnection(
            DB::connection((string) config('database.default'))->getPdo(),
            (string) $config['database'],
            (string) ($config['prefix'] ?? ''),
            $config + ['name' => $name],
        ));

        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            $this->queries[] = [
                'connection' => (string) $query->connectionName,
                'database' => (string) $query->connection->getDatabaseName(),
                'sql' => $query->sql,
            ];
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function nightly_billing_reads_each_gyms_own_database(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-15 02:00:00');
        [$gym, $member, $plan] = $this->gymOnItsOwnDatabase();

        // Due today with no card or Direct Debit: marked unpaid.
        $due = $this->membership($gym, $member, $plan, ['next_billing_date' => '2026-10-15']);
        // Paused until today.
        $paused = $this->membership($gym, null, $plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => '2026-10-05 09:00:00',
            'pause_resume_date' => '2026-10-15',
            'next_billing_date' => '2026-10-20',
        ]);
        // Started long ago and never checked in.
        $idle = $this->membership($gym, null, $plan, [
            'auto_renew' => false,
            'start_date' => '2026-07-01',
            'next_billing_date' => null,
        ]);
        $pass = Pass::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'is_active' => true,
            'expires_at' => '2026-10-14 12:00:00',
        ]);

        $this->queries = [];
        (new ProcessBilling)->handle();

        $this->assertReadFromTheGymsDatabase('memberships');
        $this->assertReadFromTheGymsDatabase('passes');
        $this->assertNoGymIsLeftSet();

        $this->assertSame(Membership::BILLING_PAST_DUE, $due->fresh()->billing_state);
        $this->assertSame(Membership::STATUS_ACTIVE, $paused->fresh()->status);
        $this->assertNotNull($idle->fresh()->dormant_at);
        $this->assertFalse((bool) $pass->fresh()->is_active);
    }

    #[Test]
    public function the_hourly_resume_reads_each_gyms_own_database(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-15 00:05:00');
        [$gym, $member, $plan] = $this->gymOnItsOwnDatabase();
        $paused = $this->membership($gym, $member, $plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => '2026-10-05 09:00:00',
            'pause_resume_date' => '2026-10-15',
            'next_billing_date' => '2026-10-20',
        ]);

        $this->queries = [];
        (new ResumeDuePausedMemberships)->handle();

        $this->assertReadFromTheGymsDatabase('memberships');
        $this->assertNoGymIsLeftSet();
        $this->assertSame(Membership::STATUS_ACTIVE, $paused->fresh()->status);
    }

    #[Test]
    public function the_dormancy_sweep_reads_each_gyms_own_database(): void
    {
        Carbon::setTestNow('2026-10-15 03:00:00');
        [$gym, $member, $plan] = $this->gymOnItsOwnDatabase();
        $idle = $this->membership($gym, $member, $plan, ['start_date' => '2026-07-01']);

        $this->queries = [];
        (new MarkDormantMembers)->handle();

        $this->assertReadFromTheGymsDatabase('memberships');
        $this->assertReadFromTheGymsDatabase('check_ins');
        $this->assertNoGymIsLeftSet();
        $this->assertNotNull($idle->fresh()->dormant_at);
    }

    #[Test]
    public function expiry_reminders_read_each_gyms_own_database(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 08:30:00');
        [$gym, $member, $plan] = $this->gymOnItsOwnDatabase();
        [$otherGym, $otherMember, $otherPlan] = $this->gymOnItsOwnDatabase();
        $expiring = $this->membership($gym, $member, $plan, ['end_date' => '2026-10-05']);
        $this->membership($otherGym, $otherMember, $otherPlan, ['end_date' => '2026-10-06']);

        $this->queries = [];
        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();

        $this->assertReadFromTheGymsDatabase('memberships');
        $this->assertNoGymIsLeftSet();
        Notification::assertSentToTimes($member, MembershipExpiringSoon::class, 1);
        Notification::assertSentToTimes($otherMember, MembershipExpiringSoon::class, 1);
        $this->assertNotNull($expiring->fresh()->expiry_reminder_sent_at);
    }

    #[Test]
    public function unpaid_reminders_read_each_gyms_own_database(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 09:00:00');
        [$gym, $member] = $this->gymOnItsOwnDatabase();
        $contract = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $unpaid = $this->membership($gym, $member, $contract, [
            'start_date' => '2026-08-01',
            'contract_ends_at' => '2027-07-31',
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => '2026-09-28 02:00:00',
        ]);

        $this->queries = [];
        $this->artisan('memberships:send-unpaid-reminders')->assertSuccessful();

        $this->assertReadFromTheGymsDatabase('memberships');
        $this->assertNoGymIsLeftSet();
        Notification::assertSentToTimes($member, UnpaidContractReminderNotification::class, 1);
        $this->assertSame(1, (int) $unpaid->fresh()->unpaid_reminder_count);
    }

    #[Test]
    public function a_gym_whose_database_cannot_be_read_does_not_stop_the_gyms_after_it(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-15 02:00:00');

        // Gyms are billed in id order: the broken one comes first.
        [$broken] = $this->gymOnItsOwnDatabase();
        [$gym, $member, $plan] = $this->gymOnItsOwnDatabase();
        $due = $this->membership($gym, $member, $plan, ['next_billing_date' => '2026-10-15']);

        $failed = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($broken, &$failed): void {
            if ($query->connectionName === 'tenant'
                && str_contains($query->sql, '`memberships`')
                && in_array((int) $broken->id, $query->bindings, true)
                && str_contains($query->sql, '`billing_state`')) {
                $failed = true;

                throw new \RuntimeException('Unknown database');
            }
        });

        (new ProcessBilling)->handle();

        $this->assertTrue($failed);
        $this->assertNoGymIsLeftSet();
        $this->assertSame(Membership::BILLING_PAST_DUE, $due->fresh()->billing_state);
    }

    /**
     * @return array{0: Gym, 1: User, 2: MembershipPlan}
     */
    private function gymOnItsOwnDatabase(): array
    {
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => 'UTC']);
        $gym->forceFill(['tenant_database' => $this->schema])->save();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);

        return [$gym, $member, $plan];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membership(Gym $gym, ?User $member, MembershipPlan $plan, array $attributes = []): Membership
    {
        $member ??= User::factory()->member()->create(['gym_id' => $gym->id]);

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'price_paid' => $plan->price,
            'start_date' => '2026-09-25',
            'end_date' => null,
            'next_billing_date' => '2026-10-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $attributes));
    }

    /**
     * The run's own reads and writes of $table went to the gym's database,
     * and none to the central one.
     */
    private function assertReadFromTheGymsDatabase(string $table): void
    {
        $touching = array_values(array_filter(
            $this->queries,
            fn (array $query): bool => str_contains($query['sql'], '`'.$table.'`'),
        ));

        $this->assertNotSame([], $touching, 'The run never touched '.$table.'.');
        $this->assertSame(
            ['tenant'],
            array_values(array_unique(array_column($touching, 'connection'))),
            'The run read '.$table.' in the central database, where a gym with a database of its own has none.',
        );
        $this->assertSame([$this->schema], array_values(array_unique(array_column($touching, 'database'))));
    }

    private function assertNoGymIsLeftSet(): void
    {
        $this->assertFalse(app()->has('current_gym'), 'The run left a gym set for the next job on this worker.');
        $this->assertFalse(app()->has('tenant_connection_name'));
        $this->assertSame('UTC', date_default_timezone_get());
    }
}
