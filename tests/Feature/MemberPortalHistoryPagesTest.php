<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPortalHistoryPagesTest extends TestCase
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

    public function test_member_can_view_visits_billing_and_profile_pages(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'phone' => '07123456789',
            'address_line_1' => '1 High Street',
            'city' => 'Leeds',
            'emergency_contact_name' => 'Amina Doe',
            'emergency_contact_phone' => '07000000000',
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
            'location' => 'Front Desk',
        ]);

        Payment::factory()->forMembership($membership)->succeeded()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'amount' => 55,
            'processed_at' => now()->subDays(2),
        ]);

        $visitsResponse = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/visits')
            ->assertOk()
            ->assertSee('id="member-visits-root"', false);

        $visitsPayload = $this->decodeJsonIslandProps($visitsResponse->getContent(), 'member-visits-props');
        $this->assertSame('Front Desk', $visitsPayload['recent']['rows'][0]['location']);

        $billingResponse = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk()
            ->assertSee('id="member-billing-root"', false);

        $billingPayload = $this->decodeJsonIslandProps($billingResponse->getContent(), 'member-billing-props');
        $this->assertSame('billing', $billingPayload['nav']['active']);
        $this->assertSame('Unlimited', $billingPayload['membership']['plan_name']);
        $this->assertSame('£55.00', $billingPayload['payments']['rows'][0]['amount_label']);
        $this->assertSame('Paid', $billingPayload['payments']['rows'][0]['status']['label']);

        $profileResponse = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/profile')
            ->assertOk()
            ->assertSee('id="member-profile-root"', false);

        $profilePayload = $this->decodeJsonIslandProps($profileResponse->getContent(), 'member-profile-props');
        $this->assertSame('profile', $profilePayload['nav']['active']);
        $this->assertSame((string) $member->email, $profilePayload['contact']['email']);
        $this->assertSame('Amina Doe', $profilePayload['contact']['fields']['emergency_contact_name']);
        $this->assertSame('07123456789', $profilePayload['contact']['fields']['phone']);
    }

    public function test_member_history_pages_render_empty_states_for_new_member_with_inactive_membership(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Starter',
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $emptyVisitsResponse = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/visits')
            ->assertOk();

        $emptyVisitsPayload = $this->decodeJsonIslandProps($emptyVisitsResponse->getContent(), 'member-visits-props');
        $this->assertSame([], $emptyVisitsPayload['recent']['rows']);
        $this->assertStringContainsString('No visits yet', $emptyVisitsPayload['t']['empty']);

        $emptyBillingResponse = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk();

        $emptyBillingPayload = $this->decodeJsonIslandProps($emptyBillingResponse->getContent(), 'member-billing-props');
        $this->assertSame([], $emptyBillingPayload['payments']['rows']);
        $this->assertFalse($emptyBillingPayload['membership']['status']['ok']);
        $this->assertStringContainsString('No payments yet', $emptyBillingPayload['t']['no_payments']);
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
