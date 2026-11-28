<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPortalDashboardTest extends TestCase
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

    public function test_member_dashboard_payload_includes_membership_qr_pin_and_recent_activity(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'pin_code' => User::encodePinForStorage('12345'),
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

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'checked_in_at' => now()->subDay(),
        ]);

        Payment::factory()->forMembership($membership)->succeeded()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'amount' => 55,
            'currency' => 'GBP',
            'processed_at' => now()->subDays(3),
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

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/dashboard');

        $response->assertOk();
        $response->assertSee('id="member-dashboard-root"', false);
        $response->assertSee('id="member-dashboard-props"', false);
        $response->assertSee('data-member-portal-shell="dashboard"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-dashboard-props');

        $this->assertSame('Flex Fitness', $payload['gym']['name']);
        $this->assertSame('dashboard', $payload['nav']['active']);
        $this->assertContains('dashboard', array_column($payload['nav']['items'], 'key'));
        $this->assertContains('classes', array_column($payload['nav']['items'], 'key'));
        $this->assertContains('bookings', array_column($payload['nav']['items'], 'key'));

        $this->assertTrue($payload['membership']['active']);
        $this->assertSame('Unlimited', $payload['membership']['plan_name']);

        $this->assertNotEmpty($payload['qr']['svg']);
        $this->assertTrue($payload['pin']['is_set']);
        $this->assertTrue($payload['pin']['can_reveal']);
        $this->assertSame('12345', $payload['pin']['value']);

        $this->assertSame('Add to Apple Wallet', $payload['qr']['wallet']['apple']['label']);
        $this->assertSame('Add to Google Wallet', $payload['qr']['wallet']['google']['label']);

        $this->assertCount(1, $payload['visits']['items']);
        $this->assertSame('/member/visits', $payload['visits']['view_all_href']);

        $this->assertSame('GBP 55.00', $payload['billing']['latest_payment']['amount_label']);
        $this->assertTrue($payload['billing']['latest_payment']['ok']);
        $this->assertSame('/member/billing', $payload['billing']['manage_href']);

        $this->assertTrue($payload['classes']['enabled']);
        $this->assertSame('HIIT Blast', $payload['classes']['items'][0]['class_name']);
        $this->assertSame('/member/classes', $payload['classes']['book_href']);

        $this->assertNotEmpty($payload['csrf']);
        $this->assertNotEmpty($payload['routes']['logout']);
        $this->assertStringContainsString('Flex Fitness', $payload['footer']['line']);
        $this->assertNotEmpty($payload['locale_switcher']['options']);
    }

    public function test_member_dashboard_payload_reports_inactive_membership_and_hides_classes_when_disabled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/dashboard');

        $response->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-dashboard-props');

        $this->assertFalse($payload['membership']['active']);
        $this->assertFalse($payload['classes']['enabled']);
        $this->assertNotContains('classes', array_column($payload['nav']['items'], 'key'));
        $this->assertNotContains('bookings', array_column($payload['nav']['items'], 'key'));
        $this->assertSame([], $payload['visits']['items']);
        $this->assertNull($payload['billing']['latest_payment']);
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

    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            "JSON island script tag #{$scriptId} not found in response."
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
