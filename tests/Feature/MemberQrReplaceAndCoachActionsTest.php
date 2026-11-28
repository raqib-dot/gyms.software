<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsMembersPayload;
use Tests\TestCase;

/**
 * The member page: "Generate New QR" really switches the old code off, and a
 * coach is only offered what a coach is allowed to do.
 */
class MemberQrReplaceAndCoachActionsTest extends TestCase
{
    use ReadsMembersPayload;
    use RefreshDatabase;

    private Gym $gym;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        $this->travelTo(Carbon::parse('2026-09-27 10:00:00', 'UTC'));

        $package = GymPackage::query()->create([
            'code' => 'qr-'.Str::lower((string) Str::uuid()),
            'name' => 'QR Package',
            'description' => 'Package for the member page tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => ['kiosk_qr_code' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create(['gym_package_id' => $package->id]);

        $this->member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'first_name' => 'Nadia',
            'last_name' => 'Okafor',
        ]);

        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'price' => 30]);
        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(25)->toDateString(),
        ]);
    }

    #[Test]
    public function generating_a_new_qr_stops_the_old_code_working(): void
    {
        $owner = $this->staff('gymOwner');

        // A code shown last week, say on a card that has since been lost.
        $oldCode = MemberQrPayload::build((int) $this->member->id, (int) $this->gym->id, now()->subWeek()->timestamp);
        $this->assertIsArray(MemberQrPayload::decode($oldCode));

        $response = $this->actingAs($owner)->post(route('members.regenerate-qr', $this->member));
        $response->assertRedirect(route('members.show', $this->member));

        $this->assertNull(MemberQrPayload::decode($oldCode), 'The old code still works.');

        // The new code, and any code the member page or portal shows from
        // now on, works.
        $newCode = (string) session('generated_sign_in_qr_payload');
        $this->assertSame((int) $this->member->id, MemberQrPayload::decode($newCode)['member_id'] ?? null);

        $this->travel(5)->minutes();
        $this->assertIsArray(MemberQrPayload::decode(
            MemberQrPayload::build((int) $this->member->id, (int) $this->gym->id)
        ));

        // Another member's codes are not touched.
        $other = User::factory()->member()->create(['gym_id' => $this->gym->id]);
        $this->assertIsArray(MemberQrPayload::decode(
            MemberQrPayload::build((int) $other->id, (int) $this->gym->id, now()->subWeek()->timestamp)
        ));
    }

    #[Test]
    public function a_coach_is_not_offered_check_in_or_other_changes_on_members(): void
    {
        $coach = $this->staff('trainer');

        $row = $this->memberRow(
            $this->actingAs($coach)->get(route('members.index'))->assertOk(),
            'Nadia Okafor',
        );
        $this->assertNotNull($row);
        $this->assertFalse($row['can']['check_in'], 'A coach is offered Check in, which the server refuses.');

        // The endpoint still refuses a coach.
        $this->actingAs($coach)
            ->postJson(route('members.check-in', $this->member))
            ->assertForbidden();

        $page = $this->actingAs($coach)->get(route('members.show', $this->member))->assertOk()
            ->viewData('memberViewPayload');

        $this->assertSame([], $page['actions']);
        $this->assertNull($page['urls']['edit']);
        $this->assertNull($page['qr']['regenerateUrl']);
        $this->assertNotContains('manual_email', array_column($page['moreActions'], 'key'));
    }

    #[Test]
    public function the_desk_is_offered_check_in_but_not_delete(): void
    {
        $desk = $this->staff('frontDesk');

        $row = $this->memberRow(
            $this->actingAs($desk)->get(route('members.index'))->assertOk(),
            'Nadia Okafor',
        );
        $this->assertTrue($row['can']['check_in']);

        $page = $this->actingAs($desk)->get(route('members.show', $this->member))->assertOk()
            ->viewData('memberViewPayload');

        $keys = array_column($page['actions'], 'key');
        $this->assertSame(['edit', 'reset_pin', 'send_welcome', 'check_in'], $keys);

        $owner = $this->staff('gymOwner');
        $ownerPage = $this->actingAs($owner)->get(route('members.show', $this->member))->assertOk()
            ->viewData('memberViewPayload');
        $this->assertContains('delete', array_column($ownerPage['actions'], 'key'));
    }

    private function staff(string $state): User
    {
        return User::factory()->{$state}()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
