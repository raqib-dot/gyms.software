<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardActivityFailedAttemptSnapshotTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function failed_unknown_pin_attempt_is_visible_in_activity_live_snapshot(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $failedAttempt = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'check_in_method' => 'pin',
            'is_guest' => true,
            'guest_name' => 'Incorrect PIN Entry',
            'is_valid' => false,
            'checked_in_at' => now()->subSeconds(20),
        ]);

        $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

        $response->assertOk();
        $this->assertSame($failedAttempt->id, $response->json('data.current_sign_in.id'));
        $this->assertSame('Incorrect PIN Entry', $response->json('data.current_sign_in.name'));
        $this->assertSame('failed', $response->json('data.current_sign_in.check_in_status'));
        $this->assertSame('invalid_pin', $response->json('data.current_sign_in.failure_reason_key'));
    }

    #[Test]
    public function failed_qr_no_membership_attempt_uses_member_name_in_activity_live_snapshot(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Hamza',
            'last_name' => 'Amin',
        ]);

        $failedAttempt = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'failure_reason' => 'no_membership',
            'check_in_method' => 'qr_code',
            'is_valid' => false,
            'checked_in_at' => now()->subSeconds(20),
        ]);

        $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

        $response->assertOk();
        $this->assertSame($failedAttempt->id, $response->json('data.current_sign_in.id'));
        $this->assertSame($member->full_name, $response->json('data.current_sign_in.name'));
        $this->assertSame('failed', $response->json('data.current_sign_in.check_in_status'));
        $this->assertSame('no_membership', $response->json('data.current_sign_in.failure_reason_key'));
        $this->assertSame('No active membership', $response->json('data.current_sign_in.membership_status_label'));
    }

    #[Test]
    public function failed_invalid_qr_attempt_includes_entered_code_metadata_in_activity_live_snapshot(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $previousMember = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $previousSignIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $previousMember->id,
            'status' => 'success',
            'check_in_method' => 'pin',
            'checked_in_at' => now()->subMinutes(3),
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Aisha',
            'last_name' => 'Noor',
        ]);

        $failedAttempt = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'failure_reason' => 'invalid_qr_code',
            'check_in_method' => 'qr_code',
            'guest_reason_for_visit' => json_encode([
                'qr_code' => 'MANUAL-001',
                'entry_mode' => 'manual',
            ]),
            'is_valid' => false,
            'checked_in_at' => now()->subMinute(),
        ]);

        $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

        $response->assertOk();
        $this->assertSame($failedAttempt->id, $response->json('data.current_sign_in.id'));
        $this->assertSame($previousSignIn->id, $response->json('data.last_sign_in.id'));
        $this->assertSame($member->full_name, $response->json('data.current_sign_in.name'));
        $this->assertSame('MANUAL-001', $response->json('data.current_sign_in.attempted_code'));
        $this->assertSame('manual', $response->json('data.current_sign_in.attempted_code_source'));
    }
}
