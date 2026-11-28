<?php

namespace Tests\Feature;

use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminReachTemplatesPageTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        config()->set('cluster.node_role', 'admin');

        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    public function test_index_payload_lists_synced_defaults_with_real_metadata(): void
    {
        $admin = $this->softwareAdmin();

        $response = $this->actingAs($admin)->get(route('admin.reach.templates.index'));

        $response->assertOk();
        $response->assertSee('Email Templates');

        $payload = $response->viewData('reachTemplatesPayload');

        // Visiting the page syncs the default automation templates into the DB,
        // so the payload must contain them with real subjects from the library.
        $welcome = collect($payload['templates'])->firstWhere('name', 'Automation - Gym welcome email');
        $this->assertNotNull($welcome);
        $this->assertSame('system', $welcome['type']);
        $this->assertSame('onboarding', $welcome['category']);
        $this->assertStringContainsString('activate your 1-month trial', $welcome['subject']);
        $this->assertNotEmpty($welcome['routes']['edit']);
        $this->assertNotEmpty($welcome['routes']['preview']);

        $this->assertSame(count($payload['templates']), $payload['stats']['total']);
        $this->assertGreaterThan(0, $payload['stats']['system']);
        $this->assertNotNull($payload['stats']['lastUpdatedAt']);
    }

    public function test_index_payload_marks_custom_templates_and_automation_usage(): void
    {
        $admin = $this->softwareAdmin();

        $custom = ReachEmailTemplate::withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'name' => 'January promo blast',
            'subject' => 'New year, new offer at {{gym_name}}',
            'html' => '<p>Promo</p>',
            'created_by_user_id' => $admin->id,
        ]);

        ReachAutomationSetting::withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'automation_key' => 'gym_welcome',
            'enabled' => true,
            'reach_email_template_id' => $custom->id,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.reach.templates.index'));
        $response->assertOk();

        $payload = $response->viewData('reachTemplatesPayload');
        $row = collect($payload['templates'])->firstWhere('name', 'January promo blast');

        $this->assertNotNull($row);
        $this->assertSame('custom', $row['type']);
        $this->assertSame('custom', $row['category']);
        $this->assertSame(['gym_welcome'], $row['automations']);
        $this->assertGreaterThanOrEqual(1, $payload['stats']['custom']);
        $this->assertGreaterThanOrEqual(1, $payload['stats']['usedInAutomations']);
    }
}
