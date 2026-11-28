<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClusterVerifyCredentialsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function verify_credentials_matches_correct_password_when_email_is_duplicated(): void
    {
        config()->set('cluster.auth_strategy', 'legacy_sso');
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $sharedEmail = 'cluster-shared@example.com';
        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();

        User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'email' => $sharedEmail,
            'password' => bcrypt('wrong-password'),
            'is_active' => true,
        ]);

        $expectedUser = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'email' => $sharedEmail,
            'password' => bcrypt('right-password'),
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $response = $this->postJson('/api/internal/auth/verify-credentials', [
            'email' => $sharedEmail,
            'password' => 'right-password',
        ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'user' => [
                'uuid' => $expectedUser->uuid,
                'email' => $sharedEmail,
            ],
        ]);
    }

    #[Test]
    public function verify_credentials_is_available_in_local_auth_mode(): void
    {
        config()->set('cluster.auth_strategy', 'local');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.test',
            'password' => bcrypt('right-password'),
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $response = $this->postJson('/api/internal/auth/verify-credentials', [
            'email' => $owner->email,
            'password' => 'right-password',
        ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'user' => [
                'uuid' => $owner->uuid,
                'email' => $owner->email,
                'gym_name' => 'Flex Fitness',
                'host_url' => 'https://flexfitness.gyms.software',
            ],
        ]);
    }
}
