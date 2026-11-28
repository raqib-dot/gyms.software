<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminSettingsController;
use App\Models\ServerNode;
use App\Services\ClusterSyncJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminMailcastSettingsSyncTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_mailcast_sync_helper_pushes_platform_settings_to_client_nodes(): void
    {
        config()->set('cluster.node_role', 'admin');

        $clientNode = ServerNode::query()->create([
            'name' => 'EU Client Node',
            'url' => 'https://eu-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('eu-token'),
            'api_token_encrypted' => encrypt('eu-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $settings = [
            'services.mailcast.enabled' => '1',
            'services.mailcast.base_url' => 'https://mailcast.example.test',
            'services.mailcast.api_token' => 'mailcast-enterprise-token',
            'services.mailcast.timeout' => '22',
        ];

        $syncJobs = Mockery::mock(ClusterSyncJobService::class);
        $syncJobs->shouldReceive('dispatchToNodeOrQueue')
            ->once()
            ->andReturnUsing(function (
                ServerNode $node,
                string $eventType,
                string $endpoint,
                array $payload,
                string $direction,
                int $timeoutSeconds,
                ?string $idempotencyKey,
                bool $queueOnFailure,
                ?array $auditPayload,
                bool $persistDelivered
            ) use ($clientNode, $settings): array {
                $this->assertTrue($node->is($clientNode));
                $this->assertSame('platform_mailcast_settings_sync', $eventType);
                $this->assertSame('/api/internal/config/mailcast/sync', $endpoint);
                $this->assertSame(['settings' => $settings], $payload);
                $this->assertSame('admin_to_client', $direction);
                $this->assertSame(20, $timeoutSeconds);
                $this->assertNull($idempotencyKey);
                $this->assertFalse($queueOnFailure);
                $this->assertSame([
                    'settings' => [
                        'services.mailcast.enabled' => '1',
                        'services.mailcast.base_url' => 'https://mailcast.example.test',
                        'services.mailcast.api_token' => '[REDACTED]',
                        'services.mailcast.timeout' => '22',
                    ],
                ], $auditPayload);
                $this->assertFalse($persistDelivered);

                return ['success' => true];
            });

        $this->app->instance(ClusterSyncJobService::class, $syncJobs);

        $controller = new class extends AdminSettingsController
        {
            /**
             * @param  array<string, string>  $settings
             * @return array{attempted:int, failed:int, failed_nodes:array<int, string>}
             */
            public function syncMailcastForTest(array $settings): array
            {
                return $this->syncMailcastSettingsToClientNodes($settings);
            }
        };

        $summary = $controller->syncMailcastForTest($settings);

        $this->assertSame([
            'attempted' => 1,
            'failed' => 0,
            'failed_nodes' => [],
        ], $summary);
    }
}
