<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Services\ClusterSyncJobService;
use App\Services\GymBillingSyncService;
use App\Services\PlatformMrrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym on a client node switches between monthly and yearly there. The admin
 * node works out MRR from its own copy of the gym, so the billing sync has to
 * carry the period across.
 */
class GymBillingPeriodSyncTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    private ServerNode $clientNode;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $this->adminNode = $this->node('admin-01', true, 'admin-token');
        $this->clientNode = $this->node('client-eu-01', false, 'client-token');

        config()->set('cluster.node_id', (string) $this->adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $this->adminNode->uuid);
    }

    #[Test]
    public function the_client_node_sends_the_period_the_gym_pays_on(): void
    {
        $switched = Gym::factory()->create(['settings' => [
            'onboarding' => ['initial_payment' => ['billing_period' => 'monthly']],
            'billing' => ['billing_period' => 'yearly'],
        ]]);
        $signupOnly = Gym::factory()->create(['settings' => [
            'onboarding' => ['initial_payment' => ['billing_period' => 'yearly']],
        ]]);
        $neverChose = Gym::factory()->create(['settings' => []]);

        config()->set('cluster.node_role', 'client');

        $sent = [];
        $syncJobs = Mockery::mock(ClusterSyncJobService::class);
        $syncJobs->shouldReceive('dispatchToAdminOrQueue')
            ->times(3)
            ->andReturnUsing(function (...$arguments) use (&$sent): array {
                $payload = $arguments['payload'] ?? $arguments[2];
                $sent[$payload['gym_uuid']] = $payload;

                return ['success' => true, 'queued' => false];
            });

        $service = new GymBillingSyncService($syncJobs);
        foreach ([$switched, $signupOnly, $neverChose] as $gym) {
            $service->syncToAdmin($gym);
        }

        $this->assertSame('yearly', $sent[$switched->uuid]['billing_period']);
        $this->assertSame('yearly', $sent[$signupOnly->uuid]['billing_period']);
        $this->assertNull($sent[$neverChose->uuid]['billing_period']);
    }

    #[Test]
    public function the_admin_node_counts_a_gym_on_the_period_its_node_reports(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'period-sync-pro',
            'name' => 'Pro',
            'description' => 'Pro package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.0,
            'annual_price' => 1490.0,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_pro',
            'annual_stripe_price_id' => 'price_pro_annual',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'server_node_id' => $this->clientNode->id,
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
            'subscription_status' => 'active',
            'settings' => [
                'timezone' => 'Europe/London',
                'onboarding' => ['initial_payment' => ['billing_period' => 'monthly']],
            ],
        ]);

        $mrr = app(PlatformMrrService::class);
        $this->assertSame(14900, $mrr->gymMonthlyMinor($gym->fresh())['minor']);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/billing/sync', [
            'gym_uuid' => $gym->uuid,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'billing_period' => 'yearly',
        ])->assertOk();

        $gym = $gym->fresh();
        $this->assertSame('yearly', data_get($gym->settings, 'billing.billing_period'));
        $this->assertSame('Europe/London', data_get($gym->settings, 'timezone'));
        $this->assertSame(12417, $mrr->gymMonthlyMinor($gym)['minor']);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/billing/sync', [
            'gym_uuid' => $gym->uuid,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'billing_period' => 'monthly',
        ])->assertOk();

        $this->assertSame(14900, $mrr->gymMonthlyMinor($gym->fresh())['minor']);
    }

    #[Test]
    public function a_sync_without_a_period_leaves_the_admin_copy_alone(): void
    {
        $gym = Gym::factory()->create([
            'server_node_id' => $this->clientNode->id,
            'subscription_status' => 'trial',
            'settings' => ['billing' => ['billing_period' => 'yearly']],
        ]);

        // An older client node sends no period at all; a newer one sends null
        // for a gym that never chose one.
        foreach ([[], ['billing_period' => null]] as $extra) {
            $this->signedPost($this->clientNode, 'client-token', '/api/internal/billing/sync', [
                'gym_uuid' => $gym->uuid,
                'subscription_status' => 'active',
            ] + $extra)->assertOk();
        }

        $this->assertSame('yearly', data_get($gym->fresh()->settings, 'billing.billing_period'));

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/billing/sync', [
            'gym_uuid' => $gym->uuid,
            'subscription_status' => 'active',
            'billing_period' => 'weekly',
        ])->assertStatus(422);
    }

    private function node(string $name, bool $isAdmin, string $token): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($token),
            'api_token_encrypted' => encrypt($token),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }

    private function signedPost(ServerNode $caller, string $token, string $path, array $data): TestResponse
    {
        $body = json_encode($data);
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [
            'POST',
            $path,
            hash('sha256', $body),
            $timestamp,
            $nonce,
        ]), $token);

        return $this->withHeaders([
            'X-Cluster-Node-Id' => (string) $caller->uuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->postJson($path, $data);
    }
}
