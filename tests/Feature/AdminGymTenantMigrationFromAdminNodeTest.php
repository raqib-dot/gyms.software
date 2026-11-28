<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Controllers\Admin\AdminGymController;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymTenantMigrationFromAdminNodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $adminNode = ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
        config()->set('cluster.admin_url', (string) $adminNode->url);
    }

    #[Test]
    public function gym_show_page_displays_migrate_tenant_form_when_gym_is_on_admin_local(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->assertSee('Migrate Tenant Data');
    }

    /**
     * The React rewrite renamed this select to target_server_node_id, so every
     * migration attempt from the UI came back "The target server id field is
     * required." Both renderers now take the name from the payload.
     */
    #[Test]
    public function gym_show_page_offers_the_target_field_name_move_tenant_validates(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk();

        $payload = $response->viewData('adminGymViewPayload');

        $this->assertSame(
            AdminGymController::MOVE_TENANT_TARGET_FIELD,
            $payload['migration']['targetField'],
            'The React view names the select from this payload key.'
        );
        $response->assertSee('name="' . AdminGymController::MOVE_TENANT_TARGET_FIELD . '"', false);
        $this->assertContains(
            (string) $node->id,
            array_column($payload['migration']['serverTargets'], 'value'),
            'The client node must be selectable as a target.'
        );
    }

    #[Test]
    public function gym_show_page_displays_gocardless_redirect_whitelist_reminder_for_client_hosted_gyms(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->assertSee('GoCardless Redirect Whitelist Reminder')
            ->assertSee('https://europe-1.example.test/settings/integrations/gocardless/connect/callback')
            ->assertSee('Open Sandbox App Settings')
            ->assertSee('Open Live App Settings');
    }

    #[Test]
    public function gym_show_page_displays_gocardless_redirect_whitelist_reminder_for_admin_local_gyms(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->assertSee('GoCardless Redirect Whitelist Reminder')
            ->assertSee('https://admin.example.test/settings/integrations/gocardless/connect/callback');
    }

    #[Test]
    public function gym_show_page_excludes_admin_node_records_from_server_target_selectors(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $adminNode = ServerNode::query()->create([
            'name' => 'master',
            'url' => 'https://gym.example.test',
            'region' => null,
            'api_token_hash' => Hash::make('master-token'),
            'api_token_encrypted' => encrypt('master-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        $clientNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->assertSee('Admin (local)')
            ->assertSee('value="' . $clientNode->id . '"', false)
            ->assertDontSee('value="' . $adminNode->id . '"', false);
    }

    #[Test]
    public function assigning_admin_node_id_normalizes_to_admin_local_assignment(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $adminNode = ServerNode::query()->create([
            'name' => 'master',
            'url' => 'https://gym.example.test',
            'region' => null,
            'api_token_hash' => Hash::make('master-token'),
            'api_token_encrypted' => encrypt('master-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.assign-server', $gym), [
                'server_node_id' => $adminNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => null,
        ]);
    }

    #[Test]
    public function assigning_without_a_server_node_id_keeps_the_gym_on_admin_local(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.assign-server', $gym), []);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => null,
        ]);
    }

    /**
     * A gym on a client node can come back to the admin node, so the admin node
     * is offered as a target for it, labelled so it is not mistaken for a client.
     */
    #[Test]
    public function gym_show_page_offers_the_admin_node_as_a_target_for_a_client_hosted_gym(): void
    {
        config()->set('cluster.node_role', 'admin');
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create();

        $adminNode = ServerNode::query()->create([
            'name' => 'master',
            'url' => 'https://gym.example.test',
            'region' => null,
            'api_token_hash' => Hash::make('master-token'),
            'api_token_encrypted' => encrypt('master-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        $clientNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $clientNode->id,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk();

        $targets = collect($response->viewData('adminGymViewPayload')['migration']['serverTargets'])
            ->keyBy('value');

        $this->assertTrue($response->viewData('adminGymViewPayload')['migration']['canMove']);
        $this->assertSame('master (admin node)', $targets[(string) $adminNode->id]['label'] ?? null);
        $this->assertSame('europe-1', $targets[(string) $clientNode->id]['label'] ?? null);
    }

    #[Test]
    public function move_tenant_refuses_the_admin_node_for_a_gym_it_already_serves(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $adminNode = ServerNode::query()->create([
            'name' => 'master',
            'url' => 'https://gym.example.test',
            'region' => null,
            'api_token_hash' => Hash::make('master-token'),
            'api_token_encrypted' => encrypt('master-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.show', $gym))
            ->post(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $adminNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', 'Gym is already on the admin node.');

        $this->assertDatabaseCount('tenant_migrations', 0);
    }

    #[Test]
    public function move_tenant_rejects_when_source_node_hostname_matches_gym_hostname(): void
    {
        config()->set('cluster.node_role', 'admin');
        // CloudflareSaasService resolves the base domain from settings first and
        // only falls back to config, so setting config alone left the gym
        // hostname on the .env domain, the guard silently unreachable, and this
        // test asserting a rejection it never triggered.
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $admin = User::factory()->softwareAdmin()->create();

        $sourceNode = ServerNode::query()->create([
            'name' => 'Flex Dedicated',
            'url' => 'https://flexfitness.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('source-token'),
            'api_token_encrypted' => encrypt('source-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'Europe Shared',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('target-token'),
            'api_token_encrypted' => encrypt('target-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'server_node_id' => $sourceNode->id,
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.show', $gym))
            ->post(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        // Assert the hostname guard specifically: a bare "has an error" check
        // passes on any failure, including one from an unrelated later step.
        $response->assertSessionHas(
            'error',
            'This gym cannot be migrated while the source node uses the same public hostname '
            . '(flexfitness.gyms.software). Rehome or decommission the source node first, then retry.'
        );

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => $sourceNode->id,
        ]);
        $this->assertDatabaseCount('tenant_migrations', 0);
    }

    #[Test]
    public function assign_server_is_blocked_when_gym_has_existing_users_and_requires_migration(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        // Create more than one user for this gym to simulate an existing tenant dataset.
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        User::factory()->member()->create(['gym_id' => $gym->id]);

        $targetNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.show', $gym))
            ->post(route('admin.gyms.assign-server', $gym), [
                'server_node_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => null,
        ]);
    }

    #[Test]
    public function assign_server_is_blocked_when_gym_already_has_a_client_server_assigned(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $sourceNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('source-token'),
            'api_token_encrypted' => encrypt('source-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'us-1',
            'url' => 'https://us-1.example.test',
            'region' => 'us-east',
            'api_token_hash' => Hash::make('target-token'),
            'api_token_encrypted' => encrypt('target-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $sourceNode->id,
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.show', $gym))
            ->post(route('admin.gyms.assign-server', $gym), [
                'server_node_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', 'This gym already has an assigned server. Use "Migrate Tenant Data" to move it.');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => $sourceNode->id,
        ]);
    }

    #[Test]
    public function migrating_awaiting_approval_gym_to_client_keeps_owner_visible_on_admin_and_includes_owner_in_import_payload(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
        config()->set('tenancy.purge_source_after_migration', true);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Pending Move Gym',
            'server_node_id' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'pending-move-owner@example.test',
            'approved_at' => null,
            'approved_by' => null,
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://europe-1.example.test/api/internal/tenants/import-single-db-package*' => Http::response([
                'success' => true,
            ], 200),
            'https://europe-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => $targetNode->id,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $owner->id,
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'approved_at' => null,
            'approved_by' => null,
        ]);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_contains($request->url(), '/api/internal/tenants/import');
        });

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee($owner->email);
    }

    #[Test]
    public function migrating_self_registered_inactive_unapproved_owner_preserves_user_on_admin_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
        config()->set('tenancy.purge_source_after_migration', true);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        // Simulate the exact self-registration flow:
        // RegisteredUserController creates the gym with subscription_status=none,
        // then the owner with is_active=false, approved_at=null (awaiting approval).
        $gym = Gym::factory()->create([
            'name' => 'Self-Registered Gym',
            'server_node_id' => null,
            'subscription_status' => 'none',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'self-registered@example.test',
            'approved_at' => null,
            'approved_by' => null,
            'is_active' => false,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://europe-1.example.test/api/internal/tenants/import-single-db-package*' => Http::response([
                'success' => true,
            ], 200),
            'https://europe-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        // Gym should now be on the target node.
        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => $targetNode->id,
        ]);

        // The unapproved, inactive owner must still exist on the admin node
        // with their original state intact.
        $this->assertDatabaseHas('users', [
            'id' => $owner->id,
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'approved_at' => null,
            'approved_by' => null,
            'is_active' => false,
        ]);

        // The owner must appear in the awaiting-approval queue.
        $this->actingAs($admin)
            ->get(route('admin.users.awaiting-approval'))
            ->assertOk()
            ->assertSee($owner->email);

        // Unapproved owners must NOT appear in awaiting-onboarding until approved.
        $this->actingAs($admin)
            ->get(route('admin.gyms.awaiting-onboarding'))
            ->assertOk()
            ->assertDontSee($gym->name);

        // The owner's email must be visible in admin users index.
        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee($owner->email);

        // Verify the import was attempted on the target node.
        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_contains($request->url(), '/api/internal/tenants/import-single-db-package');
        });
    }

    #[Test]
    public function migrating_remote_single_db_tenant_uses_source_gym_settings_snapshot_for_target_import_payload(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
        config()->set('tenancy.purge_source_after_migration', false);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $sourceNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('source-token'),
            'api_token_encrypted' => encrypt('source-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'us-1',
            'url' => 'https://us-1.example.test',
            'region' => 'us-east',
            'api_token_hash' => Hash::make('target-token'),
            'api_token_encrypted' => encrypt('target-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'server_node_id' => $sourceNode->id,
            'settings' => [
                'website' => [
                    'status' => 'draft',
                ],
                'integrations' => [
                    'stripe' => [
                        'enabled' => false,
                    ],
                ],
            ],
            'kiosk_settings' => [
                'registration_payment_methods' => ['card_present'],
            ],
            'notification_settings' => [
                'send_weekly_report' => false,
            ],
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $sourceSnapshotSettings = [
            'website' => [
                'status' => 'published',
            ],
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'secret' => 'sk_live_source_snapshot',
                    'account_id' => 'acct_source_snapshot',
                    'environment' => 'live',
                ],
                'gocardless' => [
                    'enabled' => true,
                ],
            ],
            'biometric' => [
                'url' => 'https://bio.flexfitness.example.test',
                'api_key' => 'bio-source-key',
            ],
        ];

        $sourceSnapshotKioskSettings = [
            'registration_payment_methods' => ['stripe', 'paypal'],
            'check_in_methods' => ['member_qr', 'manual'],
        ];

        $sourceSnapshotNotificationSettings = [
            'send_weekly_report' => true,
            'marketing_opt_in_default' => true,
        ];

        $sourceGymSnapshot = [
            'uuid' => $gym->uuid,
            'name' => 'Flex Fitness Gym (Source)',
            'slug' => 'flex-fitness-source',
            'description' => 'Source gym snapshot',
            'email' => 'owner@flexfitness.example.test',
            'phone' => '+44 20 7946 0018',
            'website' => 'https://flexfitness.example.test',
            'address_line_1' => '1 Source Street',
            'address_line_2' => 'Suite 200',
            'city' => 'London',
            'county' => 'Greater London',
            'postcode' => 'SW1A 1AA',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en_GB',
            'subscription_status' => 'active',
            'trial_ends_at' => $gym->trial_ends_at?->toIso8601String(),
            'subscription_ends_at' => $gym->subscription_ends_at?->toIso8601String(),
            'stripe_customer_id' => 'cus_source_snapshot',
            'stripe_subscription_id' => 'sub_source_snapshot',
            'settings' => $sourceSnapshotSettings,
            'kiosk_settings' => $sourceSnapshotKioskSettings,
            'notification_settings' => $sourceSnapshotNotificationSettings,
            'is_active' => true,
        ];

        Http::fake([
            'https://europe-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://us-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://europe-1.example.test/api/internal/tenants/export-single-db-package*' => Http::response([
                'success' => true,
                'source_gym_id' => 9001,
                'package_encoding' => 'json',
                'package_data' => '{"version":1}',
                'user_count' => 1,
                'table_counts' => [
                    'memberships' => 10,
                ],
                'gym' => $sourceGymSnapshot,
            ], 200),
            'https://europe-1.example.test/api/internal/tenants/export-photos*' => Http::response([
                'success' => true,
                'encoding' => 'json',
                'data' => json_encode([
                    'member_photos' => [],
                    'webcam_photos' => [],
                    'gym_media' => [],
                ], JSON_THROW_ON_ERROR),
                'member_photo_count' => 0,
                'webcam_photo_count' => 0,
            ], 200),
            'https://us-1.example.test/api/internal/tenants/import-single-db-package*' => Http::response([
                'success' => true,
                'target_gym_id' => 222,
                'migrated_users' => 1,
                'table_counts' => [
                    'memberships' => 10,
                ],
            ], 200),
            'https://us-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
            'https://europe-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $importRequestEntry = collect(Http::recorded())->first(function (array $entry): bool {
            $request = $entry[0] ?? null;

            return $request instanceof HttpClientRequest
                && str_contains($request->url(), '/api/internal/tenants/import-single-db-package');
        });

        $this->assertIsArray($importRequestEntry, 'Expected import-single-db-package request was not sent.');

        /** @var HttpClientRequest $importRequest */
        $importRequest = $importRequestEntry[0];
        $payload = $importRequest->data();
        $gymPayload = $payload['gym'] ?? null;

        $this->assertIsArray($gymPayload);
        $this->assertSame('published', data_get($gymPayload, 'settings.website.status'));
        $this->assertSame('sk_live_source_snapshot', data_get($gymPayload, 'settings.integrations.stripe.secret'));
        $this->assertSame('acct_source_snapshot', data_get($gymPayload, 'settings.integrations.stripe.account_id'));
        $this->assertSame('bio-source-key', data_get($gymPayload, 'settings.biometric.api_key'));
        $this->assertSame($sourceSnapshotKioskSettings, $gymPayload['kiosk_settings'] ?? null);
        $this->assertSame($sourceSnapshotNotificationSettings, $gymPayload['notification_settings'] ?? null);
    }

    #[Test]
    public function migrating_remote_single_db_tenant_fails_when_source_gym_snapshot_is_missing(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $sourceNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('source-token'),
            'api_token_encrypted' => encrypt('source-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'us-1',
            'url' => 'https://us-1.example.test',
            'region' => 'us-east',
            'api_token_hash' => Hash::make('target-token'),
            'api_token_encrypted' => encrypt('target-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Strict Snapshot Gym',
            'server_node_id' => $sourceNode->id,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://us-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://europe-1.example.test/api/internal/tenants/export-single-db-package*' => Http::response([
                'success' => true,
                'source_gym_id' => 9001,
                'package_encoding' => 'json',
                'package_data' => '{"version":1}',
                'user_count' => 1,
                'table_counts' => [
                    'memberships' => 10,
                ],
                // gym snapshot intentionally omitted
            ], 200),
            'https://us-1.example.test/api/internal/tenants/import-single-db-package*' => Http::response([
                'success' => true,
            ], 200),
            'https://us-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
            'https://europe-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->postJson(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $targetNode->id,
            ]);

        $response->assertStatus(500)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertStringContainsString(
            'snapshot',
            mb_strtolower((string) $response->json('message', ''))
        );
        $this->assertStringContainsString(
            'fallback',
            mb_strtolower((string) $response->json('message', ''))
        );

        Http::assertNotSent(function (HttpClientRequest $request): bool {
            return str_contains($request->url(), '/api/internal/tenants/import-single-db-package');
        });
    }

    #[Test]
    public function migrating_single_db_tenant_sends_plan_assignment_fields_to_target_import_payload(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
        config()->set('tenancy.purge_source_after_migration', true);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $package = GymPackage::query()->create([
            'code' => 'pkg-migrate-plan-test',
            'name' => 'Migration Plan Test',
            'is_active' => true,
            'is_public' => true,
            'price' => 29,
            'billing_period' => 'monthly',
        ]);

        $trialEndsAt = now()->addDays(5)->startOfSecond();
        $subscriptionEndsAt = now()->addDays(40)->startOfSecond();

        $gym = Gym::factory()->create([
            'name' => 'Plan Sync Gym',
            'server_node_id' => null,
            'subscription_status' => 'active',
            'trial_ends_at' => $trialEndsAt,
            'subscription_ends_at' => $subscriptionEndsAt,
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_plan_sync_123',
            'stripe_subscription_id' => 'sub_plan_sync_123',
            'settings' => [
                'features' => [
                    'reach_enabled' => true,
                ],
            ],
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'mumbai-1',
            'url' => 'https://mumbai-1.example.test',
            'region' => 'asia',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://mumbai-1.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => '1.0.0',
                    'php_sapi' => 'fpm-fcgi',
                    'shell_exec_available' => true,
                    'proc_open_available' => true,
                ],
            ], 200),
            'https://mumbai-1.example.test/api/internal/tenants/import-single-db-package*' => Http::response([
                'success' => true,
                'target_gym_id' => 222,
                'migrated_users' => 1,
                'table_counts' => [
                    'users' => 1,
                ],
            ], 200),
            'https://mumbai-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.move-tenant', $gym), [
                'target_server_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpClientRequest $request) use ($package, $trialEndsAt, $subscriptionEndsAt): bool {
            if (!str_contains($request->url(), '/api/internal/tenants/import-single-db-package')) {
                return false;
            }

            $payload = $request->data();
            $gymPayload = $payload['gym'] ?? null;
            if (!is_array($gymPayload)) {
                return false;
            }

            return ($gymPayload['subscription_status'] ?? null) === 'active'
                && ($gymPayload['trial_ends_at'] ?? null) === $trialEndsAt->toIso8601String()
                && ($gymPayload['subscription_ends_at'] ?? null) === $subscriptionEndsAt->toIso8601String()
                && (int) ($gymPayload['gym_package_id'] ?? 0) === (int) $package->id
                && ($gymPayload['stripe_customer_id'] ?? null) === 'cus_plan_sync_123'
                && ($gymPayload['stripe_subscription_id'] ?? null) === 'sub_plan_sync_123'
                && (int) data_get($gymPayload, 'settings.package_assignment.gym_package_id') === (int) $package->id
                && data_get($gymPayload, 'settings.package_assignment.gym_network_package_id') === null
                && (int) data_get($gymPayload, 'settings.package_assignment.effective_package_id') === (int) $package->id
                && data_get($gymPayload, 'settings.features.reach_enabled') === true;
        });
    }
}
