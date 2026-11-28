<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPortalBookingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_bookings_page_is_available_when_classes_feature_is_enabled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'HIIT Blast',
        ]);

        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDay()->setTime(18, 0),
        ]);

        ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'confirmed',
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/bookings');

        $response->assertOk();
        $response->assertSee('Upcoming sessions');
        $response->assertSee('HIIT Blast');
        $response->assertSee('Confirmed');
    }

    public function test_bookings_payload_includes_stats_history_and_attendance(): void
    {
        $this->travelTo('2026-05-20 10:00:00');

        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'HIIT Blast',
            'category' => 'hiit',
        ]);

        $makeBooking = function (\Illuminate\Support\Carbon $startsAt, array $attributes) use ($gym, $class, $member, $membership) {
            $schedule = ClassSchedule::factory()->create([
                'gym_id' => $gym->id,
                'gym_class_id' => $class->id,
                'starts_at' => $startsAt,
            ]);

            return ClassBooking::factory()->create(array_merge([
                'gym_id' => $gym->id,
                'class_schedule_id' => $schedule->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
            ], $attributes));
        };

        $makeBooking(now()->addDay()->setTime(18, 0), ['status' => 'confirmed']);
        $makeBooking(now()->subDays(2)->setTime(9, 0), ['status' => 'attended']);
        $makeBooking(now()->subDays(8)->setTime(7, 0), ['status' => 'no_show']);
        $makeBooking(now()->subDays(10)->setTime(7, 0), [
            'status' => 'cancelled',
            'late_cancellation' => true,
            'cancelled_at' => now()->subDays(10),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/bookings');
        $response->assertOk();

        preg_match(
            '/<script[^>]*\bid="member-bookings-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );
        $payload = json_decode($matches[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $payload['stats']['upcoming']['value']);
        $this->assertSame(1, $payload['stats']['attended_month']['value']);
        $this->assertSame(1, $payload['stats']['missed_month']['value']);
        $this->assertSame(4, $payload['stats']['total']['value']);

        $this->assertCount(14, $payload['days']);
        $this->assertCount(1, $payload['upcoming']);
        $this->assertSame('HIIT Blast', $payload['upcoming'][0]['class_name']);
        $this->assertSame('HIIT', $payload['upcoming'][0]['category_label']);
        $this->assertNotNull($payload['upcoming'][0]['cancel_path']);

        $outcomes = array_column($payload['history']['rows'], 'outcome');
        $this->assertCount(3, $payload['history']['rows']);
        $this->assertContains('attended', $outcomes);
        $this->assertContains('missed', $outcomes);
        $this->assertContains('late_cancel', $outcomes);

        $this->assertSame(1, $payload['attendance']['attended']);
        $this->assertSame(1, $payload['attendance']['late_cancel']);
        $this->assertSame(1, $payload['attendance']['missed']);
        $this->assertStringContainsString('33', (string) $payload['attendance']['rate_label']);

        $this->assertSame('HIIT', $payload['favourites'][0]['label']);
        $this->assertSame(3, $payload['favourites'][0]['count']);
    }

    public function test_bookings_nav_is_hidden_and_page_returns_not_found_when_classes_are_disabled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $dashboard = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/dashboard');
        $dashboard->assertOk();

        // The dashboard is a React page: assert against its JSON payload
        // rather than rendered HTML.
        preg_match(
            '/<script[^>]*\bid="member-dashboard-props"[^>]*>(.*?)<\/script>/s',
            $dashboard->getContent(),
            $matches
        );
        $payload = json_decode($matches[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);

        $this->assertFalse($payload['classes']['enabled']);
        $this->assertNotContains('bookings', array_column($payload['nav']['items'], 'key'));
        $this->assertNotContains('classes', array_column($payload['nav']['items'], 'key'));

        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/bookings')
            ->assertNotFound();
    }

    public function test_bookings_page_shows_empty_state_when_member_has_no_bookings(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/bookings');

        $response->assertOk();
        $response->assertSee('No booked classes yet');
    }

    public function test_cancelling_from_the_bookings_page_returns_a_bookings_payload(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Spin Sprint']);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDays(2)->setTime(18, 0),
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'confirmed',
        ]);

        $response = $this->actingAs($member)->postJson(
            'https://flexfitness.gyms.software/member/bookings/' . $booking->id . '/cancel',
            ['context' => 'bookings'],
        );

        $response->assertOk();
        $this->assertIsArray($response->json('payload.upcoming'));
        $this->assertIsArray($response->json('payload.history.rows'));
        $this->assertSame([], $response->json('payload.upcoming'));
        $this->assertSame(0, $response->json('payload.stats.upcoming.value'));
        // The cancelled future booking moves into the history list.
        $this->assertSame('Spin Sprint', $response->json('payload.history.rows.0.class_name'));
        $this->assertDatabaseHas('class_bookings', [
            'id' => $booking->id,
            'status' => 'cancelled',
        ]);
    }

    private function createGymWithPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Member Portal Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }
}
