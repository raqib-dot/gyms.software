<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReachTemplatesPageTest extends TestCase
{
    use RefreshDatabase;

    private function gymOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'reach-templates',
            'name' => 'Reach Templates',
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

        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    public function test_page_renders_the_react_shell_with_a_payload(): void
    {
        $owner = $this->gymOwner();

        $this->withoutVite();

        $response = $this->actingAs($owner)->get(route('reach.templates.index'));

        $response->assertOk();
        $response->assertSee('id="reach-templates-root"', false);
        $response->assertSee('id="reach-templates-props"', false);
        $response->assertSee('data-reach-templates-entry="resources/js/reach-templates/index.jsx"', false);
        $response->assertSee('"title":"Email Templates"', false);

        // The starter set is seeded on first visit, so the table has rows.
        $this->assertGreaterThan(0, ReachEmailTemplate::query()->where('gym_id', $owner->gym_id)->count());
        $response->assertSee('Welcome', false);
    }

    public function test_rows_report_category_type_and_status_from_real_records(): void
    {
        $owner = $this->gymOwner();

        $this->actingAs($owner)->get(route('reach.templates.index'))->assertOk();

        $response = $this->actingAs($owner)->getJson(route('reach.templates.data'));
        $response->assertOk();

        $rows = collect($response->json('templates'));

        $welcome = $rows->firstWhere('name', 'Welcome — New member');
        $this->assertNotNull($welcome, 'The starter welcome template should be listed.');
        $this->assertSame('welcome', $welcome['category']['key']);
        $this->assertSame('starter', $welcome['type']['key']);
        $this->assertSame('ready', $welcome['status']['key']);
        $this->assertFalse($welcome['can_delete'], 'Starter templates cannot be deleted.');

        // The staff invite template is wired to an enabled automation by the
        // bootstrapper, so it reads as automated and in use.
        $invite = $rows->firstWhere('name', 'Automation — Staff invitation');
        $this->assertNotNull($invite);
        $this->assertSame('automated', $invite['type']['key']);
        $this->assertSame('live', $invite['status']['key']);
        $this->assertSame('Staff invitation', $invite['usage']['note']);
    }

    public function test_campaigns_built_from_a_template_are_counted_as_usage(): void
    {
        $owner = $this->gymOwner();

        $this->actingAs($owner)->get(route('reach.templates.index'))->assertOk();

        $template = ReachEmailTemplate::query()
            ->where('gym_id', $owner->gym_id)
            ->where('name', 'Announcement — General update')
            ->firstOrFail();

        ReachEmailCampaign::query()->create([
            'gym_id' => $owner->gym_id,
            'name' => 'August update',
            'segment_key' => 'all_members',
            'subject' => 'August update',
            'html' => '<p>Hello</p>',
            'source_template_id' => $template->id,
            'status' => 'draft',
        ]);

        $row = collect($this->actingAs($owner)->getJson(route('reach.templates.data'))->json('templates'))
            ->firstWhere('uuid', $template->uuid);

        $this->assertSame(1, $row['usage']['campaigns']);
        $this->assertSame('campaign', $row['usage']['unit']);
        $this->assertSame('live', $row['status']['key']);
        $this->assertFalse($row['can_delete']);
    }

    public function test_search_and_category_filters_narrow_the_table(): void
    {
        $owner = $this->gymOwner();

        $this->actingAs($owner)->get(route('reach.templates.index'))->assertOk();

        $search = $this->actingAs($owner)
            ->getJson(route('reach.templates.data', ['search' => 'Expiring']))
            ->assertOk();

        $this->assertCount(1, $search->json('templates'));
        $this->assertSame('Membership — Expiring soon', $search->json('templates.0.name'));

        $byCategory = $this->actingAs($owner)
            ->getJson(route('reach.templates.data', ['category' => 'membership']))
            ->assertOk();

        $categories = collect($byCategory->json('templates'))->pluck('category.key')->unique()->all();
        $this->assertSame(['membership'], $categories);

        // Tabs and metrics are counted over every template, not the filtered slice.
        $this->assertSame(
            ReachEmailTemplate::query()->where('gym_id', $owner->gym_id)->count(),
            $byCategory->json('tabs.0.count')
        );
    }

    public function test_owner_can_duplicate_a_template(): void
    {
        $owner = $this->gymOwner();

        $this->actingAs($owner)->get(route('reach.templates.index'))->assertOk();

        $template = ReachEmailTemplate::query()
            ->where('gym_id', $owner->gym_id)
            ->where('name', 'Welcome — New member')
            ->firstOrFail();

        $this->actingAs($owner)
            ->postJson(route('reach.templates.duplicate', $template))
            ->assertOk()
            ->assertJsonStructure(['message', 'edit_url']);

        $this->assertDatabaseHas('reach_email_templates', [
            'gym_id' => $owner->gym_id,
            'name' => 'Welcome — New member (copy)',
        ]);
    }

    public function test_starter_and_wired_templates_are_protected_from_deletion(): void
    {
        $owner = $this->gymOwner();

        $this->actingAs($owner)->get(route('reach.templates.index'))->assertOk();

        $starter = ReachEmailTemplate::query()
            ->where('gym_id', $owner->gym_id)
            ->where('name', 'Welcome — New member')
            ->firstOrFail();

        $this->actingAs($owner)
            ->deleteJson(route('reach.templates.destroy', $starter))
            ->assertStatus(422);

        $this->assertDatabaseHas('reach_email_templates', ['id' => $starter->id, 'deleted_at' => null]);

        $own = ReachEmailTemplate::query()->create([
            'gym_id' => $owner->gym_id,
            'name' => 'Offer — Summer bring a friend',
            'subject' => 'Bring a friend this summer',
            'html' => '<p>Hello</p>',
            'created_by_user_id' => $owner->id,
        ]);

        ReachAutomationSetting::query()->create([
            'gym_id' => $owner->gym_id,
            'automation_key' => 'welcome_new_member',
            'enabled' => true,
            'reach_email_template_id' => $own->id,
        ]);

        $this->actingAs($owner)
            ->deleteJson(route('reach.templates.destroy', $own))
            ->assertStatus(422);

        ReachAutomationSetting::query()
            ->where('reach_email_template_id', $own->id)
            ->update(['reach_email_template_id' => null]);

        $this->actingAs($owner)
            ->deleteJson(route('reach.templates.destroy', $own))
            ->assertOk();

        $this->assertSoftDeleted('reach_email_templates', ['id' => $own->id]);
    }

    public function test_a_custom_template_takes_its_category_from_its_own_name(): void
    {
        $owner = $this->gymOwner();

        $this->actingAs($owner)->get(route('reach.templates.index'))->assertOk();

        ReachEmailTemplate::query()->create([
            'gym_id' => $owner->gym_id,
            'name' => 'Class timetable change',
            'subject' => 'The timetable has moved',
            'html' => '<p>Hello</p>',
            'created_by_user_id' => $owner->id,
        ]);

        $row = collect($this->actingAs($owner)->getJson(route('reach.templates.data'))->json('templates'))
            ->firstWhere('name', 'Class timetable change');

        $this->assertSame('custom', $row['category']['key']);
        $this->assertSame('custom', $row['type']['key']);
        $this->assertSame('ready', $row['status']['key']);
        $this->assertTrue($row['can_delete']);
    }
}
