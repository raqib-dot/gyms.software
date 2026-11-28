<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Inputs that reached the database without the bound it needs: a plan price
 * too big for its column came back as a 500, and a class session could be
 * moved into the past and stay "scheduled".
 */
class PlanAndSessionInputBoundsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse('2026-09-26 15:30:00'));
    }

    #[Test]
    public function a_plan_price_too_big_to_store_is_refused_not_a_server_error(): void
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), [
                'name' => 'Huge',
                'price' => 99999999999,
                'billing_period' => 'yearly',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');

        $this->assertSame(0, MembershipPlan::query()->where('name', 'Huge')->count());
    }

    #[Test]
    public function a_joining_fee_too_big_to_store_is_refused_on_edit(): void
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Bounds',
            'price' => 10,
            'joining_fee' => 5,
            'billing_period' => 'monthly',
        ]);

        $this->actingAs($owner)
            ->putJson(route('memberships.plans.update', $plan), [
                'name' => 'Bounds',
                'price' => 10,
                'billing_period' => 'monthly',
                'joining_fee' => 1e12,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('joining_fee');

        $this->assertSame('5.00', (string) $plan->fresh()->joining_fee);
    }

    #[Test]
    public function the_largest_price_the_column_holds_is_still_accepted(): void
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), [
                'name' => 'Biggest',
                'price' => 99999999.99,
                'joining_fee' => 99999999.99,
                'billing_period' => 'yearly',
            ])
            ->assertSuccessful();

        $this->assertSame('99999999.99', (string) MembershipPlan::query()->where('name', 'Biggest')->value('price'));
    }

    #[Test]
    public function a_session_cannot_be_moved_into_the_past(): void
    {
        [$staff, $schedule] = $this->futureSession();

        $this->actingAs($staff)
            ->putJson(route('classes.schedules.update', $schedule), [
                'date' => '2020-01-01',
                'start_time' => '07:15',
                'duration_minutes' => 60,
                'max_capacity' => 3,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');

        $this->assertSame('2026-09-29 10:00:00', $schedule->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_session_can_still_be_moved_to_a_later_time(): void
    {
        [$staff, $schedule] = $this->futureSession();

        $this->actingAs($staff)
            ->putJson(route('classes.schedules.update', $schedule), [
                'date' => '2026-09-30',
                'start_time' => '07:15',
                'duration_minutes' => 60,
                'max_capacity' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Session updated.');

        $this->assertSame('2026-09-30 07:15:00', $schedule->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_session_that_already_ran_can_be_saved_at_its_own_time(): void
    {
        [$staff, $schedule] = $this->futureSession();
        $schedule->forceFill([
            'starts_at' => Carbon::parse('2026-09-20 10:00:00'),
            'ends_at' => Carbon::parse('2026-09-20 11:00:00'),
        ])->save();

        $this->actingAs($staff)
            ->putJson(route('classes.schedules.update', $schedule), [
                'date' => '2026-09-20',
                'start_time' => '10:00',
                'duration_minutes' => 60,
                'max_capacity' => 3,
                'notes' => 'Two people came late.',
            ])
            ->assertOk();

        $this->assertSame('Two people came late.', $schedule->fresh()->notes);
    }

    /**
     * @return array{0: User, 1: ClassSchedule}
     */
    private function futureSession(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'class-bounds-'.uniqid(),
            'name' => 'Class Scheduling',
            'description' => 'Classes-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => true],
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

        $staff = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create(['gym_id' => $gym->id, 'is_active' => true]);

        $startsAt = Carbon::parse('2026-09-29 10:00:00');
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $staff->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'max_capacity' => 10,
            'status' => 'scheduled',
        ]);

        return [$staff, $schedule];
    }
}
