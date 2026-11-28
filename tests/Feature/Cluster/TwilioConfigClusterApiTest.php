<?php

namespace Tests\Feature\Cluster;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TwilioConfigClusterApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_node_serves_twilio_config_from_database_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.twilio.account_sid', 'ACadmin');
        Setting::set('services.twilio.auth_token', 'twilio-admin-token', 'encrypted');
        Setting::set('services.twilio.webhook_base_url', 'https://admin.example.test');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/twilio');

        $response->assertOk()->assertJson([
            'success' => true,
            'twilio' => [
                'account_sid' => 'ACadmin',
                'auth_token' => 'twilio-admin-token',
                'webhook_base_url' => 'https://admin.example.test',
            ],
        ]);
    }

    public function test_admin_node_twilio_config_endpoint_falls_back_to_runtime_config_when_database_rows_are_missing(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.twilio.account_sid', 'ACenv');
        config()->set('services.twilio.auth_token', 'env-token');
        config()->set('services.twilio.webhook_base_url', 'https://env.example.test');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/twilio');

        $response->assertOk()->assertJson([
            'success' => true,
            'twilio' => [
                'account_sid' => 'ACenv',
                'auth_token' => 'env-token',
                'webhook_base_url' => 'https://env.example.test',
            ],
        ]);
    }

    public function test_client_node_cannot_request_admin_twilio_config(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/twilio')
            ->assertStatus(403);
    }
}
