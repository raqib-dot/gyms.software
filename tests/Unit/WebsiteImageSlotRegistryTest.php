<?php

namespace Tests\Unit;

use App\Support\Website\WebsiteImageSlotRegistry;
use Tests\TestCase;

class WebsiteImageSlotRegistryTest extends TestCase
{
    public function test_registry_exposes_slot_definitions_for_all_public_pages(): void
    {
        $registry = app(WebsiteImageSlotRegistry::class);

        $slots = collect($registry->all());

        $this->assertTrue($slots->contains(fn (array $slot): bool => $slot['id'] === 'home.hero.primary'));
        $this->assertTrue($slots->contains(fn (array $slot): bool => $slot['id'] === 'classes.hero.primary'));
        $this->assertTrue($slots->contains(fn (array $slot): bool => $slot['id'] === 'memberships.hero.primary'));
        $this->assertTrue($slots->contains(fn (array $slot): bool => $slot['id'] === 'contact.hero.primary'));

        foreach ($slots as $slot) {
            $this->assertArrayHasKey('id', $slot);
            $this->assertArrayHasKey('page', $slot);
            $this->assertArrayHasKey('label', $slot);
            $this->assertArrayHasKey('ratio', $slot);
            $this->assertArrayHasKey('template_keys', $slot);
            $this->assertArrayHasKey('default_asset_id', $slot);
            $this->assertArrayHasKey('recommended_asset_ids', $slot);
            $this->assertIsArray($slot['recommended_asset_ids']);
        }
    }
}
