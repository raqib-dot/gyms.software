<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\User;
use App\Services\TwoFactorAuthenticationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The setup QR code carries the account's two-factor secret. It must be drawn
 * by our own server, never fetched from an outside QR service whose logs would
 * then hold the secret.
 */
class TwoFactorSetupQrCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    #[Test]
    public function the_setup_page_draws_the_qr_code_itself_and_sends_the_secret_nowhere(): void
    {
        $secret = app(TwoFactorAuthenticationService::class)->generateSecret();
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'two_factor_enabled' => true,
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => null,
        ]);

        $html = $this->actingAs($admin)
            ->get('https://gyms.software/two-factor')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('qrserver', $html);
        $this->assertStringNotContainsString('otpauth', $html);

        // The only image carrying the code is an inline one.
        $this->assertMatchesRegularExpression('#<img src="data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)"#', $html);
        preg_match('#<img src="data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)"#', $html, $match);
        $this->assertStringContainsString('<svg', (string) base64_decode($match[1], true));

        // Every other image on the page is ours or inline, never another host with the secret in it.
        preg_match_all('#<img[^>]+src="([^"]+)"#', $html, $images);
        foreach ($images[1] as $src) {
            $this->assertStringNotContainsString($secret, urldecode($src));
        }

        // The code to type in by hand is still shown.
        $this->assertStringContainsString($secret, $html);
    }
}
