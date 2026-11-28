<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class SettingsOverviewPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_overview_payload_describes_the_gym_plan_and_health(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $payload = $this->overviewPayload($this->actingAs($owner)->get(route('settings.index'))->assertOk());

        $this->assertSame($gym->name, $payload['gym']['name']);
        $this->assertSame('Overview Package (Monthly)', $payload['gym']['package']);
        $this->assertSame('Active', $payload['gym']['status']['label']);
        $this->assertSame('Europe/London', $payload['gym']['chips'][0]['value']);

        $this->assertSame('Overview Package', $payload['subscription']['planName']);
        $this->assertSame(route('settings.billing'), $payload['subscription']['manageUrl']);

        $checks = array_column($payload['health']['checks'], 'status', 'key');
        $this->assertSame('healthy', $checks['database']);
        $this->assertArrayHasKey('storage', $checks);
        $this->assertArrayHasKey('queue', $checks);
        $this->assertArrayHasKey('email', $checks);
    }

    public function test_every_tab_and_shortcut_points_at_a_real_settings_page(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $payload = $this->overviewPayload($this->actingAs($owner)->get(route('settings.index'))->assertOk());

        $tabHrefs = array_column($payload['tabs'], 'href', 'key');
        $this->assertSame(route('settings.index'), $tabHrefs['overview']);
        $this->assertSame(route('settings.gym'), $tabHrefs['general']);
        $this->assertSame(route('settings.payments'), $tabHrefs['billing']);
        $this->assertSame(route('settings.notifications'), $tabHrefs['notifications']);
        $this->assertSame(route('settings.access'), $tabHrefs['access']);
        $this->assertSame(route('settings.localization'), $tabHrefs['localization']);
        $this->assertSame(route('settings.integrations'), $tabHrefs['system']);
        $this->assertSame(route('settings.database-cleanup'), $tabHrefs['data']);

        $shortcutHrefs = array_column($payload['shortcuts'], 'href', 'key');
        $this->assertSame(route('settings.gym'), $shortcutHrefs['gym']);
        $this->assertSame(route('settings.staff'), $shortcutHrefs['staff']);
    }

    public function test_the_member_export_action_is_disabled_when_the_gym_setting_is_off(): void
    {
        [, $owner] = $this->createGymAndOwner(['features' => ['member_import_enabled' => false]]);

        $payload = $this->overviewPayload($this->actingAs($owner)->get(route('settings.index'))->assertOk());
        $actions = array_column($payload['quickActions'], null, 'key');

        $this->assertTrue($actions['export-members']['disabled']);
        $this->assertSame(
            'Member import and export is switched off for your gym.',
            $actions['export-members']['disabledNote']
        );
    }

    public function test_recent_activity_lists_this_gyms_audit_entries_only(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();
        $otherGym = Gym::factory()->subscribed()->create();

        AuditLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $owner->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $gym->id,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => ['phone' => '0100 000 000'],
            'new_values' => ['phone' => '0200 000 000', 'updated_at' => '2026-08-01 10:00:00'],
        ]);

        AuditLog::query()->create([
            'gym_id' => $otherGym->id,
            'user_id' => null,
            'auditable_type' => Gym::class,
            'auditable_id' => $otherGym->id,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => ['name' => 'Old'],
            'new_values' => ['name' => 'New'],
            'notes' => 'Belongs to another gym',
        ]);

        $payload = $this->overviewPayload($this->actingAs($owner)->get(route('settings.index'))->assertOk());

        $this->assertNotContains(
            'Belongs to another gym',
            array_column($payload['activity'], 'detail'),
            "Another gym's entries must not appear."
        );

        $row = collect($payload['activity'])->firstWhere('title', 'Gym updated');
        $this->assertNotNull($row, 'The gym edit should be listed.');
        $this->assertSame('Phone', $row['detail']);
        $this->assertSame($owner->first_name.' '.$owner->last_name, $row['actor']);
    }

    public function test_the_health_check_endpoint_returns_fresh_checks(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->postJson(route('settings.health-check'))
            ->assertOk()
            ->assertJsonStructure(['health' => ['checks', 'checkedAt', 'summary' => ['tone', 'headline']]]);
    }

    public function test_refreshing_figures_clears_the_tagged_report_caches(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        Cache::tags(['reporting', 'dashboard'])->put("dashboard_stats_{$gym->id}", ['members' => 3], 600);

        $this->actingAs($owner)
            ->postJson(route('settings.cache.refresh'))
            ->assertOk()
            ->assertJsonStructure(['message']);

        $this->assertNull(Cache::tags(['reporting', 'dashboard'])->get("dashboard_stats_{$gym->id}"));
    }

    public function test_refreshing_figures_forgets_named_keys_when_the_store_cannot_tag(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        // The file store cannot tag, so ReportingService bakes the tags into the
        // key — that is the spelling the refresh has to forget.
        config(['cache.default' => 'file']);
        Cache::put("dashboard_stats_{$gym->id}", ['members' => 3], 600);
        Cache::put("tags:reporting|dashboard:owner_pulse_{$gym->id}", ['pulse' => 1], 600);

        try {
            $this->actingAs($owner)
                ->postJson(route('settings.cache.refresh'))
                ->assertOk();

            $this->assertNull(Cache::get("dashboard_stats_{$gym->id}"));
            $this->assertNull(Cache::get("tags:reporting|dashboard:owner_pulse_{$gym->id}"));
        } finally {
            Cache::forget("dashboard_stats_{$gym->id}");
            Cache::forget("tags:reporting|dashboard:owner_pulse_{$gym->id}");
        }
    }

    public function test_software_admins_are_sent_to_the_admin_settings_page(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SOFTWARE_ADMIN, 'gym_id' => null]);

        $this->actingAs($admin)
            ->get(route('settings.index'))
            ->assertRedirect(route('admin.settings.index'));
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function createGymAndOwner(array $settings = ['features' => ['member_import_enabled' => true]]): array
    {
        $package = GymPackage::query()->create([
            'code' => 'OVERVIEW-'.Str::upper(Str::random(8)),
            'name' => 'Overview Package',
            'description' => 'Package used for the settings overview tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'settings' => $settings,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    /**
     * @return array<string, mixed>
     */
    private function overviewPayload($response): array
    {
        $content = $response->getContent();

        $this->assertMatchesRegularExpression(
            '/id="settings-overview-props"/',
            $content,
            'The settings overview page should embed its JSON payload.'
        );

        preg_match('/id="settings-overview-props">\s*(.*?)\s*<\/script>/s', $content, $matches);
        $payload = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true);

        $this->assertIsArray($payload, 'The settings overview payload should be valid JSON.');

        return $payload;
    }
}
