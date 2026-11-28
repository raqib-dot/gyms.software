<?php

namespace Tests\Feature;

use App\Models\ClusterSyncJob;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminClusterSyncQueuePageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeJob(array $attributes = []): ClusterSyncJob
    {
        return ClusterSyncJob::query()->create(array_merge([
            'direction' => 'admin_to_client',
            'event_type' => 'gym_updated',
            'idempotency_key' => fake()->uuid(),
            'status' => ClusterSyncJob::STATUS_PENDING,
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'endpoint' => '/api/internal/sync/gym',
            'method' => 'POST',
            'payload' => ['name' => 'Golds Gym'],
            'attempts' => 0,
            'max_attempts' => 3,
        ], $attributes));
    }

    public function test_page_renders_react_root_with_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->makeJob();
        $this->makeJob(['status' => ClusterSyncJob::STATUS_FAILED, 'last_error' => 'Timeout after 30s']);

        $response = $this->actingAs($admin)->get(route('admin.cluster-sync-jobs.index'));

        $response->assertOk();
        $response->assertSee('id="admin-cluster-sync-queue-root"', false);

        /** @var array<string,mixed> $payload */
        $payload = $response->viewData('syncQueuePayload');
        $this->assertSame(1, $payload['counts']['pending']);
        $this->assertSame(1, $payload['counts']['failed']);
        $this->assertSame(2, $payload['total']);
        $this->assertCount(2, $payload['jobs']);
        $this->assertSame('Golds Gym', $payload['jobs'][0]['subtitle']);
        $this->assertCount(4, $payload['performance']);
    }

    public function test_data_endpoint_filters_by_status_direction_and_search(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $delivered = $this->makeJob([
            'status' => ClusterSyncJob::STATUS_DELIVERED,
            'direction' => 'client_to_admin',
            'event_type' => 'membership_created',
            'delivered_at' => now(),
        ]);
        $this->makeJob();

        $response = $this->actingAs($admin)->getJson(
            route('admin.cluster-sync-jobs.data', [
                'status' => 'delivered',
                'direction' => 'client_to_admin',
                'q' => 'membership',
            ])
        );

        $response->assertOk();
        $jobs = $response->json('jobs');
        $this->assertCount(1, $jobs);
        $this->assertSame($delivered->id, $jobs[0]['id']);
        $this->assertSame(1, $response->json('pagination.total'));
    }

    public function test_data_endpoint_matches_hash_prefixed_id_search(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $job = $this->makeJob();
        $this->makeJob(['event_type' => 'trainer_added']);

        $response = $this->actingAs($admin)->getJson(
            route('admin.cluster-sync-jobs.data', ['q' => '#'.$job->id])
        );

        $response->assertOk();
        $this->assertSame([$job->id], array_column($response->json('jobs'), 'id'));
    }

    public function test_retry_requeues_failed_job_with_extra_attempt(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $job = $this->makeJob([
            'status' => ClusterSyncJob::STATUS_FAILED,
            'attempts' => 3,
            'max_attempts' => 3,
        ]);

        $response = $this->actingAs($admin)->postJson(route('admin.cluster-sync-jobs.retry', $job));

        $response->assertOk();
        $job->refresh();
        $this->assertSame(ClusterSyncJob::STATUS_PENDING, $job->status);
        $this->assertSame(4, $job->max_attempts);
        $this->assertNotNull($job->next_attempt_at);
    }

    public function test_retry_rejects_delivered_jobs(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $job = $this->makeJob([
            'status' => ClusterSyncJob::STATUS_DELIVERED,
            'delivered_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.cluster-sync-jobs.retry', $job))
            ->assertStatus(422);

        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, $job->fresh()->status);
    }

    public function test_non_software_admin_is_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.cluster-sync-jobs.index'))->assertForbidden();
        $this->actingAs($user)->getJson(route('admin.cluster-sync-jobs.data'))->assertForbidden();
    }
}
