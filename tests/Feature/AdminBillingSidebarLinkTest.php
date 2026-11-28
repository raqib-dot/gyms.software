<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBillingSidebarLinkTest extends TestCase
{
    use RefreshDatabase;

    private function adminSidebarNav(string $html): array
    {
        $this->assertSame(
            1,
            preg_match(
                '/<script[^>]*id="admin-sidebar-nav-props"[^>]*>(.*?)<\/script>/s',
                $html,
                $matches
            ),
            'Admin sidebar nav JSON payload not found in page.'
        );

        $nav = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($nav);

        return $nav;
    }

    private function sidebarHrefs(array $nav): array
    {
        $hrefs = [];
        foreach ($nav as $section) {
            foreach (($section['items'] ?? []) as $item) {
                $hrefs[] = $item['href'] ?? '';
            }
        }

        return $hrefs;
    }

    public function test_admin_sidebar_contains_direct_link_to_stripe_payments_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk();
        $nav = $this->adminSidebarNav($response->getContent());

        $this->assertContains(route('admin.billing.payments'), $this->sidebarHrefs($nav));
    }

    public function test_admin_sidebar_contains_addons_link_directly_after_gym_packages(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk();
        $hrefs = $this->sidebarHrefs($this->adminSidebarNav($response->getContent()));

        $packagesPosition = array_search(route('admin.packages.index'), $hrefs, true);
        $addonsPosition = array_search(route('admin.addons.index'), $hrefs, true);
        $emailPackagesPosition = array_search(route('admin.email-packages.index'), $hrefs, true);

        $this->assertNotFalse($packagesPosition);
        $this->assertNotFalse($addonsPosition);
        $this->assertNotFalse($emailPackagesPosition);
        $this->assertGreaterThan($packagesPosition, $addonsPosition);
        $this->assertLessThan($emailPackagesPosition, $addonsPosition);
    }
}
