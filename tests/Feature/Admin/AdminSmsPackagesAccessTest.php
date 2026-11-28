<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSmsPackagesAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_access_sms_packages_index(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.sms-packages.index'));

        $response->assertOk();
        $response->assertSee('SMS Packages');
        // The page is a React island: the heading and card labels are rendered
        // client-side from the payload, so assert the mount point instead.
        $response->assertSee('admin-sms-packages-root');
        $response->assertSee(route('admin.sms-packages.rates.index', [], false));
    }

    public function test_software_admin_can_access_reach_sms_composer(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get('/admin/reach/sms')
            ->assertOk()
            ->assertSee('Send SMS')
            ->assertSee('Send a direct SMS to one or more platform users.');
    }
}
