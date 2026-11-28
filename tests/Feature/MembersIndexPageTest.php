<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Mail\MemberManualEmailMail;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsMembersPayload;
use Tests\TestCase;

class MembersIndexPageTest extends TestCase
{
    use RefreshDatabase, ReadsMembersPayload;

    private Gym $gym;

    private User $owner;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $this->gym = Gym::factory()->create();
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'name' => 'Iron Foundation',
            'visit_limit_per_period' => 16,
        ]);
    }

    #[Test]
    public function the_page_ships_a_payload_with_metrics_filter_options_and_rows(): void
    {
        $this->activeMember('Ada', 'Lovelace');

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $payload = $this->membersPayload($response);

        $this->assertSame('All members', $payload['meta']['title']);
        $this->assertCount(5, $payload['metrics']);
        $this->assertSame(
            ['total', 'active', 'expiring', 'at_risk', 'no_membership'],
            array_column($payload['metrics'], 'id')
        );
        $this->assertCount(12, $payload['metrics'][0]['series']);
        $this->assertSame(1, $payload['metrics'][0]['value']);
        $this->assertSame([['value' => (string) $this->plan->id, 'label' => 'Iron Foundation']], $payload['filterOptions']['plans']);
        $this->assertSame(1, $payload['pagination']['total']);
        $this->assertSame('Ada Lovelace', $payload['members'][0]['name']);
    }

    #[Test]
    public function a_row_reports_access_attendance_and_status_from_real_records(): void
    {
        $member = $this->activeMember('Grace', 'Hopper', [
            'pin_code' => User::encodePinForStorage('48213'),
            'has_biometric_enrolled' => true,
            'fingerprint_enrolled_at' => now()->subMonth(),
            'last_check_in_at' => now()->subHours(3),
        ]);

        foreach (range(1, 4) as $day) {
            CheckIn::factory()->create([
                'gym_id' => $this->gym->id,
                'user_id' => $member->id,
                'checked_in_at' => now()->subDays($day),
                'is_valid' => true,
            ]);
        }

        // A visit outside the 30-day window must not count towards attendance.
        CheckIn::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subDays(45),
            'is_valid' => true,
        ]);

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $row = $this->memberRow($response, 'Grace Hopper');

        $this->assertNotNull($row);
        $this->assertSame('fingerprint_pin', $row['access']['key']);
        $this->assertSame('Fingerprint + PIN', $row['access']['label']);
        $this->assertSame(4, $row['attendance']['visits']);
        $this->assertSame(16, $row['attendance']['target']);
        $this->assertSame('active', $row['status']['key']);
        $this->assertSame('Iron Foundation', $row['membership']['plan']);
        $this->assertStringStartsWith('Today, ', $row['last_check_in']['label']);

        // The policies read columns the table never shows, so a trimmed select
        // list would quietly disable every row action.
        $this->assertTrue($row['can']['edit']);
        $this->assertTrue($row['can']['delete']);
        $this->assertTrue($row['can']['check_in']);
    }

    #[Test]
    public function an_overdue_membership_is_reported_as_overdue_without_the_expiring_chip(): void
    {
        $member = $this->activeMember('Alan', 'Turing');
        $member->activeMembership->update([
            'auto_renew' => true,
            'next_billing_date' => now()->subDays(5)->toDateString(),
        ]);

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $row = $this->memberRow($response, 'Alan Turing');

        $this->assertSame('overdue', $row['status']['key']);
        $this->assertNull($row['membership']['chip']);
    }

    #[Test]
    public function a_pass_that_ran_out_without_renewing_shows_as_expired_with_no_membership(): void
    {
        $member = $this->activeMember('Grace', 'Hopper');
        $ended = now()->subDays(3);
        $member->activeMembership->update([
            'auto_renew' => false,
            'next_billing_date' => $ended->copy()->subDay()->toDateString(),
            'end_date' => $ended->toDateString(),
        ]);

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $row = $this->memberRow($response, 'Grace Hopper');

        $this->assertSame('Iron Foundation - Expired', $row['membership']['plan']);
        $this->assertSame('Ended ' . $ended->format('M j, Y'), $row['membership']['renewal_label']);
        $this->assertNull($row['membership']['chip']);
        $this->assertSame(['key' => 'no_membership', 'label' => 'No membership'], $row['status']);

        $noMembership = $this->getJson(route('members.data', ['status' => 'no_membership']))->assertOk();
        $this->assertSame([$member->id], array_column($noMembership->json('members'), 'id'));

        $overdue = $this->getJson(route('members.data', ['status' => 'overdue']))->assertOk();
        $this->assertSame(0, $overdue->json('pagination.total'));
    }

    #[Test]
    public function a_membership_that_will_lapse_within_the_month_carries_the_expiring_chip(): void
    {
        $member = $this->activeMember('Katherine', 'Johnson');
        $member->activeMembership->update([
            'auto_renew' => false,
            'next_billing_date' => null,
            'end_date' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $row = $this->memberRow($response, 'Katherine Johnson');

        $this->assertSame('active', $row['status']['key']);
        $this->assertSame('Expiring soon', $row['membership']['chip']);
        $this->assertStringStartsWith('Ends ', $row['membership']['renewal_label']);
    }

    #[Test]
    public function an_auto_renewing_membership_billing_soon_is_not_treated_as_expiring(): void
    {
        $member = $this->activeMember('Radia', 'Perlman');
        $member->activeMembership->update([
            'auto_renew' => true,
            'next_billing_date' => now()->addDays(4)->toDateString(),
        ]);

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $payload = $this->membersPayload($response);
        $row = $this->memberRow($response, 'Radia Perlman');

        $this->assertSame('active', $row['status']['key']);
        $this->assertNull($row['membership']['chip']);
        $this->assertStringStartsWith('Renews ', $row['membership']['renewal_label']);

        $expiring = collect($payload['metrics'])->firstWhere('id', 'expiring');
        $this->assertSame(0, $expiring['value']);
    }

    #[Test]
    public function the_last_check_in_column_falls_back_to_the_check_in_table(): void
    {
        // Imported and seeded datasets leave users.last_check_in_at empty even
        // though the check-in rows are there.
        $member = $this->activeMember('Margaret', 'Hamilton', ['last_check_in_at' => null]);

        CheckIn::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subDay()->setTime(18, 12),
            'is_valid' => true,
        ]);

        $response = $this->actingAs($this->owner)->get(route('members.index'))->assertOk();
        $row = $this->memberRow($response, 'Margaret Hamilton');

        $this->assertStringStartsWith('Yesterday, ', $row['last_check_in']['label']);
        $this->assertNotNull($row['last_check_in']['iso']);
    }

    #[Test]
    public function the_data_endpoint_filters_searches_and_paginates(): void
    {
        $this->activeMember('Ada', 'Lovelace');
        $lapsed = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Barbara',
            'last_name' => 'Liskov',
        ]);

        $this->actingAs($this->owner);

        $search = $this->getJson(route('members.data', ['search' => 'Liskov']))->assertOk();
        $this->assertSame(1, $search->json('pagination.total'));
        $this->assertSame('Barbara Liskov', $search->json('members.0.name'));

        $noMembership = $this->getJson(route('members.data', ['status' => 'no_membership']))->assertOk();
        $this->assertSame(1, $noMembership->json('pagination.total'));
        $this->assertSame($lapsed->id, $noMembership->json('members.0.id'));

        $active = $this->getJson(route('members.data', ['status' => 'active']))->assertOk();
        $this->assertSame(1, $active->json('pagination.total'));
        $this->assertSame('Ada Lovelace', $active->json('members.0.name'));

    }

    #[Test]
    public function a_page_past_the_end_shows_the_last_page_that_has_members(): void
    {
        User::factory()->member()->count(21)->create(['gym_id' => $this->gym->id]);

        $this->actingAs($this->owner);

        $second = $this->getJson(route('members.data', ['per_page' => 20, 'page' => 2]))->assertOk();
        $this->assertSame(2, $second->json('pagination.current_page'));
        $this->assertCount(1, $second->json('members'));

        // Deleting the only row on the last page leaves the list asking for a
        // page that no longer exists.
        $this->postJson(route('members.bulk'), ['action' => 'delete', 'ids' => [$second->json('members.0.id')]])
            ->assertOk();

        $after = $this->getJson(route('members.data', ['per_page' => 20, 'page' => 2]))->assertOk();
        $this->assertSame(20, $after->json('pagination.total'));
        $this->assertSame(1, $after->json('pagination.current_page'));
        $this->assertSame(1, $after->json('filters.page'));
        $this->assertCount(20, $after->json('members'));

        $firstPaint = $this->membersPayload($this->get(route('members.index', ['page' => 9]))->assertOk());
        $this->assertSame(1, $firstPaint['pagination']['current_page']);
        $this->assertSame(1, $firstPaint['filters']['page']);
        $this->assertCount(20, $firstPaint['members']);
    }

    #[Test]
    public function the_access_filter_separates_pin_only_members_from_fingerprint_members(): void
    {
        $this->activeMember('Pin', 'Only', ['pin_code' => User::encodePinForStorage('12345')]);
        $this->activeMember('Both', 'Credentials', [
            'pin_code' => User::encodePinForStorage('56781'),
            'has_biometric_enrolled' => true,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('members.data', ['access' => 'pin_only']))
            ->assertOk();

        $this->assertSame(1, $response->json('pagination.total'));
        $this->assertSame('Pin Only', $response->json('members.0.name'));
    }

    #[Test]
    public function members_from_another_gym_never_appear(): void
    {
        $otherGym = Gym::factory()->create();
        User::factory()->member()->create([
            'gym_id' => $otherGym->id,
            'first_name' => 'Someone',
            'last_name' => 'Else',
        ]);
        $this->activeMember('Ada', 'Lovelace');

        $response = $this->actingAs($this->owner)->getJson(route('members.data'))->assertOk();

        $this->assertSame(1, $response->json('pagination.total'));
        $this->assertSame('Ada Lovelace', $response->json('members.0.name'));
    }

    #[Test]
    public function bulk_email_sends_one_message_per_selected_member(): void
    {
        Mail::fake();

        $first = $this->activeMember('Ada', 'Lovelace');
        $second = $this->activeMember('Grace', 'Hopper');

        $response = $this->actingAs($this->owner)
            ->postJson(route('members.bulk'), [
                'action' => 'email',
                'ids' => [$first->id, $second->id],
                'subject' => 'Bank holiday hours',
                'message' => 'We open at 9am on Monday.',
            ])
            ->assertOk();

        $this->assertSame(2, $response->json('count'));
        Mail::assertSent(MemberManualEmailMail::class, 2);
    }

    #[Test]
    public function bulk_change_plan_moves_active_memberships_and_skips_members_without_one(): void
    {
        $target = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'name' => 'Iron Elite',
        ]);

        $withMembership = $this->activeMember('Ada', 'Lovelace');
        $withoutMembership = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Barbara',
            'last_name' => 'Liskov',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('members.bulk'), [
                'action' => 'change_plan',
                'ids' => [$withMembership->id, $withoutMembership->id],
                'plan_id' => $target->id,
            ])
            ->assertOk();

        $this->assertSame(1, $response->json('count'));
        $this->assertSame('No active membership', $response->json('skipped.0.reason'));
        $this->assertSame($target->id, $withMembership->activeMembership->fresh()->membership_plan_id);
    }

    #[Test]
    public function bulk_delete_removes_members_and_their_memberships(): void
    {
        $member = $this->activeMember('Ada', 'Lovelace');
        $membershipId = $member->activeMembership->id;

        $this->actingAs($this->owner)
            ->postJson(route('members.bulk'), ['action' => 'delete', 'ids' => [$member->id]])
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membershipId]);
    }

    #[Test]
    public function the_headline_tiles_count_again_after_a_bulk_delete(): void
    {
        $ada = $this->activeMember('Ada', 'Lovelace');
        $this->activeMember('Grace', 'Hopper');

        $this->actingAs($this->owner);

        // The first page load fills the metrics cache.
        $before = $this->membersPayload($this->get(route('members.index'))->assertOk());
        $this->assertSame(2, collect($before['metrics'])->firstWhere('id', 'total')['value']);
        $this->assertSame(2, collect($before['metrics'])->firstWhere('id', 'active')['value']);

        $this->postJson(route('members.bulk'), ['action' => 'delete', 'ids' => [$ada->id]])->assertOk();

        // A filter change does not pay for the counts.
        $this->assertArrayNotHasKey('metrics', $this->getJson(route('members.data'))->assertOk()->json());

        // After an action the page asks for them, and they are not the cached
        // numbers from before the delete.
        $metrics = collect($this->getJson(route('members.data', ['with_metrics' => 1]))->assertOk()->json('metrics'));
        $this->assertCount(5, $metrics);
        $this->assertSame(1, $metrics->firstWhere('id', 'total')['value']);
        $this->assertSame(1, $metrics->firstWhere('id', 'active')['value']);
        $this->assertCount(12, $metrics->firstWhere('id', 'total')['series']);
    }

    #[Test]
    public function bulk_actions_ignore_ids_belonging_to_another_gym(): void
    {
        Mail::fake();

        $otherGym = Gym::factory()->create();
        $outsider = User::factory()->member()->create(['gym_id' => $otherGym->id]);

        $this->actingAs($this->owner)
            ->postJson(route('members.bulk'), [
                'action' => 'email',
                'ids' => [$outsider->id],
                'subject' => 'Hello',
                'message' => 'Hello',
            ])
            ->assertStatus(422);

        Mail::assertNothingSent();
    }

    #[Test]
    public function a_trainer_cannot_delete_members_in_bulk(): void
    {
        $trainer = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_COACH,
        ]);
        $member = $this->activeMember('Ada', 'Lovelace');

        $this->actingAs($trainer)
            ->postJson(route('members.bulk'), ['action' => 'delete', 'ids' => [$member->id]])
            // A coach has no members.manage, so the route turns them away
            // before any member is looked at.
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $member->id, 'deleted_at' => null]);
    }

    #[Test]
    public function the_export_can_be_narrowed_to_a_selection(): void
    {
        $this->gym->update(['settings' => ['features' => ['member_import_enabled' => true]]]);

        $kept = $this->activeMember('Ada', 'Lovelace', ['email' => 'ada@example.test']);
        $this->activeMember('Grace', 'Hopper', ['email' => 'grace@example.test']);

        $response = $this->actingAs($this->owner)
            ->get(route('members.export', ['ids' => [$kept->id]]))
            ->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringContainsString('ada@example.test', $csv);
        $this->assertStringNotContainsString('grace@example.test', $csv);
    }

    private function activeMember(string $first, string $last, array $attributes = []): User
    {
        $member = User::factory()->member()->create(array_merge([
            'gym_id' => $this->gym->id,
            'first_name' => $first,
            'last_name' => $last,
        ], $attributes));

        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->addMonths(6)->toDateString(),
            'auto_renew' => true,
            'next_billing_date' => now()->addMonths(3)->toDateString(),
        ]);

        return $member->fresh();
    }
}
