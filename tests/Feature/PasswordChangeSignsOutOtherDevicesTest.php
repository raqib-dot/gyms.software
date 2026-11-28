<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\ClusterSessionLogoutService;
use App\Services\RemoteGymOwnerPasswordSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Changing a password or revoking sessions has to shut out a device that was
 * signed in with "remember me", not only delete session rows.
 */
class PasswordChangeSignsOutOtherDevicesTest extends TestCase
{
    use RefreshDatabase;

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

        $this->gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
    }

    private function staff(array $attributes = []): User
    {
        return User::factory()->gymManager()->create(array_merge([
            'gym_id' => $this->gym->id,
            'password' => Hash::make('old-password-123'),
            'approved_at' => now(),
            'is_active' => true,
            'remember_token' => 'intruder-remember-token',
        ], $attributes));
    }

    private function rememberCookieFor(User $user, string $token): array
    {
        $name = Auth::guard('web')->getRecallerName();

        return [$name => $user->id.'|'.$token.'|'.$user->getAuthPassword()];
    }

    #[Test]
    public function a_remember_me_cookie_signs_in_while_its_token_is_current(): void
    {
        // Control for the tests below: the cookie on its own does sign in.
        $staff = $this->staff();

        $this->withCookies($this->rememberCookieFor($staff, 'intruder-remember-token'))
            ->get('http://flexfitness.gyms.software/gym/dashboard');

        $this->assertAuthenticatedAs($staff, 'web');
    }

    #[Test]
    public function revoking_a_users_sessions_also_stops_their_remember_me_cookie(): void
    {
        $staff = $this->staff();

        app(ClusterSessionLogoutService::class)->revokeLocalSessionsByIdentity((string) $staff->uuid, null);

        $this->assertNotSame('intruder-remember-token', $staff->fresh()->remember_token);

        $response = $this->withCookies($this->rememberCookieFor($staff, 'intruder-remember-token'))
            ->get('http://flexfitness.gyms.software/gym/dashboard');

        $response->assertRedirect();
        $this->assertGuest('web');
    }

    #[Test]
    public function changing_your_password_signs_out_your_other_devices_and_keeps_this_one(): void
    {
        config()->set('session.driver', 'database');

        $staff = $this->staff();

        DB::table('sessions')->insert([
            'id' => 'intruder-session',
            'user_id' => $staff->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => time(),
        ]);

        $response = $this->actingAs($staff, 'web')
            ->from('http://flexfitness.gyms.software/profile')
            ->put('http://flexfitness.gyms.software/password', [
                'current_password' => 'old-password-123',
                'password' => 'New-password-4567',
                'password_confirmation' => 'New-password-4567',
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('status', 'password-updated');
        $this->assertDatabaseMissing('sessions', ['id' => 'intruder-session']);
        $this->assertNotSame('intruder-remember-token', $staff->fresh()->remember_token);
        $this->assertAuthenticatedAs($staff, 'web');

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->withCookies($this->rememberCookieFor($staff->fresh(), 'intruder-remember-token'))
            ->get('http://flexfitness.gyms.software/gym/dashboard');

        $this->assertGuest('web');
    }

    private function failPasswordSync(): void
    {
        $this->mock(RemoteGymOwnerPasswordSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncFromAdminNode')->once()->andReturn([
                'success' => false,
                'message' => 'Could not sync password to the hosting node.',
            ]);
        });
    }

    #[Test]
    public function a_forced_password_change_stays_forced_when_the_profile_change_is_rolled_back(): void
    {
        $staff = $this->staff(['must_change_password' => true]);
        $this->failPasswordSync();

        $response = $this->actingAs($staff, 'web')
            ->from('http://flexfitness.gyms.software/profile')
            ->put('http://flexfitness.gyms.software/profile/password', [
                'current_password' => 'old-password-123',
                'password' => 'New-password-4567',
                'password_confirmation' => 'New-password-4567',
            ]);

        $response->assertSessionHas('error');
        $staff->refresh();
        $this->assertTrue(Hash::check('old-password-123', $staff->password));
        $this->assertTrue((bool) $staff->must_change_password);
    }

    #[Test]
    public function a_forced_password_change_stays_forced_when_the_password_form_change_is_rolled_back(): void
    {
        $staff = $this->staff(['must_change_password' => true]);
        $this->failPasswordSync();

        $response = $this->actingAs($staff, 'web')
            ->from('http://flexfitness.gyms.software/profile')
            ->put('http://flexfitness.gyms.software/password', [
                'current_password' => 'old-password-123',
                'password' => 'New-password-4567',
                'password_confirmation' => 'New-password-4567',
            ]);

        $response->assertSessionHasErrorsIn('updatePassword', ['password']);
        $staff->refresh();
        $this->assertTrue(Hash::check('old-password-123', $staff->password));
        $this->assertTrue((bool) $staff->must_change_password);
    }

    #[Test]
    public function the_device_that_changed_the_password_stays_remembered(): void
    {
        $staff = $this->staff(['remember_token' => 'this-device-token']);
        $recaller = Auth::guard('web')->getRecallerName();

        $response = $this->actingAs($staff, 'web')
            ->withCookies($this->rememberCookieFor($staff, 'this-device-token'))
            ->from('http://flexfitness.gyms.software/profile')
            ->put('http://flexfitness.gyms.software/password', [
                'current_password' => 'old-password-123',
                'password' => 'New-password-4567',
                'password_confirmation' => 'New-password-4567',
            ]);

        $response->assertSessionHasNoErrors();
        $newToken = (string) $staff->fresh()->remember_token;
        $this->assertNotSame('this-device-token', $newToken);

        $cookie = $response->getCookie($recaller);
        $this->assertNotNull($cookie);
        $this->assertStringContainsString('|'.$newToken.'|', (string) $cookie->getValue());
    }
}
