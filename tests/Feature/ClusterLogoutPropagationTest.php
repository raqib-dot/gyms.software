<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ClusterSessionLogoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ClusterLogoutPropagationTest extends TestCase
{
    use RefreshDatabase;

    public function test_logout_invokes_cluster_logout_propagation_service(): void
    {
        $user = User::factory()->gymOwner()->create([
            'approved_at' => now(),
        ]);

        $logoutService = Mockery::mock(ClusterSessionLogoutService::class);
        $logoutService->shouldReceive('propagateFor')
            ->once()
            ->with(Mockery::on(fn ($candidate): bool => $candidate instanceof User && $candidate->is($user)))
            ->andReturn([
                'local_revoked' => 1,
                'attempted' => 2,
                'successful' => 2,
                'failed' => 0,
                'failed_nodes' => [],
                'mode' => 'admin_fanout',
            ]);

        $this->app->instance(ClusterSessionLogoutService::class, $logoutService);

        $this->actingAs($user);

        $response = $this->post('/logout');

        $response->assertRedirect('/');
        $this->assertGuest();
    }
}

