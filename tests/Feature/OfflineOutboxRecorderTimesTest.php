<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A kiosk or till on the gym's PC runs in the gym's timezone. The cloud
 * writes what the PC sends on a UTC session, so the PC has to send moments
 * in UTC, or every visit and sale that came through it lands an hour late in
 * a UK summer (and a visit at 23:30 on the next day).
 */
class OfflineOutboxRecorderTimesTest extends TestCase
{
    use RefreshDatabase;

    private string $timezoneBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->timezoneBefore = date_default_timezone_get();
        config(['offline.role' => 'hub']);
    }

    protected function tearDown(): void
    {
        // Puts the database session back on UTC as well as PHP.
        TenantContext::applyGymTimezone($this->timezoneBefore);

        parent::tearDown();
    }

    #[Test]
    public function a_visit_at_the_hub_goes_to_the_cloud_as_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        $visit = (new CheckIn())->forceFill([
            'gym_id' => 1,
            'user_id' => 1,
            'checked_in_at' => Carbon::parse('2026-07-01 18:00:00'),
            'checked_out_at' => Carbon::parse('2026-07-01 23:30:00'),
        ]);

        $row = app(OfflineOutboxRecorder::class)->upsert($visit)['row'];

        $this->assertSame('2026-07-01 17:00:00', $row['checked_in_at']);
        $this->assertSame('2026-07-01 22:30:00', $row['checked_out_at'], 'A late visit stays on its own day.');
    }

    #[Test]
    public function a_winter_visit_in_london_is_already_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 12:00:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        $visit = (new CheckIn())->forceFill([
            'gym_id' => 1,
            'user_id' => 1,
            'checked_in_at' => Carbon::parse('2026-01-15 18:00:00'),
        ]);

        $this->assertSame('2026-01-15 18:00:00', app(OfflineOutboxRecorder::class)->upsert($visit)['row']['checked_in_at']);
    }

    #[Test]
    public function a_summer_time_read_back_from_the_hub_database_in_winter_is_sent_unchanged(): void
    {
        // A visit at 18:00 BST on 1 July, stored as 17:00 UTC.
        $gym = Gym::factory()->create(['timezone' => 'Europe/London']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $visit = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => '2026-07-01 17:00:00',
            'checked_out_at' => null,
        ]);
        $this->assertSame('2026-07-01 17:00:00', $this->storedUtc($visit->id));

        // Re-sent in December. Whatever zone the hub's database session has
        // (today's offset, or the zone name where it has the zone tables),
        // the time goes up as the same moment.
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        $row = app(OfflineOutboxRecorder::class)->upsert(CheckIn::query()->withoutGlobalScopes()->findOrFail($visit->id))['row'];

        $this->assertSame('2026-07-01 17:00:00', $row['checked_in_at']);
    }

    #[Test]
    public function a_payment_sends_its_moments_as_utc_and_its_billing_period_as_it_is(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/Berlin');

        $payment = (new Payment())->forceFill([
            'gym_id' => 1,
            'user_id' => 1,
            'amount' => 30,
            'status' => 'succeeded',
            'processed_at' => Carbon::parse('2026-07-01 00:30:00'),
            // DATETIME: a calendar day, never converted by the cloud.
            'billing_period_start' => '2026-07-01 00:00:00',
        ]);

        $row = app(OfflineOutboxRecorder::class)->upsert($payment)['row'];

        $this->assertSame('2026-06-30 22:30:00', $row['processed_at']);
        $this->assertStringStartsWith('2026-07-01 00:00:00', (string) $row['billing_period_start']);
    }

    #[Test]
    public function a_hub_already_on_utc_sends_its_times_unchanged(): void
    {
        TenantContext::applyGymTimezone('UTC');

        $checkIn = (new CheckIn())->forceFill([
            'gym_id' => 1,
            'user_id' => 1,
            'checked_in_at' => Carbon::parse('2026-07-01 18:00:00'),
        ]);

        $this->assertSame('2026-07-01 18:00:00', app(OfflineOutboxRecorder::class)->upsert($checkIn)['row']['checked_in_at']);
    }

    #[Test]
    public function a_cloud_node_leaves_the_row_alone_and_does_not_look_up_the_schema(): void
    {
        config(['offline.role' => 'cloud']);
        // Nothing remembered from an earlier test in this process.
        (new \ReflectionProperty(OfflineOutboxRecorder::class, 'timestampColumns'))->setValue(null, []);
        $this->travelTo(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/Berlin');

        $checkIn = (new CheckIn())->forceFill([
            'gym_id' => 1,
            'user_id' => 1,
            'checked_in_at' => Carbon::parse('2026-07-01 18:00:00'),
        ]);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $row = app(OfflineOutboxRecorder::class)->upsert($checkIn)['row'];

        $this->assertSame('2026-07-01 18:00:00', $row['checked_in_at']);
        // The only schema lookups left are the mirror's own foreign key
        // ones; none for the row's time columns or the session's zone.
        $this->assertSame([], array_values(array_filter(
            $queries,
            static fn (string $sql): bool => (str_contains($sql, 'information_schema.columns') && str_contains($sql, "'check_ins'"))
                || str_contains($sql, 'time_zone')
                || str_contains($sql, 'utc_timestamp'),
        )));
    }

    private function storedUtc(int $checkInId): string
    {
        return (string) DB::selectOne(
            "SELECT DATE_FORMAT(CONVERT_TZ(checked_in_at, @@session.time_zone, '+00:00'), '%Y-%m-%d %H:%i:%s') AS at FROM check_ins WHERE id = ?",
            [$checkInId],
        )->at;
    }
}
