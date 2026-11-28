<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPortalCardTest extends TestCase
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

    public function test_card_payload_includes_card_details_and_recent_activity(): void
    {
        $gym = $this->createGymWithPackage();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'member_number' => 'IP-0042',
            'pin_code' => User::encodePinForStorage('12345'),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subMonths(3)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addWeeks(2)->toDateString(),
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'checked_in_at' => now()->subDay(),
        ]);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'checked_in_at' => now()->subDays(2),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/card');

        $response->assertOk();
        $response->assertSee('id="member-card-root"', false);
        $response->assertSee('id="member-card-props"', false);
        $response->assertSee('data-member-portal-shell="card"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-card-props');

        $this->assertSame('card', $payload['nav']['active']);
        $this->assertSame('Flex Fitness', $payload['gym']['name']);

        $this->assertTrue($payload['hero']['status']['ok']);
        $this->assertSame('Active membership', $payload['hero']['status']['label']);

        $this->assertSame('IP-0042', $payload['card']['member_number']);
        $this->assertSame('Unlimited', $payload['card']['plan_name']);
        $this->assertTrue($payload['card']['active']);
        $this->assertNotEmpty($payload['card']['qr_svg']);

        $details = $payload['details'];
        $this->assertSame('Membership details', $details['title']);
        $this->assertSame('/member/billing', $details['billing_href']);
        $this->assertTrue($details['plan']['ok']);
        $this->assertSame('Unlimited', $details['plan']['name']);

        $rowsByKey = collect($details['rows'])->keyBy('key');
        $this->assertNotEmpty($rowsByKey['since']['value']);
        $this->assertSame('Next billing date', $rowsByKey['billing']['label']);
        $this->assertNotEmpty($rowsByKey['billing']['value']);
        $this->assertSame('Monthly', $rowsByKey['type']['value']);
        $this->assertSame('Flex Fitness', $rowsByKey['gym']['value']);
        $this->assertTrue($rowsByKey['status']['ok']);
        $this->assertSame('IP-0042', $rowsByKey['member_id']['value']);

        $this->assertSame('2 visits in the last 7 days', $payload['activity']['subtitle']);
        $this->assertCount(2, $payload['activity']['items']);
        $this->assertSame('/member/visits', $payload['activity']['view_all_href']);

        $this->assertTrue($payload['pin']['is_set']);
        $this->assertSame('12345', $payload['pin']['value']);

        $statusRows = collect($payload['access_status']['rows'])->keyBy('key');
        $this->assertTrue($statusRows['qr']['ok']);
        $this->assertTrue($statusRows['membership']['ok']);
        $this->assertTrue($statusRows['pin']['ok']);
    }

    public function test_card_payload_reports_inactive_membership(): void
    {
        $gym = $this->createGymWithPackage();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/card');

        $response->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-card-props');

        $this->assertFalse($payload['hero']['status']['ok']);
        $this->assertSame('No active membership', $payload['hero']['status']['label']);
        $this->assertFalse($payload['card']['active']);
        $this->assertFalse($payload['details']['plan']['ok']);

        $rowsByKey = collect($payload['details']['rows'])->keyBy('key');
        $this->assertSame('Valid through', $rowsByKey['billing']['label']);
        $this->assertFalse($rowsByKey['status']['ok']);

        $this->assertSame('No visits in the last 7 days', $payload['activity']['subtitle']);
        $this->assertSame([], $payload['activity']['items']);

        $statusRows = collect($payload['access_status']['rows'])->keyBy('key');
        $this->assertFalse($statusRows['membership']['ok']);
    }

    private function createGymWithPackage(): Gym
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
            'features' => ['classes_enabled' => true],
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
