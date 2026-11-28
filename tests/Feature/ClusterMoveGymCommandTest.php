<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ClusterMoveGymCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function dry_run_executes_preflight_only(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $target = $this->createNode('europe-1', 'https://europe-1.example.test');

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('previewMove')
            ->once()
            ->andReturn([
                'success' => true,
                'passed' => true,
                'checks' => [],
                'tenancy_mode' => 'single_db',
            ]);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $exit = Artisan::call('cluster:move-gym', [
            'gym' => (string) $gym->id,
            'target' => (string) $target->id,
            '--dry-run' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Preflight passed', Artisan::output());
    }

    #[Test]
    public function command_aborts_when_preflight_fails(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $target = $this->createNode('mumbai-1', 'https://mumbai-1.example.test');

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('previewMove')
            ->once()
            ->andReturn([
                'success' => false,
                'passed' => false,
                'reason' => 'Target node cannot accept more tenants.',
                'checks' => [],
                'tenancy_mode' => 'single_db',
            ]);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $exit = Artisan::call('cluster:move-gym', [
            'gym' => (string) $gym->id,
            'target' => (string) $target->id,
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Target node cannot accept more tenants', Artisan::output());
    }

    #[Test]
    public function command_runs_move_after_successful_preflight(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $target = $this->createNode('us-east-1', 'https://us-east-1.example.test');

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('previewMove')
            ->once()
            ->andReturn([
                'success' => true,
                'passed' => true,
                'checks' => [],
                'tenancy_mode' => 'single_db',
            ]);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturn([
                'success' => true,
                'message' => 'Tenant migrated successfully.',
                'migration_id' => 42,
            ]);
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $exit = Artisan::call('cluster:move-gym', [
            'gym' => (string) $gym->id,
            'target' => (string) $target->id,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Migration ID: 42', Artisan::output());
    }

    #[Test]
    public function the_word_admin_names_the_admin_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $this->createNode('europe-1', 'https://europe-1.example.test');
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'master',
            'url' => 'https://gym.example.test',
            'region' => null,
            'api_token_hash' => bcrypt('master-token'),
            'api_token_encrypted' => encrypt('master-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('previewMove')
            ->once()
            ->withArgs(fn (Gym $g, ServerNode $target): bool => $g->is($gym) && $target->is($adminNode))
            ->andReturn([
                'success' => true,
                'passed' => true,
                'checks' => [],
                'tenancy_mode' => 'single_db',
            ]);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $exit = Artisan::call('cluster:move-gym', [
            'gym' => (string) $gym->id,
            'target' => 'admin',
            '--dry-run' => true,
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Target node: master', Artisan::output());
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

