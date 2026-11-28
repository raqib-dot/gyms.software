<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymsIndexRedesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_redesigned_all_gyms_page_with_key_controls_and_row_data(): void
    {
        config()->set('cluster.node_role', 'admin');
        // CloudflareSaasService reads the base domain from settings first, so
        // config alone leaves hostnames on whatever .env says.
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        Gym::factory()->create([
            'name' => 'North Studio',
            'email' => 'hello@north.test',
            'city' => 'London',
            'postcode' => 'E1 1AA',
            'subdomain' => 'northstudio',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

        $response->assertOk();
        $payload = $response->viewData('adminGymsPayload');

        $this->assertSame('All Gyms', $payload['meta']['title']);
        $this->assertNotEmpty($payload['routes']['create']);
        $this->assertNotEmpty($payload['filterOptions']['regions']);

        $row = $payload['table']['rows'][0];
        $this->assertSame('North Studio', $row['name']);
        $this->assertSame('hello@north.test', $row['email']);
        $this->assertSame('northstudio.gyms.software', $row['hostname']);
        $this->assertSame('Admin (local)', $row['server']);
        $this->assertSame('GB', $row['country']);
        $this->assertSame('London, GB', $row['location']);
        $this->assertSame('Active', $row['status']['label']);
        $this->assertArrayHasKey('users', $row);
        $this->assertArrayHasKey('memberships', $row);
        $this->assertNotEmpty($row['created']);
        $this->assertNotEmpty($row['actions']['view']);
        $this->assertNotEmpty($row['actions']['edit']);
        $this->assertNotEmpty($row['actions']['ssoLogin']);
    }

    public function test_all_gyms_page_ships_an_empty_table_payload_when_no_gyms_exist(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

        $response->assertOk();
        $payload = $response->viewData('adminGymsPayload');

        $this->assertSame([], $payload['table']['rows']);
        $this->assertSame(0, $payload['table']['total']);
        $this->assertNotEmpty($payload['routes']['create']);
    }
}
