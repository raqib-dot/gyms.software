<?php

namespace Tests\Unit;

use App\Support\Website\WebsiteImageCatalog;
use Tests\TestCase;

class WebsiteImageCatalogTest extends TestCase
{
    public function test_catalog_loads_local_assets_with_source_metadata(): void
    {
        $catalog = app(WebsiteImageCatalog::class);

        $assets = $catalog->all();

        $this->assertNotEmpty($assets);
        $this->assertContains($assets[0]['source'], ['pexels', 'unsplash']);
        $this->assertTrue(
            str_starts_with((string) $assets[0]['local_path'], '/images/website-gallery/')
                || str_starts_with((string) $assets[0]['local_path'], '/assets/images/')
        );
        $this->assertFileExists(public_path(ltrim($assets[0]['local_path'], '/')));
        $this->assertNotEmpty($assets[0]['license'] ?? $assets[0]['source_url'] ?? null);
    }

    public function test_catalog_returns_new_local_pexels_defaults_for_template_slots(): void
    {
        $catalog = app(WebsiteImageCatalog::class);

        $homeHero = $catalog->defaultForSlot('home.hero.primary', 'boutique');
        $facilityFeature = $catalog->defaultForSlot('facilities.feature.secondary', 'boutique');

        $this->assertIsArray($homeHero);
        $this->assertStringStartsWith('pexels-', (string) $homeHero['id']);
        $this->assertStringStartsWith('/assets/images/', (string) $homeHero['local_path']);
        $this->assertNotEmpty($homeHero['alt']);

        $this->assertIsArray($facilityFeature);
        $this->assertStringStartsWith('pexels-', (string) $facilityFeature['id']);
        $this->assertStringStartsWith('/assets/images/', (string) $facilityFeature['local_path']);
        $this->assertNotEmpty($facilityFeature['alt']);
    }
}
