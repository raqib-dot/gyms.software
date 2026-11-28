<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Mail\MemberCredentialsMail;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Adding a member with a plan that had been switched off (or a plan id from
 * another gym) created the member and emailed them their login, then failed
 * with a 404 when it looked the plan up. Staff saw an error, and trying again
 * failed with "The email has already been taken." The plan is now checked
 * before anything is saved or sent.
 */
class MemberCreateWithUnavailablePlanTest extends TestCase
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
    public function a_plan_switched_off_while_the_form_was_open_is_refused_before_the_member_is_saved(): void
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'is_active' => false,
        ]);

        $this->assertRefusedWithoutSideEffects($plan->id, 'stale.plan@example.test');
    }

    #[Test]
    public function another_gyms_plan_is_refused_before_the_member_is_saved(): void
    {
        $otherGym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $otherGym->id,
            'is_active' => true,
        ]);

        $this->assertRefusedWithoutSideEffects($plan->id, 'foreign.plan@example.test');
    }

    #[Test]
    public function after_picking_a_live_plan_the_same_email_goes_through(): void
    {
        $stale = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'is_active' => false]);
        $live = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'is_active' => true]);

        $this->actingAs($this->owner)
            ->postJson(route('members.store'), $this->payload('retry@example.test', $stale->id))
            ->assertStatus(422);

        $this->actingAs($this->owner)
            ->postJson(route('members.store'), $this->payload('retry@example.test', $live->id))
            ->assertOk()
            ->assertJsonStructure(['redirect', 'member' => ['id']]);

        $member = User::query()->where('email', 'retry@example.test')->firstOrFail();
        $this->assertSame((int) $live->id, (int) $member->memberships()->firstOrFail()->membership_plan_id);
        Mail::assertSent(MemberCredentialsMail::class, 1);
    }

    private function assertRefusedWithoutSideEffects(int $planId, string $email): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('members.store'), $this->payload($email, $planId))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['membership_plan_id']);

        $this->assertDatabaseMissing('users', ['email' => $email]);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $email, int $planId): array
    {
        return [
            'first_name' => 'Plan',
            'last_name' => 'Check',
            'email' => $email,
            'date_of_birth' => '1990-05-05',
            'transactional_consent' => true,
            'membership_plan_id' => $planId,
        ];
    }
}
