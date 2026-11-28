<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReachAutomationsReactPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_automations_page_uses_react_shell_and_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->withoutVite();

        $response = $this->actingAs($admin)->get(route('admin.reach.automations.index'));

        $response->assertOk();
        $response->assertSee('id="reach-automations-root"', false);
        $response->assertSee('id="reach-automations-props"', false);
        $response->assertSee('data-reach-automations-entry="resources/js/reach-automations/index.jsx"', false);
        $response->assertSee('"scope":"admin"', false);
        $response->assertSee('"title":"Email Automations"', false);
        $response->assertSee('"performanceSeries"', false);
        $response->assertSee('"statusBreakdown"', false);
        $response->assertSee('admin/reach/automations', false);
        $response->assertSee('Gym welcome email');
        $response->assertSee('Signup form link');
        $response->assertDontSee('Automation Settings');
    }

    public function test_gym_owner_automations_page_uses_react_shell_and_payload(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'reach-react',
            'name' => 'Reach React',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
                'reach' => true,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->withoutVite();

        $response = $this->actingAs($owner)->get(route('reach.automations.index'));

        $response->assertOk();
        $response->assertSee('id="reach-automations-root"', false);
        $response->assertSee('id="reach-automations-props"', false);
        $response->assertSee('data-reach-automations-entry="resources/js/reach-automations/index.jsx"', false);
        $response->assertSee('"scope":"owner"', false);
        $response->assertSee('"title":"Automations"', false);
        $response->assertSee('/reach/automations', false);
        $response->assertSee('Welcome new member');
        $response->assertSee('Membership expiring soon');
        $response->assertDontSee('Automation Settings');
    }
}
