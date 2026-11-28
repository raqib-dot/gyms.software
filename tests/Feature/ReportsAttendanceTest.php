<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportsAttendanceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function attendance_page_renders_the_react_payload(): void
    {
        $this->withoutVite();

        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // Two QR visits and one PIN visit today, one with a 60-minute stay.
        $this->makeCheckIn($owner->gym_id, $member->id, 'qr_code', now()->startOfDay()->addHours(10), 60);
        $this->makeCheckIn($owner->gym_id, $member->id, 'qr_code', now()->startOfDay()->addHours(12));
        $this->makeCheckIn($owner->gym_id, $member->id, 'pin', now()->startOfDay()->addHours(14));

        $response = $this->actingAs($owner)->get('/reports/attendance');

        $response->assertStatus(200)
            ->assertViewHas('attendancePayload')
            ->assertSee('attendance-report-root', false);

        $payload = $response->viewData('attendancePayload');

        $this->assertSame('Attendance Report', $payload['meta']['title']);
        $this->assertCount(6, $payload['kpis']);
        $this->assertSame(3, collect($payload['kpis'])->firstWhere('key', 'total')['value']);
        $this->assertSame(1, collect($payload['kpis'])->firstWhere('key', 'unique')['value']);
        $this->assertSame(60, collect($payload['kpis'])->firstWhere('key', 'avg_duration')['value']);
        $this->assertSame('qr_code', $payload['methods']['items'][0]['key']);
        $this->assertSame(2, $payload['methods']['items'][0]['count']);
        $this->assertSame(3, collect($payload['breakdown']['rows'])->sum('checkins'));
        $this->assertCount(24, $payload['by_hour']['items']);
        $this->assertCount(7, $payload['heatmap']['cells']);
    }

    #[Test]
    public function data_endpoint_honours_filters_and_skips_failed_attempts(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $this->makeCheckIn($owner->gym_id, $member->id, 'qr_code', now()->startOfDay()->addHours(9));
        $this->makeCheckIn($owner->gym_id, $member->id, 'pin', now()->startOfDay()->addHours(11));

        // A failed attempt never counts as attendance.
        CheckIn::create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
            'checked_in_at' => now()->startOfDay()->addHours(12),
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'is_valid' => false,
            'validation_status' => 'invalid_pin',
        ]);

        $all = $this->actingAs($owner)->getJson('/reports/attendance/data?preset=7d');

        $all->assertStatus(200)->assertJsonPath('filters.preset', '7d');
        $this->assertCount(7, $all->json('over_time.points'));
        $this->assertSame(2, collect($all->json('kpis'))->firstWhere('key', 'total')['value']);

        $filtered = $this->actingAs($owner)->getJson('/reports/attendance/data?preset=7d&method=qr_code');

        $filtered->assertStatus(200)->assertJsonPath('filters.method', 'qr_code');
        $this->assertSame(1, collect($filtered->json('kpis'))->firstWhere('key', 'total')['value']);
        $this->assertCount(1, $filtered->json('methods.items'));
        $this->assertSame('qr_code', $filtered->json('methods.items.0.key'));
    }

    #[Test]
    public function weekly_unique_members_count_each_member_once_per_week(): void
    {
        $owner = $this->makeOwner();
        $regular = User::factory()->member()->create(['gym_id' => $owner->gym_id]);
        $other = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // Wed 9 Sep to Tue 15 Sep 2026: the tail of one week and the start of the next.
        $wednesday = \Illuminate\Support\Carbon::parse('2026-09-09 12:00:00');

        // One member in on five days of the first week, another on one of them.
        foreach (range(0, 4) as $offset) {
            $this->makeCheckIn($owner->gym_id, $regular->id, 'qr_code', $wednesday->copy()->addDays($offset));
        }
        $this->makeCheckIn($owner->gym_id, $other->id, 'pin', $wednesday->copy()->addDay());

        // Second week: the same member twice on the Monday.
        $this->makeCheckIn($owner->gym_id, $regular->id, 'qr_code', $wednesday->copy()->addDays(5));
        $this->makeCheckIn($owner->gym_id, $regular->id, 'pin', $wednesday->copy()->addDays(5)->addHours(3));

        $response = $this->actingAs($owner)->getJson('/reports/attendance/data?preset=custom&from=2026-09-09&to=2026-09-15');

        $response->assertStatus(200);
        $this->assertCount(7, $response->json('over_time.points'));
        $this->assertSame([
            ['week' => '2026-09-07', 'unique' => 2],
            ['week' => '2026-09-14', 'unique' => 1],
        ], $response->json('over_time.weeks'));
    }

    #[Test]
    public function exporting_the_attendance_csv_logs_the_export(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get('/reports/export/attendance?format=csv&preset=7d');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $this->assertDatabaseHas('gym_report_exports', [
            'gym_id' => $owner->gym_id,
            'user_id' => $owner->id,
            'report_type' => 'attendance',
            'format' => 'csv',
        ]);
    }

    #[Test]
    public function the_attendance_csv_holds_only_the_check_ins_the_filters_show(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $this->makeCheckIn($owner->gym_id, $member->id, 'qr_code', now()->startOfDay()->addHours(9))
            ->forceFill(['location' => 'Main door'])->save();
        $this->makeCheckIn($owner->gym_id, $member->id, 'pin', now()->startOfDay()->addHours(10))
            ->forceFill(['location' => 'Main door'])->save();
        $this->makeCheckIn($owner->gym_id, $member->id, 'qr_code', now()->startOfDay()->addHours(11))
            ->forceFill(['location' => 'Pool entrance'])->save();

        // A failed attempt is not a visit on the page, so not in the file.
        CheckIn::create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'check_in_method' => 'qr_code',
            'checked_in_at' => now()->startOfDay()->addHours(12),
            'location' => 'Main door',
            'status' => 'failed',
            'failure_reason' => 'expired_membership',
            'is_valid' => false,
            'validation_status' => 'expired_membership',
        ]);

        $csvRows = function (string $query) use ($owner): array {
            $response = $this->actingAs($owner)->get('/reports/export/attendance?format=csv&preset=7d'.$query);
            $response->assertStatus(200);

            $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
            array_shift($rows);

            return $rows;
        };

        $this->assertCount(3, $csvRows(''));

        $filtered = $csvRows('&method=qr_code&location='.urlencode('Main door'));
        $this->assertCount(1, $filtered);
        $this->assertSame('QR Code', $filtered[0][3]);

        $this->assertCount(1, $csvRows('&location='.urlencode('Pool entrance')));
        $this->assertCount(1, $csvRows('&method=pin'));

        // The file agrees with the total on screen for the same filters.
        $kpis = collect($this->actingAs($owner)
            ->getJson('/reports/attendance/data?preset=7d&method=qr_code&location='.urlencode('Main door'))
            ->json('kpis'));
        $this->assertSame(count($filtered), $kpis->firstWhere('key', 'total')['value']);
    }

    #[Test]
    public function the_attendance_csv_gives_each_visit_length_in_whole_minutes(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);
        $first = now()->startOfDay()->addHours(6);

        // 1h 1m 17s, 44m 57s, one second, a check-out stamped before the
        // check-in, and a member still in the gym.
        foreach ([3677, 2697, 1, -90, null] as $i => $seconds) {
            $at = $first->copy()->addHours($i);
            $this->makeCheckIn($owner->gym_id, $member->id, 'pin', $at)
                ->forceFill(['checked_out_at' => $seconds === null ? null : $at->copy()->addSeconds($seconds)])
                ->save();
        }

        $response = $this->actingAs($owner)->get('/reports/export/attendance?format=csv&preset=7d');
        $response->assertStatus(200);

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
        $this->assertSame('Duration (min)', $rows[0][5]);

        // Whole minutes, counted the way the page's average counts them.
        $this->assertSame(['61', '44', '0', '0', ''], array_column(array_slice($rows, 1), 5));
    }

    private function makeOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'reports-attendance-'.uniqid(),
            'name' => 'Reports Package',
            'description' => 'Reports-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reports_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function makeCheckIn(int $gymId, int $userId, string $method, \Illuminate\Support\Carbon $at, ?int $minutes = null): CheckIn
    {
        return CheckIn::create([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'check_in_method' => $method,
            'checked_in_at' => $at,
            'checked_out_at' => $minutes === null ? null : $at->copy()->addMinutes($minutes),
            'duration_minutes' => $minutes,
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
        ]);
    }
}
