<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Services\ReachConversationAliasService;
use App\Services\ReachConversationRouteRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReachConversationRouteRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_byod_custom_domain_recipient_resolves_to_gym_route(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create([
            'name' => 'Their Gym',
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'mailcow' => [
                    'provisioning' => [
                        'status' => 'provisioned',
                        'domain' => 'theirgym.com',
                        'mode' => ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN,
                    ],
                ],
            ],
        ]);

        app(ReachConversationRouteRegistry::class)->forget();

        $route = app(ReachConversationRouteRegistry::class)->resolveByRecipient('c-token@theirgym.com');

        $this->assertNotNull($route);
        $this->assertSame('gym', $route['scope']);
        $this->assertSame($gym->id, $route['gym_id']);
        $this->assertSame((string) $gym->uuid, $route['gym_uuid']);
        $this->assertSame('theirgym.com', $route['inbound_domain']);
        $this->assertSame(ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN, $route['inbound_mode']);
    }
}
