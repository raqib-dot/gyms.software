<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\ServerConnector;
use App\Support\DeactivatedAccount;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Deactivate Account" promises the person cannot log in until the account
 * is turned back on. Sign-in used to ignore is_active completely.
 */
class DeactivatedAccountSignInTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'client',
            'cluster.auth_strategy' => 'local',
            'app.soft_maintenance_mode' => false,
        ]);

        $this->adminNode = ServerNode::query()->create([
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

        config()->set('cluster.node_id', (string) $this->adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $this->adminNode->uuid);

        $this->gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
    }

    #[Test]
    public function a_deactivated_staff_member_cannot_sign_in_with_the_right_password(): void
    {
        $staff = User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'password' => bcrypt('desk-password'),
            'approved_at' => now(),
            'is_active' => false,
        ]);

        $response = $this->from('http://flexfitness.gyms.software/gym/login')
            ->post('http://flexfitness.gyms.software/gym/login', [
                'email' => $staff->email,
                'password' => 'desk-password',
                'remember' => '1',
            ]);

        $response->assertSessionHasErrors([
            'email' => 'This account has been deactivated. Please contact your gym.',
        ]);
        $this->assertGuest('web');
        $this->assertTrue(LoginAttempt::withoutGymScope()
            ->where('email', $staff->email)
            ->where('failure_reason', 'Account deactivated')
            ->exists());
    }

    #[Test]
    public function a_deactivated_member_cannot_sign_in_to_the_member_portal(): void
    {
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
            'is_active' => false,
        ]);

        $response = $this->from('http://flexfitness.gyms.software/member/login')
            ->post('http://flexfitness.gyms.software/member/login', [
                'email' => $member->email,
                'password' => 'member-password',
            ]);

        $response->assertSessionHasErrors([
            'email' => 'This account has been deactivated. Please contact your gym.',
        ]);
        $this->assertGuest('member');
    }

    #[Test]
    public function a_wrong_password_for_a_deactivated_account_gets_the_usual_answer(): void
    {
        $staff = User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'password' => bcrypt('desk-password'),
            'approved_at' => now(),
            'is_active' => false,
        ]);

        $response = $this->from('http://flexfitness.gyms.software/gym/login')
            ->post('http://flexfitness.gyms.software/gym/login', [
                'email' => $staff->email,
                'password' => 'not-the-password',
            ]);

        $response->assertSessionHasErrors(['email' => trans('auth.failed')]);
        $this->assertGuest('web');
    }

    #[Test]
    public function deactivating_an_account_ends_the_session_it_already_has(): void
    {
        $staff = User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'remember_token' => 'remembered-device-token',
        ]);

        $this->actingAs($staff, 'web');
        $staff->forceFill(['is_active' => false])->save();

        $response = $this->get('http://flexfitness.gyms.software/gym/dashboard');

        $response->assertRedirect();
        $this->assertStringContainsString('/login', (string) $response->headers->get('Location'));
        $this->assertGuest('web');
        // Signing out changed the token, so a remembered device cannot sign back in.
        $this->assertNotSame('remembered-device-token', $staff->fresh()->remember_token);
    }

    /**
     * An owner a software admin added by hand, or approved from the queue
     * before they paid, is approved but has not picked a package yet. Only an
     * owner who is still unapproved is let through while switched off.
     */
    #[Test]
    public function a_deactivated_owner_who_has_not_picked_a_package_cannot_sign_in(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'is_active' => false,
        ]);

        $response = $this->from('http://flexfitness.gyms.software/gym/login')
            ->post('http://flexfitness.gyms.software/gym/login', [
                'email' => $owner->email,
                'password' => 'owner-password',
            ]);

        $response->assertSessionHasErrors([
            'email' => 'This account has been deactivated. Please contact support.',
        ]);
        $this->assertGuest('web');
        $this->assertTrue(DeactivatedAccount::blocksSignIn($owner->fresh()));
    }

    #[Test]
    public function deactivating_an_owner_who_has_not_picked_a_package_ends_their_session(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'is_active' => true,
        ]);

        $this->actingAs($owner, 'web');
        $owner->forceFill(['is_active' => false])->save();

        $response = $this->get('http://flexfitness.gyms.software/gym/dashboard');

        $response->assertRedirect();
        $this->assertStringContainsString('/login', (string) $response->headers->get('Location'));
        $this->assertGuest('web');
    }

    #[Test]
    public function an_owner_still_signing_up_is_not_treated_as_deactivated(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'is_active' => false,
        ]);

        $this->assertFalse(DeactivatedAccount::blocksSignIn($owner->fresh()));

        $allowed = User::query()->whereKey($owner->id);
        DeactivatedAccount::constrainToSignInAllowed($allowed);
        $this->assertTrue($allowed->exists());
    }

    #[Test]
    public function a_deactivated_account_cannot_finish_a_two_factor_sign_in(): void
    {
        $staff = User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => false,
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
        ]);

        $response = $this->withSession([
            '2fa:user_id' => $staff->id,
            '2fa:login_surface' => 'gym',
            '2fa:auth_guard' => 'web',
        ])->post('http://flexfitness.gyms.software/two-factor-challenge', [
            'code' => '123456',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors([
            'email' => 'This account has been deactivated. Please contact your gym.',
        ]);
        $response->assertSessionMissing('2fa:user_id');
        $this->assertGuest('web');
    }

    #[Test]
    public function a_locked_out_platform_sign_in_stops_asking_the_gym_servers(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);
        Setting::set('security.login.throttle_enabled', true, 'boolean');
        Setting::set('security.login.max_attempts', 3, 'integer');

        ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        // The gym server says no to every guess, as it would to wrong passwords.
        $asked = 0;
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')
            ->andReturnUsing(function () use (&$asked): Response {
                $asked++;

                return new Response(new PsrResponse(401, [], json_encode([
                    'success' => false,
                    'message' => 'Invalid credentials.',
                ])));
            });
        $this->app->instance(ServerConnector::class, $connector);

        for ($i = 0; $i < 3; $i++) {
            $this->from('https://gyms.software/gym/login')->post('https://gyms.software/gym/login', [
                'email' => 'owner@remote-gym.test',
                'password' => 'guess-'.$i,
            ]);
        }

        $this->assertSame(3, $asked);

        $response = $this->from('https://gyms.software/gym/login')->post('https://gyms.software/gym/login', [
            'email' => 'owner@remote-gym.test',
            'password' => 'another-guess',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many', (string) session('errors')->first('email'));
        // While locked out, no guess reaches the gym servers.
        $this->assertSame(3, $asked);
    }

    /**
     * An owner whose password only their gym's server knows misses locally
     * every time. A sign-in the gym server accepts must not count as a wrong
     * guess, or a few good sign-ins lock them out of the platform page.
     */
    #[Test]
    public function signing_in_through_the_gym_server_does_not_lock_the_owner_out(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);
        Setting::set('security.login.throttle_enabled', true, 'boolean');
        Setting::set('security.login.max_attempts', 3, 'integer');
        Setting::set('security.login.lockout_minutes', 10, 'integer');

        ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        // The gym server knows the owner's real password and nothing else.
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')
            ->andReturnUsing(function ($node, string $path, array $payload): Response {
                if (($payload['password'] ?? null) !== 'right-password') {
                    return new Response(new PsrResponse(401, [], json_encode([
                        'success' => false,
                        'message' => 'Invalid credentials.',
                    ])));
                }

                return new Response(new PsrResponse(200, [], json_encode([
                    'success' => true,
                    'user' => [
                        'uuid' => (string) Str::uuid(),
                        'email' => 'owner@remote-gym.test',
                        'name' => 'Remote Owner',
                        'role' => 'gym_owner',
                        'gym_uuid' => $this->gym->uuid,
                        'gym_name' => 'Flex Fitness',
                        'host_url' => 'https://flexfitness.gyms.software',
                        'is_active' => true,
                    ],
                ])));
            });
        $this->app->instance(ServerConnector::class, $connector);

        $signIn = fn (string $password) => $this->from('https://gyms.software/gym/login')
            ->post('https://gyms.software/gym/login', [
                'email' => 'owner@remote-gym.test',
                'password' => $password,
            ]);

        // More good sign-ins than the lockout allows, and more than the ten
        // failed sign-ins that block an IP for everyone behind it.
        for ($i = 0; $i < 11; $i++) {
            $signIn('right-password')->assertRedirect(route('gym.login.host', absolute: false));
        }

        $this->assertSame(0, LoginAttempt::query()->withoutGymScope()
            ->where('email', 'owner@remote-gym.test')
            ->where('status', LoginAttempt::STATUS_FAILED)
            ->count());
        $this->assertSame(11, LoginAttempt::query()->withoutGymScope()
            ->where('email', 'owner@remote-gym.test')
            ->where('status', LoginAttempt::STATUS_SUCCESS)
            ->count());
        $this->assertFalse(LoginIpBlock::query()->where('is_active', true)->exists());

        // A good sign-in also wipes earlier wrong guesses, as a local one does.
        $signIn('wrong-1')->assertSessionHasErrors('email');
        $signIn('wrong-2')->assertSessionHasErrors('email');
        $signIn('right-password')->assertRedirect(route('gym.login.host', absolute: false));
        $signIn('wrong-3')->assertSessionHasErrors('email');
        $signIn('wrong-4')->assertSessionHasErrors('email');
        $signIn('right-password')->assertRedirect(route('gym.login.host', absolute: false));

        // Wrong guesses alone still lock the email and IP out.
        $signIn('wrong-5');
        $signIn('wrong-6');
        $signIn('wrong-7');
        $response = $signIn('right-password');
        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many', (string) session('errors')->first('email'));
    }

    /**
     * The older cross-server sign-in sends a gym server's success on through
     * a token. Its local miss becomes that success: one success row per
     * sign-in, no failed rows, and no lockout.
     */
    #[Test]
    public function the_older_cross_server_sign_in_records_each_gym_server_success_once(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);
        config()->set('cluster.auth_strategy', 'legacy_sso');
        Setting::set('security.login.throttle_enabled', true, 'boolean');
        Setting::set('security.login.max_attempts', 3, 'integer');
        Setting::set('security.login.lockout_minutes', 10, 'integer');

        ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $this->fakeGymServerKnowingOnly('right-password', 'gym_owner');

        for ($i = 0; $i < 4; $i++) {
            $response = $this->from('https://gyms.software/auth/cluster/login')
                ->post('https://gyms.software/auth/cluster/login', [
                    'email' => 'owner@remote-gym.test',
                    'password' => 'right-password',
                ]);

            $response->assertRedirect();
            $this->assertStringStartsWith(
                'https://europe-1.gyms.software/auth/cluster/callback?token=',
                (string) $response->headers->get('Location')
            );
        }

        $this->assertSame(0, LoginAttempt::query()->withoutGymScope()
            ->where('email', 'owner@remote-gym.test')
            ->where('status', LoginAttempt::STATUS_FAILED)
            ->count());
        // Four sign-ins, four rows: the local miss's row was turned into the
        // success, and no second success row was added next to it.
        $this->assertSame(4, LoginAttempt::query()->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_SUCCESS)
            ->count());
        $this->assertSame(4, LoginAttempt::query()->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_SUCCESS)
            ->where('email', 'owner@remote-gym.test')
            ->count());
    }

    /**
     * The gym server knew the password, but the platform page still turns
     * the person away (only gym owners sign in there). That sign-in is not
     * recorded as a success.
     */
    #[Test]
    public function a_platform_sign_in_the_page_refuses_is_not_recorded_as_a_success(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $this->fakeGymServerKnowingOnly('desk-password', 'front_desk');

        $this->from('https://gyms.software/gym/login')
            ->post('https://gyms.software/gym/login', [
                'email' => 'owner@remote-gym.test',
                'password' => 'desk-password',
            ])
            ->assertSessionHasErrors([
                'email' => 'This sign-in page is only for gym owners. Please use your gym URL to sign in.',
            ]);

        $this->assertSame(0, LoginAttempt::query()->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_SUCCESS)
            ->count());
        $this->assertSame(1, LoginAttempt::query()->withoutGymScope()
            ->where('email', 'owner@remote-gym.test')
            ->where('status', LoginAttempt::STATUS_FAILED)
            ->count());
    }

    private function fakeGymServerKnowingOnly(string $password, string $role): void
    {
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')
            ->andReturnUsing(function ($node, string $path, array $payload) use ($password, $role): Response {
                if (($payload['password'] ?? null) !== $password) {
                    return new Response(new PsrResponse(401, [], json_encode([
                        'success' => false,
                        'message' => 'Invalid credentials.',
                    ])));
                }

                return new Response(new PsrResponse(200, [], json_encode([
                    'success' => true,
                    'user' => [
                        'uuid' => (string) Str::uuid(),
                        'email' => 'owner@remote-gym.test',
                        'name' => 'Remote Person',
                        'role' => $role,
                        'gym_uuid' => $this->gym->uuid,
                        'gym_name' => 'Flex Fitness',
                        'host_url' => 'https://flexfitness.gyms.software',
                        'is_active' => true,
                    ],
                ])));
            });
        $this->app->instance(ServerConnector::class, $connector);
    }
}
