<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymEditRoutingModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_page_bootstraps_byod_routing_mode(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'i4i-gym',
            'custom_domain' => 'members.i4i-gym.example.test',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();

        $payload = $this->adminGymEditPayload((string) $response->getContent());

        $this->assertSame('custom_domain', data_get($payload, 'domain.mode'));
        $this->assertSame('i4i-gym', data_get($payload, 'domain.subdomain'));
        $this->assertSame('members.i4i-gym.example.test', data_get($payload, 'domain.customDomain'));
        $this->assertSame('https://members.i4i-gym.example.test', data_get($payload, 'domain.activeLoginUrl'));
    }

    public function test_edit_page_bootstraps_platform_subdomain_routing_mode(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'i4i-gym',
            'custom_domain' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();

        $payload = $this->adminGymEditPayload((string) $response->getContent());

        $this->assertSame('subdomain', data_get($payload, 'domain.mode'));
        $this->assertSame('i4i-gym', data_get($payload, 'domain.subdomain'));
        $this->assertSame('', data_get($payload, 'domain.customDomain'));
        $this->assertStringContainsString('i4i-gym.', (string) data_get($payload, 'domain.activeLoginUrl'));
    }

    /**
     * @return array<string, mixed>
     */
    private function adminGymEditPayload(string $html): array
    {
        preg_match(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gym-edit-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
            $matches,
        );
        $this->assertNotEmpty($matches[1] ?? '', 'The admin gym edit payload script was not found.');

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }
}
