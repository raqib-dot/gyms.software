<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Security tab's emergency actions, applied on a gym server. Before this
 * endpoint they only ever touched the admin node.
 */
class InternalSecurityEmergencySyncTest extends TestCase
{
    use RefreshDatabase;

    private function send(array $payload)
    {
        return $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/security/emergency', array_merge([
                'issued_at' => now()->toIso8601String(),
            ], $payload));
    }

    #[Test]
    public function revoke_sessions_ends_every_session_and_remembered_sign_in_on_a_gym_server(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('session.driver', 'database');

        $member = User::factory()->member()->create(['remember_token' => 'remembered-device']);

        DB::table('sessions')->insert([
            'id' => 'member-session',
            'user_id' => $member->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => time(),
        ]);

        $this->send(['action' => 'revoke_sessions'])
            ->assertOk()
            ->assertJson(['success' => true, 'action' => 'revoke_sessions']);

        $this->assertDatabaseMissing('sessions', ['id' => 'member-session']);
        $this->assertNull($member->fresh()->remember_token);
    }

    #[Test]
    public function force_password_reset_and_clear_remembered_apply_on_a_gym_server(): void
    {
        config()->set('cluster.node_role', 'client');

        $staff = User::factory()->frontDesk()->create([
            'must_change_password' => false,
            'remember_token' => 'remembered-device',
        ]);

        $this->send(['action' => 'clear_remembered_logins'])->assertOk();
        $this->assertNull($staff->fresh()->remember_token);

        $this->send(['action' => 'force_password_reset'])->assertOk();
        $this->assertTrue((bool) $staff->fresh()->must_change_password);
    }

    #[Test]
    public function login_settings_apply_and_an_older_retry_does_not_undo_newer_ones(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->send([
            'action' => 'login_settings',
            'issued_at' => now()->toIso8601String(),
            'login_throttle_enabled' => true,
            'login_max_attempts' => 7,
            'login_lockout_minutes' => 15,
        ])->assertOk()->assertJson(['applied' => true]);

        $this->assertSame(7, (int) Setting::get('security.login.max_attempts'));
        $this->assertSame(15, (int) Setting::get('security.login.lockout_minutes'));

        $this->send([
            'action' => 'login_settings',
            'issued_at' => now()->subHour()->toIso8601String(),
            'login_throttle_enabled' => true,
            'login_max_attempts' => 4,
            'login_lockout_minutes' => 2,
        ])->assertOk()->assertJson(['applied' => false]);

        $this->assertSame(7, (int) Setting::get('security.login.max_attempts'));
    }

    #[Test]
    public function lockdown_and_read_only_apply_on_a_gym_server(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->send(['action' => 'lockdown', 'enabled' => true])
            ->assertOk()
            ->assertJson(['action' => 'lockdown', 'applied' => true]);
        $this->assertTrue(filter_var(Setting::get('security.emergency.lockdown'), FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var(Setting::get('security.emergency.read_only', false), FILTER_VALIDATE_BOOLEAN));

        $this->send(['action' => 'read_only', 'enabled' => true])
            ->assertOk()
            ->assertJson(['action' => 'read_only', 'applied' => true]);
        $this->assertTrue(filter_var(Setting::get('security.emergency.read_only'), FILTER_VALIDATE_BOOLEAN));

        $this->send(['action' => 'lockdown', 'enabled' => false])->assertOk();
        $this->send(['action' => 'read_only', 'enabled' => false])->assertOk();
        $this->assertFalse(filter_var(Setting::get('security.emergency.lockdown'), FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var(Setting::get('security.emergency.read_only'), FILTER_VALIDATE_BOOLEAN));

        // Which way to switch it has to be said.
        $this->send(['action' => 'lockdown'])->assertStatus(422);
    }

    #[Test]
    public function a_delayed_lockdown_retry_does_not_lock_a_gym_server_again(): void
    {
        config()->set('cluster.node_role', 'client');

        // The "on" could not be delivered and is still waiting to be retried
        // when the admin switches the lockdown off again.
        $this->send(['action' => 'lockdown', 'enabled' => false, 'issued_at' => now()->toIso8601String()])
            ->assertOk()
            ->assertJson(['applied' => true]);

        $this->send(['action' => 'lockdown', 'enabled' => true, 'issued_at' => now()->subHour()->toIso8601String()])
            ->assertOk()
            ->assertJson(['applied' => false]);
        $this->assertFalse(filter_var(Setting::get('security.emergency.lockdown'), FILTER_VALIDATE_BOOLEAN));

        // Read-only keeps its own clock: the lockdown change above is newer
        // than this one, and must not stop it.
        $this->send(['action' => 'read_only', 'enabled' => true, 'issued_at' => now()->subMinutes(30)->toIso8601String()])
            ->assertOk()
            ->assertJson(['applied' => true]);
        $this->assertTrue(filter_var(Setting::get('security.emergency.read_only'), FILTER_VALIDATE_BOOLEAN));
    }

    #[Test]
    public function the_admin_node_refuses_the_endpoint(): void
    {
        config()->set('cluster.node_role', 'admin');

        $staff = User::factory()->frontDesk()->create(['must_change_password' => false]);

        $this->send(['action' => 'force_password_reset'])->assertStatus(400);
        $this->assertFalse((bool) $staff->fresh()->must_change_password);
    }
}
