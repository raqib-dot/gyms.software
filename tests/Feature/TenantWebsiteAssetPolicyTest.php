<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantWebsiteAssetPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    public function test_template_gallery_and_public_pages_do_not_hotlink_remote_website_assets(): void
    {
        $owner = $this->createOwnerWithWebsitePackage();

        $settingsResponse = $this->actingAs($owner)->get(route('settings.website'));

        $settingsResponse->assertOk();
        $settingsResponse->assertDontSee('pexels.com', false);
        $settingsResponse->assertDontSee('images.pexels.com', false);
        $settingsResponse->assertDontSee('unsplash.com', false);
        $settingsResponse->assertDontSee('images.unsplash.com', false);
        $settingsResponse->assertSee('/images/website-templates/strength-preview.jpg', false);

        $publicResponse = $this->get('http://assetpolicy.gyms.software/');

        $publicResponse->assertOk();
        $publicResponse->assertDontSee('pexels.com', false);
        $publicResponse->assertDontSee('images.pexels.com', false);
        $publicResponse->assertDontSee('unsplash.com', false);
        $publicResponse->assertDontSee('images.unsplash.com', false);
        $publicResponse->assertSee('/assets/images/', false);
    }

    public function test_catalog_manifest_exists_for_local_gallery_assets(): void
    {
        $manifestPath = base_path('docs/website-assets/catalog-manifest.json');

        $this->assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true);

        $this->assertIsArray($manifest);
        $this->assertSame('Serve downloaded local copies only', data_get($manifest, 'source_policy.runtime'));
        $this->assertFalse((bool) data_get($manifest, 'source_policy.hotlinking', true));
        $this->assertArrayHasKey('assets', $manifest);
        $assets = collect((array) $manifest['assets']);

        $this->assertNotEmpty($assets);
        $this->assertTrue($assets->contains(fn (array $asset): bool => ($asset['source'] ?? null) === 'pexels'));
        $this->assertTrue($assets->contains(fn (array $asset): bool => ($asset['source'] ?? null) === 'unsplash'));

        foreach ($assets as $asset) {
            $this->assertNotEmpty($asset['id'] ?? null);
            $this->assertContains($asset['source'] ?? null, ['pexels', 'unsplash']);
            $this->assertNotEmpty($asset['license'] ?? $asset['source_url'] ?? null);
            $this->assertNotEmpty($asset['local_path'] ?? null);
            $this->assertTrue(
                str_starts_with((string) $asset['local_path'], '/images/website-gallery/')
                    || str_starts_with((string) $asset['local_path'], '/assets/images/'),
                'Expected shipped catalog images to use a local public asset path.'
            );
            $this->assertStringNotContainsString('pexels.com', (string) $asset['local_path']);
            $this->assertStringNotContainsString('unsplash.com', (string) $asset['local_path']);
            $this->assertFileExists(public_path(ltrim((string) $asset['local_path'], '/')));
            if (! empty($asset['webp_path'])) {
                $this->assertStringStartsWith('/assets/images/', (string) $asset['webp_path']);
                $this->assertFileExists(public_path(ltrim((string) $asset['webp_path'], '/')));
            }
            $this->assertNotEmpty((array) ($asset['template_keys'] ?? []));
            $this->assertNotEmpty((array) ($asset['slots'] ?? []));
        }

        $coverage = [];

        foreach ($assets as $asset) {
            foreach ((array) ($asset['template_keys'] ?? []) as $templateKey) {
                $coverage[$templateKey] = ($coverage[$templateKey] ?? 0) + 1;
            }
        }

        foreach (['boutique', 'combat', 'functional', 'strength', 'wellness', 'yoga'] as $templateKey) {
            $this->assertGreaterThanOrEqual(
                6,
                $coverage[$templateKey] ?? 0,
                "Expected at least 6 shipped gallery assets for [{$templateKey}]."
            );
        }
    }

    private function createOwnerWithWebsitePackage(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'asset-policy-package',
            'name' => 'Asset Policy Package',
            'description' => 'Website package',
            'display_order' => 1,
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

        $gym = Gym::factory()->subscribed()->create([
            'subdomain' => 'assetpolicy',
            'gym_package_id' => $package->id,
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'classes' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
    }
}
