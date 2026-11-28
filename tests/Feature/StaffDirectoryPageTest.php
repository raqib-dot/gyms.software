<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\StaffInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsStaffPayload;
use Tests\TestCase;

class StaffDirectoryPageTest extends TestCase
{
    use RefreshDatabase, ReadsStaffPayload;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Nadia',
            'last_name' => 'Okafor',
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    #[Test]
    public function the_page_ships_a_payload_with_metrics_staff_and_the_role_matrix(): void
    {
        User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Amber',
            'last_name' => 'Hale',
            'email' => 'amber.hale@ironparadise.gym',
            'approved_at' => now(),
            'is_active' => true,
            'two_factor_enabled' => true,
            'last_login_at' => now()->subMinutes(4),
            'last_login_ip' => '203.0.113.9',
        ]);

        $payload = $this->staffPayload(
            $this->actingAs($this->owner)->get(route('settings.staff'))->assertOk()
        );

        $this->assertSame('Staff', $payload['meta']['title']);
        $this->assertSame(
            ['active', 'signed_in', 'classes', 'invites', 'two_factor'],
            array_column($payload['metrics'], 'id')
        );

        $metrics = collect($payload['metrics'])->keyBy('id');
        $this->assertSame(2, $metrics['active']['value']);
        $this->assertSame(1, $metrics['signed_in']['value']);
        $this->assertSame(1, $metrics['two_factor']['value']);
        $this->assertSame(0, $metrics['invites']['value']);

        $trainer = $this->staffRow($payload, 'Amber Hale');
        $this->assertNotNull($trainer);
        $this->assertSame('Coach', $trainer['role']['label']);
        $this->assertSame('amber.hale@ironparadise.gym', $trainer['email']);
        $this->assertSame('AH', $trainer['initials']);
        $this->assertSame('Members + Classes', $trainer['access']['label']);
        $this->assertTrue($trainer['security']['two_factor']);
        $this->assertSame('203.0.113.9', $trainer['last_login_ip']);
        $this->assertSame('active', $trainer['status']['key']);
        $this->assertTrue($trainer['can_manage']);

        $owner = $this->staffRow($payload, 'Nadia Okafor');
        $this->assertSame('Everything', $owner['access']['label']);
        $this->assertFalse($owner['can_manage'], 'The owner cannot act on their own account.');
        $this->assertTrue($owner['is_self']);

        $matrix = collect($payload['roleMatrix']['roles'])->keyBy('key');
        $this->assertSame(1, $matrix['gym_trainer']['headcount']);
        $this->assertSame(
            [true, true, false, false, false, false, false, false],
            array_column($matrix['gym_trainer']['areas'], 'granted'),
            'A coach opens members and classes only.'
        );
        $this->assertSame(
            array_fill(0, 8, true),
            array_column($matrix['gym_owner']['areas'], 'granted')
        );
    }

    #[Test]
    public function a_staff_member_who_has_never_signed_in_is_marked_as_such(): void
    {
        User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Jordan',
            'last_name' => 'Reyes',
            'approved_at' => now(),
            'is_active' => true,
            'last_login_at' => null,
        ]);

        $payload = $this->staffPayload(
            $this->actingAs($this->owner)->get(route('settings.staff'))->assertOk()
        );

        $row = $this->staffRow($payload, 'Jordan Reyes');
        $this->assertSame('never_signed_in', $row['status']['key']);
        $this->assertSame('Never signed in', $row['last_active']['label']);
        $this->assertNull($row['last_active']['iso']);
        $this->assertFalse($row['security']['two_factor']);
        $this->assertSame('Members + Finance +2', $row['access']['label']);
    }

    #[Test]
    public function pending_invitations_and_their_emails_reach_the_payload(): void
    {
        $invitation = StaffInvitation::create([
            'gym_id' => $this->gym->id,
            'invited_by_user_id' => $this->owner->id,
            'email' => 'declan.price@ironparadise.gym',
            'first_name' => 'Declan',
            'last_name' => 'Price',
            'role' => User::ROLE_GYM_COACH,
            'token_hash' => StaffInvitation::hashToken('token-value'),
            'expires_at' => now()->addDays(3),
            'last_sent_at' => now()->subHour(),
        ]);

        $payload = $this->staffPayload(
            $this->actingAs($this->owner)->get(route('settings.staff'))->assertOk()
        );

        $this->assertCount(1, $payload['invitations']);
        $row = $payload['invitations'][0];
        $this->assertSame('Declan Price', $row['name']);
        $this->assertSame('Coach', $row['role']['label']);
        $this->assertFalse($row['expired']);
        $this->assertSame(route('settings.staff.resend', $invitation), $row['urls']['resend']);
        $this->assertSame(1, collect($payload['metrics'])->firstWhere('id', 'invites')['value']);
    }

    #[Test]
    public function classes_today_are_reported_against_the_coach_taking_them(): void
    {
        $gym = $this->gymWithClasses();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $coach = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Maya',
            'last_name' => 'Shah',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Spin', 'max_capacity' => 12]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'trainer_id' => $coach->id,
            'starts_at' => now()->setTime(9, 0),
            'ends_at' => now()->setTime(10, 0),
            'max_capacity' => 12,
            'booked_count' => 8,
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'trainer_id' => null,
            'starts_at' => now()->setTime(18, 0),
            'ends_at' => now()->setTime(19, 0),
        ]);

        $payload = $this->staffPayload(
            $this->actingAs($owner)->get(route('settings.staff'))->assertOk()
        );

        $this->assertSame(2, $payload['classesToday']['total']);
        $this->assertSame(1, $payload['classesToday']['unassigned']);
        $this->assertSame(2, collect($payload['metrics'])->firstWhere('id', 'classes')['value']);

        $row = $this->staffRow($payload, 'Maya Shah');
        $this->assertSame(1, $row['today']['count']);
        $this->assertSame('Spin', $row['today']['sessions'][0]['name']);
        $this->assertSame(8, $row['today']['sessions'][0]['booked']);
        $this->assertSame(12, $row['today']['sessions'][0]['capacity']);
    }

    #[Test]
    public function classes_are_left_out_when_the_gym_package_does_not_include_them(): void
    {
        $payload = $this->staffPayload(
            $this->actingAs($this->owner)->get(route('settings.staff'))->assertOk()
        );

        $this->assertNull($payload['classesToday']);
        $this->assertNull($payload['routes']['classes']);
    }

    #[Test]
    public function the_activity_tab_lists_staff_edits_without_leaking_secret_fields(): void
    {
        $manager = User::factory()->gymManager()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Lucas',
            'last_name' => 'Green',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Rosa',
            'last_name' => 'Vale',
        ]);

        AuditLog::create([
            'gym_id' => $this->gym->id,
            'user_id' => $manager->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => ['phone' => '0700 000 001', 'password' => 'old-hash'],
            'new_values' => ['phone' => '0700 000 002', 'password' => 'new-hash'],
            'ip_address' => '198.51.100.4',
        ]);

        $payload = $this->staffPayload(
            $this->actingAs($this->owner)->get(route('settings.staff'))->assertOk()
        );

        $entry = $payload['activity']['rows'][0];
        $this->assertSame('Lucas Green', $entry['actor']);
        $this->assertSame('Updated', $entry['event']);
        $this->assertSame('Rosa Vale', $entry['subject']);
        $this->assertSame(['phone'], $entry['fields']);
        $this->assertSame('198.51.100.4', $entry['ip']);
        $this->assertStringNotContainsString('password', json_encode($entry));
    }

    #[Test]
    public function the_activity_endpoint_pages_and_filters_by_staff_member(): void
    {
        $manager = User::factory()->gymManager()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Sasha',
            'last_name' => 'Wright',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        foreach ([$this->owner->id, $manager->id] as $actorId) {
            AuditLog::create([
                'gym_id' => $this->gym->id,
                'user_id' => $actorId,
                'auditable_type' => User::class,
                'auditable_id' => $actorId,
                'event' => AuditLog::EVENT_UPDATED,
                'old_values' => ['notes' => 'a'],
                'new_values' => ['notes' => 'b'],
            ]);
        }

        $response = $this->actingAs($this->owner)
            ->getJson(route('settings.staff.activity', ['user' => $manager->id]))
            ->assertOk();

        $this->assertSame(1, $response->json('pagination.total'));
        $this->assertSame('Sasha Wright', $response->json('rows.0.actor'));
        $this->assertSame($manager->id, $response->json('filters.user'));
        $this->assertCount(2, $response->json('actors'));
    }

    #[Test]
    public function only_the_gym_owner_reaches_the_page_and_the_activity_endpoint(): void
    {
        $manager = User::factory()->gymManager()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($manager)->get(route('settings.staff'))->assertForbidden();
        $this->actingAs($manager)->getJson(route('settings.staff.activity'))->assertForbidden();
    }

    #[Test]
    public function staff_from_another_gym_never_appear(): void
    {
        $otherGym = Gym::factory()->create();
        User::factory()->trainer()->create([
            'gym_id' => $otherGym->id,
            'first_name' => 'Elsewhere',
            'last_name' => 'Coach',
            'approved_at' => now(),
        ]);

        $payload = $this->staffPayload(
            $this->actingAs($this->owner)->get(route('settings.staff'))->assertOk()
        );

        $this->assertNull($this->staffRow($payload, 'Elsewhere Coach'));
        $this->assertCount(1, $payload['staff']);
    }

    #[Test]
    public function the_role_change_and_removal_endpoints_answer_json_for_the_react_page(): void
    {
        $coach = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->putJson(route('settings.staff.update', $coach), ['role' => User::ROLE_GYM_FRONT_DESK])
            ->assertOk()
            ->assertJson(['tone' => 'success', 'message' => 'Staff role updated.']);

        $this->assertSame(User::ROLE_GYM_FRONT_DESK, $coach->fresh()->role);

        $this->actingAs($this->owner)
            ->deleteJson(route('settings.staff.remove', $coach))
            ->assertOk()
            ->assertJson(['tone' => 'success']);

        $this->assertSoftDeleted('users', ['id' => $coach->id]);
    }

    #[Test]
    public function a_refused_role_change_comes_back_as_a_json_error(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.staff.update', $this->owner), ['role' => User::ROLE_GYM_MANAGER])
            ->assertStatus(422)
            ->assertJson(['tone' => 'error', 'message' => 'Cannot change the gym owner role.']);
    }

    private function gymWithClasses(): Gym
    {
        $package = GymPackage::create([
            'code' => 'classes-'.uniqid(),
            'name' => 'Classes package',
            'description' => 'Package with classes switched on',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => ['classes' => true],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
        ]);
    }
}
