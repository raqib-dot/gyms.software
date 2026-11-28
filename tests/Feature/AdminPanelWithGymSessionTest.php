<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * On the admin node one session holds the admin sign-in and any gym sign-in
 * made in the same browser (Magic SSO into a gym, or /gym/login). The gym
 * sign-in must not lock the software admin out of the admin panel.
 */
class AdminPanelWithGymSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'app.soft_maintenance_mode' => false,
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

    protected function tearDown(): void
    {
        Auth::forgetGuards();

        parent::tearDown();
    }

    /**
     * The session as the browser holds it: ids only, so each guard has to
     * look its user up during the request.
     *
     * @return array<string, int>
     */
    private function sessionFor(?User $admin, ?User $gymUser, string $gymGuard = 'web'): array
    {
        $session = [];
        if ($admin !== null) {
            $session[Auth::guard('admin')->getName()] = $admin->id;
        }
        if ($gymUser !== null) {
            $session[Auth::guard($gymGuard)->getName()] = $gymUser->id;
        }

        return $session;
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function adminPanelPaths(): array
    {
        return [
            'admin page' => ['/admin/gyms', 200],
            'super-admin alias' => ['/super-admin/gyms', 302],
            'super-admin api' => ['/api/super-admin/search?q=flex', 200],
            'admin api' => ['/api/admin/conversation-folders', 200],
        ];
    }

    #[DataProvider('adminPanelPaths')]
    public function test_software_admin_keeps_the_admin_panel_while_signed_in_to_a_gym(string $path, int $status): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subdomain' => 'flexfitness', 'is_active' => true]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->withSession($this->sessionFor($admin, $owner))
            ->get('https://gyms.software' . $path)
            ->assertStatus($status);

        $this->assertTrue($admin->is(Auth::user()));
        $this->assertFalse(app()->has('current_gym'), 'The admin panel must not be scoped to the gym sign-in.');
    }

    public function test_software_admin_keeps_the_admin_panel_while_signed_in_to_a_member_portal(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subdomain' => 'flexfitness', 'is_active' => true]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->withSession($this->sessionFor($admin, $member, 'member'))
            ->get('https://gyms.software/admin/gyms')
            ->assertOk();

        $this->assertTrue($admin->is(Auth::user()));
    }

    public function test_gym_owner_alone_is_still_refused_the_admin_panel(): void
    {
        $gym = Gym::factory()->create(['subdomain' => 'flexfitness', 'is_active' => true]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->withSession($this->sessionFor(null, $owner))
            ->get('https://gyms.software/admin/gyms')
            ->assertForbidden();
    }
}
