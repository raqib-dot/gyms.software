<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymCustomDomainSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_removing_custom_domain_deletes_stale_cloudflare_hostname_when_hostname_id_is_missing(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => null,
            'cloudflare_hostname_id' => null,
            'custom_domain' => 'members.i4i-gym.example.test',
            'custom_domain_hostname_id' => null,
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames?*' => Http::response([
                'success' => true,
                'result' => [
                    [
                        'id' => 'cf-custom-host-001',
                        'hostname' => 'members.i4i-gym.example.test',
                    ],
                ],
                'result_info' => [
                    'total_count' => 1,
                ],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/cf-custom-host-001' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)->put(
            route('admin.gyms.update', $gym),
            $this->gymUpdatePayload($gym, [
                'custom_domain' => '',
            ])
        );

        $response->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $gym->refresh();

        $this->assertNull($gym->custom_domain);
        $this->assertNull($gym->custom_domain_hostname_id);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames')
                && $request['hostname'] === 'members.i4i-gym.example.test';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/cf-custom-host-001';
        });
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function gymUpdatePayload(Gym $gym, array $overrides = []): array
    {
        $payload = [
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
}
