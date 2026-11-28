<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Services\StripeSubscriptionPackageSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClusterProvisionTenantSettingsMergeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function gym_package_supports_the_website_feature_alias(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'website-'.strtolower(\Illuminate\Support\Str::random(6)),
            'name' => 'Website',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        $this->assertTrue($package->hasFeature('website_enabled'));
        $this->assertTrue($package->hasFeature('website'));
    }

    #[Test]
    public function provision_tenant_merges_partial_settings_without_dropping_existing_integration_flags(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create([
            'settings' => [
                'integrations' => [
                    'stripe' => ['enabled' => false],
                    'paypal' => ['enabled' => false],
                ],
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'settings' => [
                    'features' => [
                        'member_import_enabled' => true,
                    ],
                ],
            ],
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $gym->refresh();

        $this->assertTrue((bool) $gym->getSetting('features.member_import_enabled', false));
        $this->assertFalse((bool) $gym->getSetting('integrations.stripe.enabled', true));
        $this->assertFalse((bool) $gym->getSetting('integrations.paypal.enabled', true));
    }

    #[Test]
    public function provision_tenant_forces_gym_server_assignment_to_the_current_client_node(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $currentNode = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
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
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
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

        $gym = Gym::factory()->create([
            'server_node_id' => $wrongNode->id,
            'pending_server_node_id' => $wrongNode->id,
        ]);

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'server_node_id' => null,
            ],
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $gym->refresh();

        $this->assertSame((int) $currentNode->id, (int) $gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
    }

    #[Test]
    public function provision_tenant_merges_partial_settings_without_dropping_existing_website_settings(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create([
            'settings' => [
                'website' => [
                    'status' => 'draft',
                    'template_key' => 'strength-studio',
                ],
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'settings' => [
                    'features' => [
                        'member_import_enabled' => true,
                    ],
                ],
            ],
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $gym->refresh();

        $this->assertSame('draft', $gym->getSetting('website.status'));
        $this->assertSame('strength-studio', $gym->getSetting('website.template_key'));
        $this->assertTrue((bool) $gym->getSetting('features.member_import_enabled', false));
    }

    #[Test]
    public function provision_tenant_ignores_unknown_gym_package_foreign_key_and_persists_assignment_metadata(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $localPackage = GymPackage::query()->create([
            'code' => 'local-basic-'.strtolower(\Illuminate\Support\Str::random(6)),
            'name' => 'Local Basic',
            'description' => 'Local package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => false,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $localPackage->id,
            'settings' => [],
        ]);

        $unknownPackageId = 99991;

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'gym_package_id' => $unknownPackageId,
                'settings' => [
                    'package_assignment' => [
                        'gym_package_id' => $unknownPackageId,
                        'gym_network_package_id' => null,
                        'effective_package_id' => $unknownPackageId,
                    ],
                ],
            ],
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $gym->refresh();

        $this->assertSame((int) $localPackage->id, (int) $gym->gym_package_id);
        $this->assertSame($unknownPackageId, (int) $gym->getSetting('package_assignment.gym_package_id'));
        $this->assertSame($unknownPackageId, (int) $gym->getSetting('package_assignment.effective_package_id'));
        $this->assertNull($gym->getSetting('package_assignment.gym_network_package_id'));
    }

    #[Test]
    public function provision_tenant_clears_existing_custom_domain_when_null_is_sent(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create([
            'subdomain' => 'i4i-gym',
            'custom_domain' => 'i3i3.com',
            'custom_domain_hostname_id' => 'cf-custom-host-001',
        ]);

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'subdomain' => 'i4i-gym',
                'custom_domain' => null,
                'custom_domain_hostname_id' => null,
            ],
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $gym->refresh();

        $this->assertSame('i4i-gym', $gym->subdomain);
        $this->assertNull($gym->custom_domain);
        $this->assertNull($gym->custom_domain_hostname_id);
    }

    #[Test]
    public function provision_tenant_mirrors_a_package_under_the_admin_id_when_a_local_row_already_has_its_code(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);
        // The node tells the admin about the gym after the update; no real call.
        Http::fake();

        // This node's own Scale row, under the node's own id, as the catalogue
        // migration makes it on a freshly launched node.
        $localScale = GymPackage::query()->where('code', 'scale')->first()
            ?? GymPackage::query()->create([
                'code' => 'scale',
                'name' => 'Scale',
                'description' => 'Local copy',
                'display_order' => 2,
                'is_active' => true,
                'is_public' => true,
                'currency' => 'USD',
                'price' => 337,
                'billing_period' => 'monthly',
                'features' => [],
                'limits' => ['max_members' => 1],
            ]);
        $adminScaleId = (int) GymPackage::query()->max('id') + 10;

        $gym = Gym::factory()->create(['settings' => []]);

        $this->actAsCurrentClientNode();

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'gym_package_id' => $adminScaleId,
                'package_snapshots' => [
                    'gym_package' => [
                        'id' => $adminScaleId,
                        'code' => 'scale',
                        'name' => 'Scale',
                        'description' => 'Built for expanding fitness businesses.',
                        'display_order' => 2,
                        'is_active' => true,
                        'is_public' => true,
                        'currency' => 'USD',
                        'price' => 337,
                        'billing_period' => 'monthly',
                        'stripe_price_id' => 'price_scale',
                        'features' => ['classes_enabled' => true],
                        'limits' => ['max_members' => 1500],
                    ],
                ],
                'settings' => [
                    'package_assignment' => [
                        'gym_package_id' => $adminScaleId,
                        'gym_network_package_id' => null,
                        'effective_package_id' => $adminScaleId,
                    ],
                ],
            ],
        ]);

        $response->assertOk()->assertJson(['success' => true]);

        // The gym keeps the admin's id, the one the node asks the admin about
        // and sends back in its billing sync. The local row's id would be
        // another package on the admin.
        $gym->refresh();
        $this->assertSame($adminScaleId, (int) $gym->gym_package_id);
        $this->assertSame($adminScaleId, (int) $gym->getSetting('package_assignment.gym_package_id'));
        $this->assertSame($adminScaleId, (int) $gym->getSetting('package_assignment.effective_package_id'));

        $mirror = GymPackage::query()->findOrFail($adminScaleId);
        $this->assertSame('scale', $mirror->code);
        $this->assertSame(1500, (int) data_get($mirror->limits, 'max_members'));

        // The node's own copy gave the code up and left the public list, but
        // is kept for any gym that still points at it.
        $localScale->refresh();
        $this->assertNotSame('scale', $localScale->code);
        $this->assertFalse((bool) $localScale->is_public);
    }

    #[Test]
    public function a_renewal_after_the_mirror_is_made_finds_the_admin_package_not_the_released_local_row(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);
        Http::fake();

        // A node an older sync already got wrong: its own Scale row carries the
        // admin Scale's Stripe prices, under the node's own id.
        $localScale = GymPackage::query()->where('code', 'scale')->first()
            ?? GymPackage::query()->create([
                'code' => 'scale',
                'name' => 'Scale',
                'description' => 'Local copy',
                'display_order' => 2,
                'is_active' => true,
                'is_public' => true,
                'currency' => 'USD',
                'price' => 337,
                'billing_period' => 'monthly',
                'features' => [],
                'limits' => ['max_members' => 1],
            ]);
        $localScale->forceFill([
            'stripe_price_id' => 'price_scale',
            'annual_stripe_price_id' => 'price_scale_annual',
            'prices' => [
                'GBP' => [
                    'price' => 269,
                    'stripe_price_id' => 'price_scale_gbp',
                    'annual_price' => 2690,
                    'annual_stripe_price_id' => 'price_scale_gbp_annual',
                ],
            ],
            'legacy_stripe_price_ids' => ['GBP' => ['price_scale_retired']],
        ])->save();
        $adminScaleId = (int) GymPackage::query()->max('id') + 10;

        $gym = Gym::factory()->create(['settings' => []]);

        $this->actAsCurrentClientNode();

        $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'gym_package_id' => $adminScaleId,
                'package_snapshots' => [
                    'gym_package' => [
                        'id' => $adminScaleId,
                        'code' => 'scale',
                        'name' => 'Scale',
                        'description' => 'Built for expanding fitness businesses.',
                        'display_order' => 2,
                        'is_active' => true,
                        'is_public' => true,
                        'currency' => 'USD',
                        'price' => 337,
                        'billing_period' => 'monthly',
                        'stripe_price_id' => 'price_scale',
                        'annual_price' => 3370,
                        'annual_stripe_price_id' => 'price_scale_annual',
                        'prices' => [
                            'GBP' => [
                                'price' => 269,
                                'stripe_price_id' => 'price_scale_gbp',
                                'annual_price' => 2690,
                                'annual_stripe_price_id' => 'price_scale_gbp_annual',
                            ],
                        ],
                        'features' => ['classes_enabled' => true],
                        'limits' => ['max_members' => 1500],
                    ],
                ],
            ],
        ])->assertOk()->assertJson(['success' => true]);

        // What a forwarded renewal event does on the node: find the package by
        // the subscription's price, with no other hint.
        $resolver = app(StripeSubscriptionPackageSyncService::class);
        foreach (['price_scale', 'price_scale_annual', 'price_scale_gbp', 'price_scale_gbp_annual'] as $priceId) {
            $resolved = $resolver->resolvePackageFromSubscription([
                'items' => ['data' => [['price' => ['id' => $priceId]]]],
            ]);

            $this->assertInstanceOf(GymPackage::class, $resolved, $priceId);
            $this->assertSame($adminScaleId, (int) $resolved->id, $priceId);
        }

        // A retired price the admin did not send is left unmatched rather than
        // put back on the node's own row.
        $this->assertNull($resolver->resolvePackageFromSubscription([
            'items' => ['data' => [['price' => ['id' => 'price_scale_retired']]]],
        ]));

        // The released row keeps its amounts, features and limits for any gym
        // still pointing at it, but no Stripe price.
        $localScale->refresh();
        $this->assertNotSame('scale', $localScale->code);
        $this->assertSame('', trim((string) $localScale->stripe_price_id));
        $this->assertSame('', trim((string) $localScale->annual_stripe_price_id));
        $this->assertSame('', (string) data_get($localScale->prices, 'GBP.stripe_price_id'));
        $this->assertSame('', (string) data_get($localScale->prices, 'GBP.annual_stripe_price_id'));
        $this->assertEquals(269, data_get($localScale->prices, 'GBP.price'));
        $this->assertNull($localScale->legacy_stripe_price_ids);
    }

    #[Test]
    public function provision_tenant_clears_contact_and_trial_fields_the_admin_emptied(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create([
            'email' => 'desk@example.test',
            'phone' => '01234 567890',
            'address_line_1' => '1 High Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'description' => 'Written by the owner on their node.',
            'website' => 'https://owner.example.test',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        $response = $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'email' => null,
                'phone' => null,
                'address_line_1' => null,
                'city' => null,
                'postcode' => null,
                // The admin removed the trial end date to reopen the trial.
                'trial_ends_at' => null,
                // The admin's copy of these is not kept in step with the node,
                // so a blank there must not wipe what the owner wrote.
                'description' => null,
                'website' => null,
                // Columns with defaults still ignore a null.
                'timezone' => null,
                'currency' => null,
            ],
            // What the admin's edit emptied. Naming a field the node does not
            // take clears from changes nothing.
            'cleared_gym_fields' => [
                'email', 'phone', 'address_line_1', 'city', 'postcode', 'trial_ends_at',
                'description', 'website', 'timezone', 'currency',
            ],
        ]);

        $response->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertNull($gym->email);
        $this->assertNull($gym->phone);
        $this->assertNull($gym->address_line_1);
        $this->assertNull($gym->city);
        $this->assertNull($gym->postcode);
        $this->assertNull($gym->trial_ends_at);
        $this->assertSame('Written by the owner on their node.', $gym->description);
        $this->assertSame('https://owner.example.test', $gym->website);
        $this->assertSame('Europe/London', $gym->timezone);
        $this->assertSame('GBP', $gym->currency);
    }

    #[Test]
    public function provision_tenant_keeps_contact_and_trial_fields_when_the_push_does_not_say_they_were_cleared(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create([
            'email' => 'desk@example.test',
            'phone' => '01234 567890',
            'address_line_1' => '1 High Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(5),
        ]);

        // A push for another reason (skipping billing, the tunnel) carries the
        // admin's whole gym row. Its blanks may only mean the node's own
        // values never reached the admin, so they must not wipe them.
        $this->postJson('/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gym->uuid,
                'name' => $gym->name,
                'email' => null,
                'phone' => null,
                'address_line_1' => null,
                'city' => null,
                'postcode' => null,
                'trial_ends_at' => null,
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $gym->refresh();
        $this->assertSame('desk@example.test', $gym->email);
        $this->assertSame('01234 567890', $gym->phone);
        $this->assertSame('1 High Street', $gym->address_line_1);
        $this->assertSame('Leeds', $gym->city);
        $this->assertSame('LS1 1AA', $gym->postcode);
        // A trial gym with no end date would count as subscribed.
        $this->assertNotNull($gym->trial_ends_at);
        $this->assertTrue($gym->trial_ends_at->isFuture());
    }

    private function actAsCurrentClientNode(): ServerNode
    {
        $node = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'This Client Node',
            'url' => 'https://this-client-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', (string) $node->uuid);

        return $node;
    }
}
