<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A crafted sign-in post can send the email as a list instead of text. The
 * post is refused and the list is flashed back, so the sign-in page has to
 * open again rather than fail while refilling the email box.
 */
class AuthLoginArrayEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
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

    public function test_gym_website_sign_in_page_opens_after_the_email_was_posted_as_a_list(): void
    {
        $gym = Gym::factory()->create(['subdomain' => 'listemailgym']);

        $this->assertSignInPageSurvivesListEmail('https://'.$gym->subdomain.'.gyms.software/gym/login');
    }

    public function test_platform_gym_sign_in_page_opens_after_the_email_was_posted_as_a_list(): void
    {
        $this->assertSignInPageSurvivesListEmail('https://gyms.software/gym/login');
    }

    public function test_admin_sign_in_page_opens_after_the_email_was_posted_as_a_list(): void
    {
        $this->assertSignInPageSurvivesListEmail('https://gyms.software/admin/login');
    }

    private function assertSignInPageSurvivesListEmail(string $loginUrl): void
    {
        $this->get($loginUrl)->assertOk();

        $this->from($loginUrl)
            ->post($loginUrl, ['email' => ['someone@example.test'], 'password' => 'password'])
            ->assertRedirect($loginUrl)
            ->assertSessionHasErrors('email');

        $this->get($loginUrl)
            ->assertOk()
            ->assertSee('name="email"', false);
    }
}
