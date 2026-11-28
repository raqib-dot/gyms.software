<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Terminal;
use App\Models\User;
use App\Models\WebcamCapture;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MonitoringStationTest extends TestCase
{
    use RefreshDatabase;

    private function gymWithOwner(string $timezone = 'Europe/London'): array
    {
        $gym = Gym::factory()->create(['timezone' => $timezone]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        return [$gym, $owner];
    }

    private function member(Gym $gym, string $first, string $last): User
    {
        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => $first,
            'last_name' => $last,
        ]);
    }

    #[Test]
    public function monitoring_page_renders_the_react_root_and_payload(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $member = $this->member($gym, 'Sarah', 'Mitchell');

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(4),
        ]);

        $response = $this->actingAs($owner)->get('/dashboard/monitoring');

        $response->assertOk();
        $response->assertViewHas('monitoringPayload');
        $response->assertSee('id="monitoring-station-root"', false);

        $payload = $response->viewData('monitoringPayload');

        $this->assertSame($gym->name, $payload['gymName']);
        $this->assertTrue($payload['canReview']);
        $this->assertArrayHasKey('stats', $payload);
        $this->assertArrayHasKey('insideNow', $payload);
        $this->assertArrayHasKey('devices', $payload);
        $this->assertCount(12, $payload['hourly']);
        $this->assertSame(1, $payload['stats']['check_ins_today']);
        $this->assertSame('Sarah Mitchell', $payload['entries'][0]['name']);
        $this->assertSame('granted', $payload['entries'][0]['outcome']);
    }

    #[Test]
    public function a_routine_sign_in_with_a_photo_is_granted_and_queues_nothing(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $member = $this->member($gym, 'Emily', 'Carter');

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(2),
        ]);

        $capture = WebcamCapture::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_id' => $checkIn->id,
            's3_key' => 'webcam-captures/' . Str::uuid() . '.jpg',
            'reason' => 'security_check',
            'captured_at' => now()->subMinutes(2),
            'reviewed' => false,
        ]);

        $checkIn->forceFill(['webcam_capture_id' => $capture->id])->save();

        $response = $this->actingAs($owner)->getJson('/dashboard/monitoring/feed');

        $response->assertOk();

        $data = $response->json('data');

        // Photos are filed with the entry, not queued for anybody to sign off.
        $this->assertSame(0, $data['stats']['on_hold']);
        $this->assertSame('granted', $data['entries'][0]['outcome']);
        $this->assertSame('Security Check', $data['entries'][0]['capture']['reason']);
        $this->assertSame([], $data['attention']);
    }

    #[Test]
    public function the_feed_says_what_a_site_visitor_signed_in_as(): void
    {
        [$gym, $owner] = $this->gymWithOwner();

        CheckIn::createGuestCheckIn(
            $gym->id,
            'Ada Responder',
            null,
            null,
            null,
            null,
            null,
            'Emergency services: Ambulance',
            'emergency'
        );

        CheckIn::createGuestCheckIn($gym->id, 'Sam Guest', null, null, null, null, null, 'Day pass');

        $entries = collect(
            $this->actingAs($owner)->getJson('/dashboard/monitoring/feed')->assertOk()->json('data.entries')
        )->keyBy('name');

        // The desk reads a name it has never seen and needs to know in one
        // glance whether that is an ambulance crew or somebody's guest.
        $this->assertSame(
            ['key' => 'emergency', 'label' => 'Emergency services'],
            $entries['Ada Responder']['visitor_category']
        );

        // A member's guest tapped none of the four tiles, so there is no badge.
        $this->assertNull($entries['Sam Guest']['visitor_category']);
    }

    #[Test]
    public function holding_an_entry_is_the_only_decision_the_desk_can_record(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $member = $this->member($gym, 'Marcus', 'Reed');

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinute(),
        ]);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$checkIn->id}/review", ['decision' => 'confirmed'])
            ->assertStatus(422);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$checkIn->id}/review", ['decision' => 'denied'])
            ->assertStatus(422);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$checkIn->id}/review", [
                'decision' => 'held',
                'note' => 'Card photo does not match',
            ])
            ->assertOk()
            ->assertJsonPath('data.decision', 'held');

        $checkIn->refresh();

        $this->assertTrue($checkIn->is_manual_override);
        $this->assertSame($owner->id, $checkIn->override_by);
        $this->assertSame('held', $checkIn->desk_hold_state);
        $this->assertSame('Card photo does not match', $checkIn->desk_hold_note);

        $feed = $this->actingAs($owner)->getJson('/dashboard/monitoring/feed');

        $this->assertSame(1, $feed->json('data.stats.on_hold'));
        $this->assertSame('held', $feed->json('data.entries.0.outcome'));
    }

    #[Test]
    public function an_entry_from_another_gym_cannot_be_reviewed(): void
    {
        [, $owner] = $this->gymWithOwner();

        $otherGym = Gym::factory()->create();
        $otherMember = $this->member($otherGym, 'Liam', 'Brooks');

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $otherGym->id,
            'user_id' => $otherMember->id,
        ]);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$checkIn->id}/review", [
                'decision' => 'held',
            ])
            ->assertNotFound();
    }

    #[Test]
    public function a_terminal_marked_online_without_a_recent_heartbeat_reports_as_stale(): void
    {
        [$gym, $owner] = $this->gymWithOwner();

        // last_heartbeat_at is a TIMESTAMP column, so MySQL converts it against
        // the session timezone. Real heartbeats are written by requests that have
        // already applied the gym timezone; do the same here so the seeded rows
        // are stored the way the monitoring request reads them back.
        TenantContext::applyGymTimezone($gym->timezone);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Entrance camera 01',
            'location' => 'Main entrance',
            'device_type' => 'kiosk',
            'status' => 'online',
            'last_heartbeat_at' => now()->subMinutes(45),
        ]);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Kiosk 01',
            'location' => 'Reception',
            'device_type' => 'kiosk',
            'status' => 'online',
            'last_heartbeat_at' => now()->subMinute(),
        ]);

        $devices = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->json('data.devices');

        $states = collect($devices)->pluck('state', 'name')->all();

        $this->assertSame('stale', $states['Entrance camera 01']);
        $this->assertSame('online', $states['Kiosk 01']);
    }
}
