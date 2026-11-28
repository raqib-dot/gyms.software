<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ImportSingleDbPackageOffsetsIdsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function import_forces_gym_server_assignment_to_the_current_client_node(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $currentNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Client Node',
            'url' => 'https://client-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $wrongNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Wrong Node',
            'url' => 'https://wrong-node.example.test',
            'region' => 'us-east',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', (string) $currentNode->uuid);

        $targetGym = Gym::factory()->create([
            'server_node_id' => $wrongNode->id,
            'pending_server_node_id' => $wrongNode->id,
        ]);

        $package = [
            'version' => 1,
            'gym_uuid' => $targetGym->uuid,
            'source_gym_id' => 123,
            'exported_at' => now()->toIso8601String(),
            'users' => [],
            'tables' => [
                'audit_logs' => [],
            ],
        ];

        $payload = [
            'gym' => [
                'uuid' => $targetGym->uuid,
                'name' => $targetGym->name,
                'server_node_id' => null,
            ],
            'package_encoding' => 'json',
            'package_data' => json_encode($package, JSON_THROW_ON_ERROR),
        ];

        $response = $this->postJson('/api/internal/tenants/import-single-db-package', $payload);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'target_gym_id' => $targetGym->id,
        ]);

        $targetGym->refresh();

        $this->assertSame((int) $currentNode->id, (int) $targetGym->server_node_id);
        $this->assertNull($targetGym->pending_server_node_id);
    }

    #[Test]
    public function import_offsets_ids_to_avoid_primary_key_collisions(): void
    {
        // Internal API routes use HMAC auth in production; tests bypass that.
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $targetGym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        $existingId = DB::table('audit_logs')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $otherGym->id,
            'user_id' => null,
            'auditable_type' => Gym::class,
            'auditable_id' => $otherGym->id,
            'event' => 'created',
            'old_values' => null,
            'new_values' => null,
            'ip_address' => null,
            'user_agent' => null,
            'url' => null,
            'notes' => 'existing',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $package = [
            'version' => 1,
            'gym_uuid' => $targetGym->uuid,
            'source_gym_id' => 123,
            'exported_at' => now()->toIso8601String(),
            'users' => [],
            'tables' => [
                'audit_logs' => [
                    [
                        // This would collide with the existing row on the target node if not offset.
                        'id' => $existingId,
                        'uuid' => (string) Str::uuid(),
                        'gym_id' => 123,
                        'user_id' => null,
                        'auditable_type' => Gym::class,
                        'auditable_id' => 123,
                        'event' => 'created',
                        'old_values' => null,
                        'new_values' => null,
                        'ip_address' => null,
                        'user_agent' => null,
                        'url' => null,
                        'notes' => 'imported',
                        'created_at' => now()->toDateTimeString(),
                        'updated_at' => now()->toDateTimeString(),
                    ],
                ],
            ],
        ];

        $payload = [
            'gym' => [
                'uuid' => $targetGym->uuid,
                'name' => $targetGym->name,
            ],
            'package_encoding' => 'json',
            'package_data' => json_encode($package, JSON_THROW_ON_ERROR),
        ];

        $response = $this->postJson('/api/internal/tenants/import-single-db-package', $payload);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'target_gym_id' => $targetGym->id,
        ]);

        $imported = DB::table('audit_logs')->where('notes', 'imported')->first();
        $this->assertNotNull($imported);

        $this->assertSame($targetGym->id, (int) $imported->gym_id);
        $this->assertSame($existingId + $existingId, (int) $imported->id);
    }

    #[Test]
    public function import_purges_existing_audit_logs_for_gym_before_importing(): void
    {
        // Internal API routes use HMAC auth in production; tests bypass that.
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $targetGym = Gym::factory()->create();

        DB::table('audit_logs')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $targetGym->id,
            'user_id' => null,
            'auditable_type' => Gym::class,
            'auditable_id' => $targetGym->id,
            'event' => 'created',
            'old_values' => null,
            'new_values' => null,
            'ip_address' => null,
            'user_agent' => null,
            'url' => null,
            'notes' => 'existing-target',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $package = [
            'version' => 1,
            'gym_uuid' => $targetGym->uuid,
            'source_gym_id' => 123,
            'exported_at' => now()->toIso8601String(),
            'users' => [],
            'tables' => [
                'audit_logs' => [
                    [
                        'id' => 1,
                        'uuid' => (string) Str::uuid(),
                        'gym_id' => 123,
                        'user_id' => null,
                        'auditable_type' => Gym::class,
                        'auditable_id' => 123,
                        'event' => 'created',
                        'old_values' => null,
                        'new_values' => null,
                        'ip_address' => null,
                        'user_agent' => null,
                        'url' => null,
                        'notes' => 'imported',
                        'created_at' => now()->toDateTimeString(),
                        'updated_at' => now()->toDateTimeString(),
                    ],
                ],
            ],
        ];

        $payload = [
            'gym' => [
                'uuid' => $targetGym->uuid,
                'name' => $targetGym->name,
            ],
            'package_encoding' => 'json',
            'package_data' => json_encode($package, JSON_THROW_ON_ERROR),
        ];

        $response = $this->postJson('/api/internal/tenants/import-single-db-package', $payload);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'target_gym_id' => $targetGym->id,
        ]);

        // Pre-existing audit_logs for this gym are purged before import.
        $this->assertDatabaseMissing('audit_logs', [
            'gym_id' => $targetGym->id,
            'notes' => 'existing-target',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'gym_id' => $targetGym->id,
            'notes' => 'imported',
        ]);
    }

    #[Test]
    public function import_purges_existing_login_attempts_for_gym_before_importing(): void
    {
        // Internal API routes use HMAC auth in production; tests bypass that.
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $targetGym = Gym::factory()->create();

        DB::table('login_attempts')->insertGetId([
            'gym_id' => $targetGym->id,
            'user_id' => null,
            'type' => 'login',
            'method' => 'email',
            'status' => 'success',
            'email' => 'existing@example.com',
            'pin_code' => null,
            'ip_address' => null,
            'user_agent' => null,
            'location' => null,
            'device_type' => null,
            'failure_reason' => null,
            'failed_attempts' => 0,
            'blocked_until' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $package = [
            'version' => 1,
            'gym_uuid' => $targetGym->uuid,
            'source_gym_id' => 123,
            'exported_at' => now()->toIso8601String(),
            'users' => [],
            'tables' => [
                'login_attempts' => [
                    [
                        'id' => 1,
                        'gym_id' => 123,
                        'user_id' => null,
                        'type' => 'login',
                        'method' => 'email',
                        'status' => 'success',
                        'email' => 'imported@example.com',
                        'created_at' => now()->toDateTimeString(),
                        'updated_at' => now()->toDateTimeString(),
                    ],
                ],
            ],
        ];

        $payload = [
            'gym' => [
                'uuid' => $targetGym->uuid,
                'name' => $targetGym->name,
            ],
            'package_encoding' => 'json',
            'package_data' => json_encode($package, JSON_THROW_ON_ERROR),
        ];

        $response = $this->postJson('/api/internal/tenants/import-single-db-package', $payload);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'target_gym_id' => $targetGym->id,
        ]);

        // Pre-existing login_attempts for this gym are purged before import.
        $this->assertDatabaseMissing('login_attempts', [
            'gym_id' => $targetGym->id,
            'email' => 'existing@example.com',
        ]);
        $this->assertDatabaseHas('login_attempts', [
            'gym_id' => $targetGym->id,
            'email' => 'imported@example.com',
        ]);
    }

    #[Test]
    public function import_ignores_package_columns_missing_from_the_target_table(): void
    {
        // Internal API routes use HMAC auth in production; tests bypass that.
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $targetGym = Gym::factory()->create();

        $package = [
            'version' => 1,
            'gym_uuid' => $targetGym->uuid,
            'source_gym_id' => 123,
            'exported_at' => now()->toIso8601String(),
            'users' => [],
            'tables' => [
                'email_logs' => [
                    [
                        'id' => 732,
                        'gym_id' => 123,
                        'user_id' => null,
                        'recipient_email' => 'handoff@example.test',
                        'recipient_name' => 'Handoff Member',
                        'email_type' => 'transactional',
                        'subject' => 'Regional handoff mail',
                        'status' => 'sent',
                        'status_code' => '200',
                        'error_message' => null,
                        'metadata' => null,
                        'sent_at' => now()->toDateTimeString(),
                        'last_event_at' => now()->toDateTimeString(),
                        'created_at' => now()->toDateTimeString(),
                        'updated_at' => now()->toDateTimeString(),
                        'sender_email' => 'hello@example.test',
                        'sender_name' => 'Gyms Software',
                        'recipient_type' => 'to',
                        'source_type' => 'mailable',
                        'source_class' => 'App\\Mail\\MemberCredentialsMail',
                        'mailer' => 'smtp',
                        'provider' => 'mailcast',
                        'provider_message_id' => 'provider-message-123',
                        'message_id' => 'message-123@example.test',
                    ],
                ],
            ],
        ];

        $payload = [
            'gym' => [
                'uuid' => $targetGym->uuid,
                'name' => $targetGym->name,
            ],
            'package_encoding' => 'json',
            'package_data' => json_encode($package, JSON_THROW_ON_ERROR),
        ];

        $response = $this->postJson('/api/internal/tenants/import-single-db-package', $payload);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'target_gym_id' => $targetGym->id,
            'table_counts' => [
                'email_logs' => 1,
            ],
        ]);

        $this->assertDatabaseHas('email_logs', [
            'gym_id' => $targetGym->id,
            'recipient_email' => 'handoff@example.test',
            'subject' => 'Regional handoff mail',
        ]);
    }
}
