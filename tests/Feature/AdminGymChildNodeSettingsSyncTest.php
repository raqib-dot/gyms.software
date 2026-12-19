<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymChildNodeSettingsSyncTest extends TestCase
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

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    public function test_admin_gym_update_syncs_member_import_setting_to_child_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        // ServerConnector signs each call with a nonce it also appends to the
        // query string (?__cn=&cn=), so a stub URL without the trailing wildcard
        // matches nothing and the request escapes to the real network.
        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        $response->assertRedirect(route('admin.gyms.show', $gym->fresh()));
        $this->assertTrue((bool) $gym->fresh()->getSetting('features.member_import_enabled', false));

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            if (!$this->isTenantProvisionRequest($request)) {
                return false;
            }

            $gymPayload = $request['gym'] ?? null;
            if (!is_array($gymPayload)) {
                return false;
            }

            return ($gymPayload['uuid'] ?? null) === $gym->uuid
                && (($gymPayload['settings']['features']['member_import_enabled'] ?? null) === true);
        });
    }

    public function test_admin_gym_update_sync_does_not_push_tenant_managed_integration_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
                'integrations' => [
                    'stripe' => ['enabled' => false],
                    'paypal' => ['enabled' => false],
                ],
            ],
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            if (!$this->isTenantProvisionRequest($request)) {
                return false;
            }

            $gymPayload = $request['gym'] ?? null;
            if (!is_array($gymPayload)) {
                return false;
            }

            $settingsPayload = $gymPayload['settings'] ?? null;
            if (!is_array($settingsPayload)) {
                return false;
            }

            return ($gymPayload['uuid'] ?? null) === $gym->uuid
                && (($settingsPayload['features']['member_import_enabled'] ?? null) === true)
                && !array_key_exists('integrations', $settingsPayload);
        });
    }

    public function test_admin_gym_update_syncs_package_snapshot_to_child_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $package = GymPackage::query()->create([
            'code' => 'scale',
            'name' => 'Scale',
            'description' => 'Scale package',
            'display_order' => 4,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 479,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_scale',
            'features' => ['reports' => true],
            'limits' => ['kiosk_licenses' => 8],
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $targetNode->id,
            'gym_package_id' => $package->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        Http::assertSent(function (HttpClientRequest $request) use ($gym, $package): bool {
            if (!$this->isTenantProvisionRequest($request)) {
                return false;
            }

            $gymPayload = $request['gym'] ?? null;
            if (!is_array($gymPayload)) {
                return false;
            }

            return ($gymPayload['uuid'] ?? null) === $gym->uuid
                && (int) ($gymPayload['gym_package_id'] ?? 0) === (int) $package->id
                && data_get($gymPayload, 'package_snapshots.gym_package.code') === 'scale'
                && data_get($gymPayload, 'package_snapshots.gym_package.stripe_price_id') === 'price_scale'
                && (int) data_get($gymPayload, 'settings.package_assignment.effective_package_id') === (int) $package->id;
        });
    }

    public function test_admin_gym_update_sync_does_not_push_tenant_managed_website_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
                'website' => [
                    'status' => 'draft',
                    'template_key' => 'boxing-club',
                ],
            ],
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            if (!$this->isTenantProvisionRequest($request)) {
                return false;
            }

            $gymPayload = $request['gym'] ?? null;
            if (!is_array($gymPayload)) {
                return false;
            }

            $settingsPayload = $gymPayload['settings'] ?? null;
            if (!is_array($settingsPayload)) {
                return false;
            }

            return ($gymPayload['uuid'] ?? null) === $gym->uuid
                && (($settingsPayload['features']['member_import_enabled'] ?? null) === true)
                && !array_key_exists('website', $settingsPayload);
        });
    }

    public function test_admin_gym_update_sync_pushes_auto_managed_biometric_tunnel_settings_to_child_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
                'biometric' => [
                    'tunnel' => [
                        'auto_managed' => true,
                        'tunnel_id' => 'sync-tunnel-id',
                        'tunnel_token' => 'sync-tunnel-token',
                        'hostname' => 'bio-sync-gym.gyms.software',
                    ],
                ],
            ],
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            if (!$this->isTenantProvisionRequest($request)) {
                return false;
            }

            $gymPayload = $request['gym'] ?? null;
            if (!is_array($gymPayload)) {
                return false;
            }

            $settingsPayload = $gymPayload['settings'] ?? null;
            if (!is_array($settingsPayload)) {
                return false;
            }

            return ($gymPayload['uuid'] ?? null) === $gym->uuid
                && (($settingsPayload['biometric']['tunnel']['tunnel_id'] ?? null) === 'sync-tunnel-id')
                && (($settingsPayload['biometric']['tunnel']['hostname'] ?? null) === 'bio-sync-gym.gyms.software');
        });
    }

    public function test_admin_gym_update_shows_warning_when_child_node_sync_fails(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => false,
                'message' => 'node rejected update',
            ], 500),
        ]);

        $response = $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        $response->assertRedirect(route('admin.gyms.show', $gym->fresh()));
        $response->assertSessionHas('warning');
        $this->assertTrue((bool) $gym->fresh()->getSetting('features.member_import_enabled', false));
    }

    public function test_admin_gym_json_update_returns_the_sync_warning_and_does_not_flash_it_for_a_later_page(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => false,
                'message' => 'node rejected update',
            ], 500),
        ]);

        // The React edit page saves with a JSON request and shows the returned
        // warnings itself, so the same text must not also be flashed to the
        // session and pop up again on whatever page the admin opens next.
        $response = $this->actingAs($admin)->putJson(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]));

        $response->assertOk();
        $warnings = $response->json('warnings');
        $this->assertIsArray($warnings);
        $this->assertStringContainsString('sync to europe-1 failed', implode(' ', $warnings));
        $response->assertSessionMissing('warning');
        $response->assertSessionMissing('success');
    }

    public function test_admin_gym_update_recovers_from_stale_custom_domain_hostname_id_during_cloudflare_sync(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
            'name' => 'US Dallas',
            'url' => 'https://dallas.example.test',
            'region' => 'us-central',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $targetNode->id,
            'custom_domain' => 'members.i4i-gym.example.test',
            'custom_domain_hostname_id' => 'cf-custom-host-stale',
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        Http::fake([
            'https://dallas.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/cf-custom-host-stale' => Http::response([
                'success' => false,
                'errors' => [
                    ['message' => 'The custom hostname was not found.'],
                ],
            ], 404),
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'cf-custom-host-new',
                ],
            ], 200),
            // The www address is looked up by name first; it is not there yet.
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames?*' => Http::response([
                'success' => true,
                'result' => [],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
            'custom_domain' => 'members.i4i-gym.example.test',
        ]));

        $response->assertRedirect(route('admin.gyms.show', $gym->fresh()));
        $response->assertSessionMissing('warning');

        $gym->refresh();

        $this->assertSame('cf-custom-host-new', $gym->custom_domain_hostname_id);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'PATCH'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/cf-custom-host-stale';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request['hostname'] === 'members.i4i-gym.example.test';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request['hostname'] === 'www.members.i4i-gym.example.test';
        });
    }

    public function test_admin_gym_update_tells_the_node_which_fields_the_edit_emptied(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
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
            'server_node_id' => $targetNode->id,
            'email' => 'desk@example.test',
            'phone' => '01234 567890',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        // The admin removes the trial end date and the phone number.
        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'phone' => '',
            'trial_ends_at' => '',
        ]))->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $gym->refresh();
        $this->assertNull($gym->phone);
        $this->assertNull($gym->trial_ends_at);

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            if (! $this->isTenantProvisionRequest($request) || ($request['gym']['uuid'] ?? null) !== $gym->uuid) {
                return false;
            }

            $cleared = $request['cleared_gym_fields'] ?? null;

            return is_array($cleared)
                && in_array('phone', $cleared, true)
                && in_array('trial_ends_at', $cleared, true)
                && ! in_array('email', $cleared, true);
        });
    }

    public function test_admin_gym_update_that_empties_nothing_names_no_cleared_fields(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $targetNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        // The admin's copy has no phone or trial end date, for example because
        // the node's directory sync never landed. The node's values must stay.
        $gym = Gym::factory()->create([
            'server_node_id' => $targetNode->id,
            'phone' => null,
            'subscription_status' => 'trial',
            'trial_ends_at' => null,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'member_import_enabled' => '1',
        ]))->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            return $this->isTenantProvisionRequest($request)
                && ($request['gym']['uuid'] ?? null) === $gym->uuid
                && ! array_key_exists('cleared_gym_fields', $request->data());
        });
    }

    public function test_linking_a_gym_sends_the_network_package_to_the_other_gyms_node_too(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $pro = $this->networkPackage();
        [$gym, $otherGym] = $this->twoGymsOnTheirOwnNodes();

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
            'https://europe-2.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'linked_gym_ids' => [$gym->id, $otherGym->id],
            'gym_network_package_id' => $pro->id,
        ]))->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertSame($gym->fresh()->gym_network_id, $otherGym->fresh()->gym_network_id);

        Http::assertSent(fn (HttpClientRequest $request): bool => $this->isProvisionOfGymOnEuropeTwo($request, $otherGym)
            && (int) data_get($request['gym'], 'settings.package_assignment.gym_network_package_id') === (int) $pro->id);
    }

    public function test_unlinking_a_gym_tells_its_node_the_network_package_is_gone(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $pro = $this->networkPackage();
        [$gym, $otherGym] = $this->twoGymsOnTheirOwnNodes();

        $network = GymNetwork::query()->create([
            'name' => null,
            'share_dataset' => false,
            'gym_package_id' => $pro->id,
        ]);
        Gym::query()->whereIn('id', [$gym->id, $otherGym->id])->update(['gym_network_id' => $network->id]);
        $gym->refresh();

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
            'https://europe-2.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
        ]);

        // Leaving only the edited gym selected dissolves the network.
        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'linked_gym_ids' => [$gym->id],
        ]))->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertNull($otherGym->fresh()->gym_network_id);

        Http::assertSent(fn (HttpClientRequest $request): bool => $this->isProvisionOfGymOnEuropeTwo($request, $otherGym)
            && array_key_exists('gym_network_package_id', (array) data_get($request['gym'], 'settings.package_assignment'))
            && data_get($request['gym'], 'settings.package_assignment.gym_network_package_id') === null);
    }

    public function test_a_save_that_leaves_the_network_alone_does_not_push_the_other_gyms(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $pro = $this->networkPackage();
        [$gym, $otherGym] = $this->twoGymsOnTheirOwnNodes();

        $network = GymNetwork::query()->create([
            'name' => null,
            'share_dataset' => false,
            'gym_package_id' => $pro->id,
        ]);
        Gym::query()->whereIn('id', [$gym->id, $otherGym->id])->update(['gym_network_id' => $network->id]);
        $gym->refresh();

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
            'https://europe-2.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'name' => 'Renamed Gym',
            'linked_gym_ids' => [$gym->id, $otherGym->id],
            'gym_network_package_id' => $pro->id,
        ]))->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        Http::assertNotSent(fn (HttpClientRequest $request): bool => $this->isProvisionOfGymOnEuropeTwo($request, $otherGym));
    }

    public function test_a_linked_gym_whose_node_did_not_take_the_change_is_named_in_the_warning(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $pro = $this->networkPackage();
        [$gym, $otherGym] = $this->twoGymsOnTheirOwnNodes();

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
            'https://europe-2.example.test/api/internal/tenants/provision*' => Http::response(['success' => false, 'message' => 'node offline'], 500),
        ]);

        $response = $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'linked_gym_ids' => [$gym->id, $otherGym->id],
            'gym_network_package_id' => $pro->id,
        ]));

        $response->assertRedirect(route('admin.gyms.show', $gym->fresh()));
        $warning = (string) session('warning');
        $this->assertStringContainsString('Second Gym', $warning);
        $this->assertStringContainsString('europe-2', $warning);
    }

    /**
     * @return array{0: Gym, 1: Gym}
     */
    private function twoGymsOnTheirOwnNodes(): array
    {
        $gyms = [];
        foreach (['europe-1' => 'First Gym', 'europe-2' => 'Second Gym'] as $nodeName => $gymName) {
            $node = ServerNode::query()->create([
                'name' => $nodeName,
                'url' => 'https://'.$nodeName.'.example.test',
                'region' => 'eu-west',
                'api_token_hash' => Hash::make('test-token'),
                'api_token_encrypted' => encrypt('test-token'),
                'status' => 'active',
                'health_status' => 'healthy',
                'is_admin_node' => false,
            ]);

            $gyms[] = Gym::factory()->create([
                'name' => $gymName,
                'server_node_id' => $node->id,
            ]);
        }

        return $gyms;
    }

    private function networkPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Pro package',
            'display_order' => 5,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 599,
            'billing_period' => 'monthly',
            'features' => ['reports' => true],
            'limits' => ['max_gyms' => 5],
        ]);
    }

    private function isProvisionOfGymOnEuropeTwo(HttpClientRequest $request, Gym $gym): bool
    {
        return str_starts_with($request->url(), 'https://europe-2.example.test/api/internal/tenants/provision')
            && data_get($request['gym'] ?? null, 'uuid') === $gym->uuid;
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function gymUpdatePayload(Gym $gym, array $overrides = []): array
    {
        $payload = [
            'slug' => $gym->slug,
            'name' => $gym->name,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'description' => $gym->description,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'subscription_status' => $gym->subscription_status,
            'trial_ends_at' => $gym->trial_ends_at?->toISOString(),
            'is_active' => $gym->is_active ? 1 : 0,
            'tenant_database' => $gym->tenant_database,
            'subdomain' => $gym->subdomain,
            'custom_domain' => $gym->custom_domain,
        ];

        return array_merge($payload, $overrides);
    }

    private function isTenantProvisionRequest(HttpClientRequest $request): bool
    {
        return str_starts_with($request->url(), 'https://europe-1.example.test/api/internal/tenants/provision');
    }
}
