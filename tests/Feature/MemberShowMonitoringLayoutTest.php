<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberShowMonitoringLayoutTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function member_show_payload_includes_photo_attendance_pin_and_qr(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-02-20 12:00:00'));
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'photo_path' => 'member-photos/' . $gym->id . '/test.jpg',
            'pin_code' => User::encodePinForStorage('12345'),
        ]);
        Storage::disk('local')->put($member->photo_path, 'photo');

        $timestamps = [];
        for ($i = 0; $i < 13; $i++) {
            $checkedInAt = now()->subMinutes($i);
            $timestamps[] = $checkedInAt;

            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'checked_in_at' => $checkedInAt,
                'status' => 'success',
                'check_in_method' => 'pin',
            ]);
        }

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertOk();
        $response->assertSee('member-view-root', false);
        $response->assertSee($member->photo_url, false);
        $response->assertSee('"total":13', false);
        $response->assertSee('"pin":"12345"', false);
        $response->assertSee('Sign-in QR Code');
        $response->assertSee('"qr":{', false);

        Carbon::setTestNow();
    }

    #[Test]
    public function member_edit_page_displays_photo_and_key_identity_details(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'photo_path' => 'member-photos/' . $gym->id . '/member-edit.jpg',
            'member_number' => 'M-00148',
        ]);
        Storage::disk('local')->put($member->photo_path, 'photo');

        $this->actingAs($owner);

        $response = $this->get(route('members.edit', $member));

        $response->assertOk();
        // The edit page is React-rendered, so identity details live in the payload.
        $response->assertSee('member-edit-props', false);
        $payload = $response->viewData('memberEditPayload');
        $this->assertSame($member->photo_url, $payload['member']['photoUrl']);
        $this->assertSame('M-00148', $payload['member']['memberId']);
        $this->assertTrue($payload['accessMethods']['photoId']);
    }

    #[Test]
    public function member_create_page_marks_date_of_birth_as_required(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        // The create page is React-rendered, so the label lives client-side;
        // the page serves the payload and the store endpoint enforces the rule.
        $response = $this->get(route('members.create'));

        $response->assertOk();
        $response->assertSee('member-create-props', false);

        $this->post(route('members.store'), [
            'first_name' => 'No',
            'last_name' => 'Birthday',
            'email' => 'no.birthday@example.com',
            'transactional_consent' => '1',
        ])->assertSessionHasErrors('date_of_birth');
    }

    #[Test]
    public function member_show_includes_manage_membership_action_for_active_membership(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(5),
            'end_date' => now()->addDays(25),
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertOk();
        $response->assertSee('Manage Membership');
        $response->assertSee('"manageMembership":"' . route('memberships.show', $membership, false) . '"', false);
    }

    #[Test]
    public function member_show_sends_a_paused_member_to_their_paused_membership_not_add_membership(): void
    {
        // The create page refuses a member with a paused membership, so the
        // member page must not offer "Add Membership" for them.
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $paused = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PAUSED,
            'start_date' => now()->subDays(20),
            'end_date' => now()->addDays(40),
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertOk();
        $response->assertViewHas('memberViewPayload', function (array $payload) use ($paused): bool {
            $keys = array_column($payload['moreActions'], 'key');
            $manage = collect($payload['moreActions'])->firstWhere('key', 'manage_membership');

            return $payload['urls']['manageMembership'] === route('memberships.show', $paused, false)
                && $payload['urls']['addMembership'] === null
                && ! in_array('add_membership', $keys, true)
                && ($manage['url'] ?? null) === route('memberships.show', $paused, false);
        });
    }

    #[Test]
    public function member_show_offers_add_membership_when_the_member_has_none(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertOk();
        $response->assertViewHas('memberViewPayload', function (array $payload) use ($member): bool {
            $keys = array_column($payload['moreActions'], 'key');

            return $payload['urls']['manageMembership'] === null
                && $payload['urls']['addMembership'] === route('memberships.create', ['user_id' => $member->id], false)
                && in_array('add_membership', $keys, true);
        });
    }
}
