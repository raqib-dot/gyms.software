<?php

namespace Tests\Feature;

use App\Mail\LegacyTenantMigrationSummaryMail;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ClusterMigrateLegacyTenantsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);
    }

    public function test_one_shot_command_migrates_all_eligible_legacy_tenants(): void
    {
        Mail::fake();

        $defaultNode = $this->createDefaultNode();

        $eligibleA = Gym::factory()->create(['server_node_id' => null, 'pending_server_node_id' => null]);
        $eligibleB = Gym::factory()->create(['server_node_id' => null, 'pending_server_node_id' => null]);
        Gym::factory()->create(['server_node_id' => null, 'pending_server_node_id' => $defaultNode->id]); // skipped

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->twice()
            ->andReturnUsing(function (Gym $gym, ServerNode $target) use ($defaultNode, $eligibleA, $eligibleB): array {
                $this->assertSame($defaultNode->id, $target->id);
                $this->assertContains($gym->id, [$eligibleA->id, $eligibleB->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $exitCode = Artisan::call('cluster:migrate-legacy-tenants', [
            '--one-shot' => true,
        ]);

        $this->assertSame(0, $exitCode);

        Mail::assertSent(LegacyTenantMigrationSummaryMail::class, function (LegacyTenantMigrationSummaryMail $mail): bool {
            return $mail->totalCandidates === 2
                && $mail->migratedCount === 2
                && $mail->failedCount === 0;
        });
    }

    public function test_one_shot_command_continues_on_partial_failures_and_reports_them(): void
    {
        Mail::fake();

        $defaultNode = $this->createDefaultNode();

        $eligibleA = Gym::factory()->create(['server_node_id' => null, 'pending_server_node_id' => null]);
        $eligibleB = Gym::factory()->create(['server_node_id' => null, 'pending_server_node_id' => null]);
        $eligibleC = Gym::factory()->create(['server_node_id' => null, 'pending_server_node_id' => null]);

        $calls = 0;
        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->times(3)
            ->andReturnUsing(function (Gym $gym, ServerNode $target) use ($defaultNode, &$calls, $eligibleA, $eligibleB, $eligibleC): array {
                $this->assertSame($defaultNode->id, $target->id);
                $this->assertContains($gym->id, [$eligibleA->id, $eligibleB->id, $eligibleC->id]);

                $calls++;

                if ($calls === 1) {
                    return ['success' => true, 'message' => 'ok'];
                }

                if ($calls === 2) {
                    return ['success' => false, 'message' => 'validation failed'];
                }

                throw new \RuntimeException('connection timeout');
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $exitCode = Artisan::call('cluster:migrate-legacy-tenants', [
            '--one-shot' => true,
        ]);

        $this->assertSame(1, $exitCode);

        Mail::assertSent(LegacyTenantMigrationSummaryMail::class, function (LegacyTenantMigrationSummaryMail $mail): bool {
            return $mail->totalCandidates === 3
                && $mail->migratedCount === 1
                && $mail->failedCount === 2
                && count($mail->rows) === 3;
        });
    }

    private function createDefaultNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Default Node',
            'url' => 'https://default-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }
}
