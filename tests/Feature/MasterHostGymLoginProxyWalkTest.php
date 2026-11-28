<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A sign-in at the main site's gym login that fails locally is checked
 * against the gym servers. That walk asked every server twice, waited on dead
 * ones, and had no limit on how long it could run.
 */
class MasterHostGymLoginProxyWalkTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $askedHosts = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'cluster.auth_strategy' => 'local',
            'cluster.admin_hosts_tenants' => false,
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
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
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_wrong_password_asks_each_gym_server_once(): void
    {
        // With cluster SSO switched on the same miss used to walk the
        // servers a second time, and every 401 was sent again as a retry.
        config()->set('cluster.auth_strategy', 'legacy_sso');

        $this->clientNode('node-a');
        $this->clientNode('node-b');
        $this->fakeNodes();

        $this->signIn('nobody@example.test')->assertSessionHasErrors('email');

        $this->assertSame(['node-a.gyms.software', 'node-b.gyms.software'], $this->askedHosts);
    }

    #[Test]
    public function the_server_holding_the_gym_with_that_email_is_asked_first(): void
    {
        $this->clientNode('node-a');
        $this->clientNode('node-b');
        $home = $this->clientNode('node-c');

        $gym = Gym::factory()->create([
            'email' => 'owner@flexfitness.test',
            'server_node_id' => $home->id,
        ]);

        $this->fakeNodes(matchingHost: 'node-c.gyms.software', gym: $gym);

        $this->signIn('Owner@FlexFitness.test')->assertRedirect(route('gym.login.host', absolute: false));

        $this->assertSame(['node-c.gyms.software'], $this->askedHosts);
    }

    #[Test]
    public function a_server_marked_unreachable_is_asked_after_the_ones_that_are_up(): void
    {
        $this->clientNode('node-a', 'unreachable');
        $this->clientNode('node-b');
        $this->clientNode('node-c', 'draining');
        $this->fakeNodes();

        $this->signIn('nobody@example.test')->assertSessionHasErrors('email');

        $this->assertSame(
            ['node-b.gyms.software', 'node-c.gyms.software', 'node-a.gyms.software'],
            $this->askedHosts
        );
    }

    #[Test]
    public function the_walk_stops_once_it_has_used_up_its_time(): void
    {
        $this->clientNode('node-a');
        $this->clientNode('node-b');
        $this->clientNode('node-c');

        // Each server takes half a minute to say no.
        $this->fakeNodes(secondsPerAnswer: 30);

        $this->signIn('nobody@example.test')->assertSessionHasErrors('email');

        $this->assertSame(['node-a.gyms.software'], $this->askedHosts);
    }

    private function clientNode(string $name, string $health = 'healthy'): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($name.'-token'),
            'api_token_encrypted' => encrypt($name.'-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => $health,
        ]);
    }

    private function fakeNodes(?string $matchingHost = null, ?Gym $gym = null, int $secondsPerAnswer = 0): void
    {
        Http::fake(function (ClientRequest $request) use ($matchingHost, $gym, $secondsPerAnswer) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);
            $this->askedHosts[] = $host;

            if ($secondsPerAnswer > 0) {
                Carbon::setTestNow(now()->addSeconds($secondsPerAnswer));
            }

            if ($host !== $matchingHost) {
                return Http::response(['success' => false, 'message' => 'Invalid credentials.'], 401);
            }

            return Http::response([
                'success' => true,
                'user' => [
                    'uuid' => (string) Str::uuid(),
                    'name' => 'Flex Fitness Owner',
                    'first_name' => 'Flex',
                    'last_name' => 'Owner',
                    'email' => 'owner@flexfitness.test',
                    'role' => 'gym_owner',
                    'gym_uuid' => $gym?->uuid,
                    'gym_name' => $gym?->name,
                    'host_url' => 'https://flexfitness.gyms.software',
                    'is_active' => true,
                    'two_factor_enabled' => false,
                ],
            ], 200);
        });
    }

    private function signIn(string $email)
    {
        return $this->from('https://gyms.software/gym/login')
            ->post('https://gyms.software/gym/login', [
                'email' => $email,
                'password' => 'password',
            ]);
    }
}
