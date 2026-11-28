<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminGymMigrationResumeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_can_resume_a_failed_migration_from_the_gym_page(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        $targetNode = $this->createNode('mumbai-1', 'https://mumbai-1.example.test');

        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $targetNode->id,
            'status' => 'failed',
            'metadata' => [],
        ]);

        $service = Mockery::mock(TenantMigrationService::class);
        $service->shouldReceive('resume')
            ->once()
            ->withArgs(fn (Gym $g, TenantMigration $m): bool => $g->is($gym) && $m->is($migration))
            ->andReturn([
                'success' => true,
                'message' => 'Migration resumed and completed.',
                'migration_id' => $migration->id,
            ]);
        $this->app->instance(TenantMigrationService::class, $service);

        $response = $this->actingAs($admin)->post(
            route('admin.gyms.migrations.resume', [$gym, $migration])
        );

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');
    }

    #[Test]
    public function admin_gets_warning_when_resume_requires_another_cleanup_retry(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        $targetNode = $this->createNode('europe-1', 'https://europe-1.example.test');

        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $targetNode->id,
            'status' => 'cleanup_failed',
            'metadata' => ['cutover_applied' => true],
        ]);

        $service = Mockery::mock(TenantMigrationService::class);
        $service->shouldReceive('resume')
            ->once()
            ->andReturn([
                'success' => false,
                'partial_success' => true,
                'requires_cleanup_resume' => true,
                'message' => 'Cleanup retry failed: source node unreachable.',
                'migration_id' => $migration->id,
            ]);
        $this->app->instance(TenantMigrationService::class, $service);

        $response = $this->actingAs($admin)->post(
            route('admin.gyms.migrations.resume', [$gym, $migration])
        );

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('warning');
    }

    #[Test]
    public function gym_show_page_displays_resume_button_for_failed_migrations(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        $targetNode = $this->createNode('eu-1', 'https://eu-1.example.test');

        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $targetNode->id,
            'status' => 'failed',
            'metadata' => [],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->assertSee('Resume')
            ->assertSee(route('admin.gyms.migrations.resume', [$gym, $migration]), false);
    }

    #[Test]
    public function gym_show_page_hides_resume_for_a_move_closed_after_the_host_changed(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        $targetNode = $this->createNode('eu-1', 'https://eu-1.example.test');

        // Resume closed this move because the gym's host had changed. Restarting
        // it would copy the gym over the target, so the page does not offer it.
        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $targetNode->id,
            'status' => 'failed',
            'metadata' => ['closed_after_host_change' => true],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->assertDontSee(route('admin.gyms.migrations.resume', [$gym, $migration]), false);
    }

    #[Test]
    public function admin_can_poll_latest_migration_status_for_progress_window(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        $targetNode = $this->createNode('eu-1', 'https://eu-1.example.test');

        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $targetNode->id,
            'status' => 'importing',
            'started_at' => now()->subMinute(),
            'metadata' => [],
            'migration_log' => [
                [
                    'timestamp' => now()->subSeconds(50)->toIso8601String(),
                    'step' => 'preflight',
                    'message' => 'Pre-flight checks passed',
                ],
                [
                    'timestamp' => now()->subSeconds(30)->toIso8601String(),
                    'step' => 'export_complete',
                    'message' => 'Data export completed successfully',
                ],
                [
                    'timestamp' => now()->subSeconds(10)->toIso8601String(),
                    'step' => 'import_start',
                    'message' => 'Starting data import on eu-1',
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.gyms.migrations.status', $gym));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('has_migration', true)
            ->assertJsonPath('migration.id', $migration->id)
            ->assertJsonPath('migration.status', 'importing');

        $this->assertGreaterThanOrEqual(45, (int) $response->json('migration.progress_percent'));
        $this->assertSame('Import tenant data', (string) $response->json('migration.current_phase_label'));
    }

    private function createNode(string $name, string $url): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }
}
