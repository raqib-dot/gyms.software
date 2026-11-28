<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminServerNodeEditTest extends TestCase
{
    use RefreshDatabase;

    private function makeNode(array $overrides = []): ServerNode
    {
        return ServerNode::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Flex Fitness Gym man',
            'url' => 'https://man-flexfitness.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-node-token'),
            'api_token_encrypted' => encrypt('client-node-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'max_tenants' => 1,
            'notes' => 'Provisioned by launch bb987393',
            'stats' => ['php_version' => '8.4.1', 'laravel_version' => '12.10.0', 'app_env' => 'production'],
        ], $overrides));
    }

    public function test_edit_page_renders_react_root_with_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $node = $this->makeNode();

        $response = $this->get(route('admin.servers.edit', $node));

        $response->assertOk();
        $response->assertSee('id="admin-server-node-edit-root"', false);
        $response->assertSee('id="admin-server-node-edit-props"', false);
        $response->assertViewHas('serverNodeEditPayload', function (array $payload) use ($node): bool {
            return $payload['node']['id'] === $node->id
                && $payload['node']['uuid'] === $node->uuid
                && $payload['node']['maxTenants'] === 1
                && $payload['node']['tags'] === []
                && $payload['system']['environment'] === 'production'
                && $payload['system']['phpVersion'] === '8.4.1'
                && $payload['heartbeat']['lastAt'] === null
                && $payload['urls']['update'] === route('admin.servers.update', $node)
                && $payload['urls']['show'] === route('admin.servers.show', $node)
                && collect($payload['options']['regions'])->pluck('value')->contains('eu-west')
                && count($payload['options']['statuses']) === 3;
        });
    }

    public function test_update_via_json_saves_every_field_and_returns_fresh_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $node = $this->makeNode();

        $response = $this->putJson(route('admin.servers.update', $node), [
            'name' => 'Flex Fitness Manchester',
            'url' => 'https://man-flexfitness.gyms.software/',
            'region' => 'EU-West',
            'status' => 'maintenance',
            'is_default_assignment' => true,
            'max_tenants' => 5,
            'request_timeout_seconds' => 45,
            'retry_attempts' => 3,
            'rate_limit_per_minute' => 1000,
            'data_center' => 'DC-1',
            'availability_zone' => 'eu-west-1a',
            'internal_ip' => '10.0.1.25',
            'tags' => ['primary', ' Primary ', 'gpu'],
            'notes' => "  Provisioned by launch bb987393  ",
        ]);

        $response->assertOk();
        $response->assertJsonPath('message', 'Server node saved.');
        $response->assertJsonPath('payload.node.name', 'Flex Fitness Manchester');
        $response->assertJsonPath('payload.node.url', 'https://man-flexfitness.gyms.software');
        $response->assertJsonPath('payload.node.region', 'eu-west');
        $response->assertJsonPath('payload.node.status', 'maintenance');
        $response->assertJsonPath('payload.node.isDefaultAssignment', true);
        $response->assertJsonPath('payload.node.maxTenants', 5);
        $response->assertJsonPath('payload.node.requestTimeoutSeconds', 45);
        $response->assertJsonPath('payload.node.retryAttempts', 3);
        $response->assertJsonPath('payload.node.rateLimitPerMinute', 1000);
        $response->assertJsonPath('payload.node.dataCenter', 'DC-1');
        $response->assertJsonPath('payload.node.availabilityZone', 'eu-west-1a');
        $response->assertJsonPath('payload.node.internalIp', '10.0.1.25');
        $response->assertJsonPath('payload.node.tags', ['primary', 'gpu']);
        $response->assertJsonPath('payload.node.notes', 'Provisioned by launch bb987393');
        $response->assertJsonPath('payload.system.updatedBy.id', $admin->id);

        $node->refresh();
        $this->assertSame('maintenance', $node->status);
        $this->assertSame(45, $node->request_timeout_seconds);
        $this->assertSame(3, $node->retry_attempts);
        $this->assertSame(1000, $node->rate_limit_per_minute);
        $this->assertSame(['primary', 'gpu'], $node->tags);
        $this->assertSame($admin->id, $node->updated_by);
        $this->assertSame(45, $node->requestTimeoutSeconds());
        $this->assertSame(3, $node->retryAttempts());
        $this->assertSame(1000, $node->rateLimitPerMinute());

        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => ServerNode::class,
            'auditable_id' => $node->id,
            'event' => AuditLog::EVENT_UPDATED,
            'user_id' => $admin->id,
        ]);
    }

    public function test_update_clears_optional_fields_when_blank(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $node = $this->makeNode([
            'request_timeout_seconds' => 45,
            'retry_attempts' => 3,
            'rate_limit_per_minute' => 1000,
            'tags' => ['primary'],
            'internal_ip' => '10.0.1.25',
        ]);

        $response = $this->putJson(route('admin.servers.update', $node), [
            'name' => $node->name,
            'url' => $node->url,
            'region' => null,
            'status' => 'active',
            'is_default_assignment' => false,
            'max_tenants' => null,
            'request_timeout_seconds' => null,
            'retry_attempts' => null,
            'rate_limit_per_minute' => null,
            'internal_ip' => '',
            'tags' => [],
            'notes' => '',
        ]);

        $response->assertOk();
        $node->refresh();
        $this->assertNull($node->region);
        $this->assertNull($node->max_tenants);
        $this->assertNull($node->request_timeout_seconds);
        $this->assertNull($node->retry_attempts);
        $this->assertNull($node->rate_limit_per_minute);
        $this->assertNull($node->internal_ip);
        $this->assertNull($node->tags);
        $this->assertNull($node->notes);
        $this->assertSame(ServerNode::DEFAULT_REQUEST_TIMEOUT_SECONDS, $node->requestTimeoutSeconds());
        $this->assertSame(ServerNode::DEFAULT_RETRY_ATTEMPTS, $node->retryAttempts());
        $this->assertNull($node->rateLimitPerMinute());
    }

    public function test_update_rejects_invalid_values_with_field_errors(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $node = $this->makeNode();

        $response = $this->putJson(route('admin.servers.update', $node), [
            'name' => '',
            'url' => 'not-a-url',
            'status' => 'paused',
            'max_tenants' => 0,
            'request_timeout_seconds' => 9999,
            'retry_attempts' => 11,
            'internal_ip' => '999.1.1.1',
            'tags' => ['ok', str_repeat('x', 31)],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'name', 'url', 'status', 'max_tenants', 'request_timeout_seconds', 'retry_attempts', 'internal_ip', 'tags.1',
        ]);
        $this->assertSame('Flex Fitness Gym man', $node->fresh()->name);
    }

    public function test_update_rejects_name_and_url_already_used_by_another_node(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $node = $this->makeNode();
        $this->makeNode([
            'name' => 'Other Node',
            'url' => 'https://other.gyms.software',
        ]);

        $response = $this->putJson(route('admin.servers.update', $node), [
            'name' => '  other node ',
            'url' => $node->url,
            'status' => 'active',
        ]);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);

        $response = $this->putJson(route('admin.servers.update', $node), [
            'name' => $node->name,
            'url' => 'https://OTHER.gyms.software/',
            'status' => 'active',
        ]);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['url']);
    }

    public function test_update_without_json_still_redirects_to_show_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $node = $this->makeNode();

        $response = $this->put(route('admin.servers.update', $node), [
            'name' => 'Renamed',
            'url' => $node->url,
            'status' => 'active',
        ]);

        $response->assertRedirect(route('admin.servers.show', $node));
        $response->assertSessionHas('success', 'Server updated.');
        $this->assertSame('Renamed', $node->fresh()->name);
    }

    public function test_non_admin_cannot_open_or_update_the_edit_page(): void
    {
        $node = $this->makeNode();
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get(route('admin.servers.edit', $node))->assertForbidden();
        $this->putJson(route('admin.servers.update', $node), [
            'name' => 'Hacked',
            'url' => $node->url,
            'status' => 'active',
        ])->assertForbidden();

        $this->assertSame('Flex Fitness Gym man', $node->fresh()->name);
    }
}
