<?php

namespace Tests\Feature;

use App\Exceptions\MembershipException;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Show on your website" only decides whether the public can pick a plan. A
 * plan that was Active with that switched off (a staff rate, a legacy plan, a
 * duplicated plan just activated) was listed on every staff form and then
 * refused with "This membership plan is not currently available", so nobody
 * could sell it at all. Staff can now give it to a member; the website, kiosk
 * and till lists still leave it out.
 */
class StaffSellHiddenPlanTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Mail::fake();

        $this->gym = Gym::factory()->create();
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function staff_can_sell_a_plan_that_is_not_shown_on_the_website(): void
    {
        $plan = $this->hiddenPlan();
        $member = $this->member();

        $this->actingAs($this->owner)
            ->post(route('memberships.store'), [
                'user_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'payment_method' => 'cash',
            ])
            ->assertSessionMissing('error')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('memberships', [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    #[Test]
    public function a_member_added_with_a_hidden_plan_gets_that_membership(): void
    {
        $plan = $this->hiddenPlan();

        $response = $this->actingAs($this->owner)
            ->postJson(route('members.store'), [
                'first_name' => 'Staff',
                'last_name' => 'Rate',
                'email' => 'staff.rate@example.test',
                'date_of_birth' => '1990-05-05',
                'transactional_consent' => true,
                'membership_plan_id' => $plan->id,
            ])
            ->assertOk();

        $this->assertNull($response->json('warning'));

        $member = User::query()->where('email', 'staff.rate@example.test')->firstOrFail();
        $this->assertSame((int) $plan->id, (int) $member->memberships()->firstOrFail()->membership_plan_id);
    }

    #[Test]
    public function staff_can_move_a_member_onto_a_hidden_plan(): void
    {
        $current = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);
        $hidden = $this->hiddenPlan();
        $membership = $this->cashMembership($current);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.change-plan', $membership), [
                'new_plan_id' => $hidden->id,
                'immediate' => true,
            ])
            ->assertOk();

        $this->assertSame((int) $hidden->id, (int) $membership->fresh()->membership_plan_id);
    }

    #[Test]
    public function a_change_booked_to_a_hidden_plan_is_made_on_its_date(): void
    {
        $current = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);
        $hidden = $this->hiddenPlan();
        $membership = $this->cashMembership($current);
        $membership->forceFill([
            'pending_plan_id' => $hidden->id,
            'plan_change_effective_date' => today()->toDateString(),
        ])->save();

        $this->assertTrue(app(MembershipService::class)->applyPendingPlanChange($membership->fresh()));

        $fresh = $membership->fresh();
        $this->assertSame((int) $hidden->id, (int) $fresh->membership_plan_id);
        $this->assertNull($fresh->pending_plan_id);
    }

    #[Test]
    public function a_plan_that_is_off_out_of_its_dates_or_full_is_still_refused(): void
    {
        $refused = [
            'switched off' => ['is_active' => false],
            'not on sale yet' => ['available_from' => now()->addWeek()],
            'no longer on sale' => ['available_until' => now()->subDay()],
            'full' => ['max_members' => 10, 'current_member_count' => 10],
        ];

        foreach ($refused as $label => $attributes) {
            $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id] + $attributes);

            try {
                app(MembershipService::class)->createMembership($this->member(), $plan, ['payment_method' => 'cash']);
                $this->fail("A plan that is {$label} should have been refused.");
            } catch (MembershipException $e) {
                $this->assertSame(MembershipException::planNotAvailable()->getMessage(), $e->getMessage());
            }
        }
    }

    #[Test]
    public function a_hidden_plan_stays_out_of_the_lists_the_public_picks_from(): void
    {
        $hidden = $this->hiddenPlan();

        $this->assertFalse($hidden->isAvailable());
        $this->assertFalse(
            MembershipPlan::query()->withoutGlobalScopes()->available()->whereKey($hidden->id)->exists()
        );
    }

    private function hiddenPlan(): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Staff rate',
            'is_active' => true,
            'is_visible' => false,
            'renewal_collection' => 'at_gym',
        ]);
    }

    private function member(): User
    {
        return User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
    }

    private function cashMembership(MembershipPlan $plan): Membership
    {
        return Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member()->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => today()->subDays(10)->toDateString(),
            'end_date' => today()->addDays(20)->toDateString(),
        ]);
    }
}
