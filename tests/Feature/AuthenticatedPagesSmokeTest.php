<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteRegistry;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every page a signed-in person can open without an id in the URL is opened
 * once, for each kind of person, and must not blow up. The list comes from the
 * router, so a page added later is covered without anyone remembering to add
 * it here. Redirects, 403s and 404s are fine: they are the page saying no,
 * not the page falling over.
 */
class AuthenticatedPagesSmokeTest extends TestCase
{
    use RefreshDatabase;

    private const SKIP_NAMES = [
        'logout',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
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
    public function every_gym_owner_page_opens_without_a_server_error(): void
    {
        [$gym, $owner] = $this->gymWithOwner();

        $this->assertNoServerErrors(
            $owner,
            $this->routesWhere(fn (array $middleware): bool => in_array('staff.portal', $middleware, true)),
            'https://gyms.software',
        );
    }

    #[Test]
    public function every_software_admin_page_opens_without_a_server_error(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
        ]);

        $this->assertNoServerErrors(
            $admin,
            $this->routesWhere(fn (array $middleware): bool => in_array('can:access-admin-panel', $middleware, true)),
            'https://gyms.software',
        );
    }

    #[Test]
    public function every_member_portal_page_opens_without_a_server_error(): void
    {
        [$gym, $owner] = $this->gymWithOwner();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $this->assertNoServerErrors(
            $member,
            $this->routesWhere(fn (array $middleware): bool => in_array('member.portal', $middleware, true)),
            'https://'.$gym->subdomain.'.gyms.software',
        );
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithOwner(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'smoke-'.Str::lower((string) Str::uuid()),
            'name' => 'Smoke Package',
            'description' => 'Every feature on, so every page is reachable.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_pos_enabled' => true,
                'reports_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'reach_enabled' => true,
                'website_enabled' => true,
                'epos_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'subdomain' => 'smokegym',
            'custom_domain' => null,
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    /**
     * @param  callable(array<int, string>): bool  $middlewareMatches
     * @return array<int, Route>
     */
    private function routesWhere(callable $middlewareMatches): array
    {
        $routes = [];

        foreach (RouteRegistry::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            if (str_contains($route->uri(), '{')) {
                continue;
            }

            if (in_array((string) $route->getName(), self::SKIP_NAMES, true)) {
                continue;
            }

            if (! $middlewareMatches($route->gatherMiddleware())) {
                continue;
            }

            $routes[] = $route;
        }

        $this->assertNotEmpty($routes, 'The router gave no pages to open; the middleware filter is wrong.');

        return $routes;
    }

    /**
     * @param  array<int, Route>  $routes
     */
    private function assertNoServerErrors(User $user, array $routes, string $origin): void
    {
        $broken = [];
        $opened = 0;

        foreach ($routes as $route) {
            $url = $origin.'/'.ltrim($route->uri(), '/');
            $response = $this->actingAs($user)->get($url);
            $opened++;

            if ($response->getStatusCode() < 500) {
                continue;
            }

            $exception = $response->exception;
            $broken[] = sprintf(
                '%s [%s] -> %d %s',
                $route->uri(),
                (string) $route->getName(),
                $response->getStatusCode(),
                $exception ? get_class($exception).': '.Str::limit($exception->getMessage(), 200) : '',
            );
        }

        $this->assertSame([], $broken, "These pages fell over for {$user->role}:\n".implode("\n", $broken));
        $this->assertGreaterThan(0, $opened);
    }
}
