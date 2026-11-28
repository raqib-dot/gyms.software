<?php

namespace Tests\Feature\Admin;

use App\Models\LoginIpWhitelist;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoginSecurityClusterSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSecuritySettingsTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    /**
     * Auth surface routes (login, admin/login) are master-host gated; give the
     * test request a resolvable admin node so they exist.
     */
    private function bootMasterHostContext(): void
    {
        $node = \App\Models\ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Test Admin Node',
            'url' => (string) config('app.url'),
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.admin_node_uuid', (string) $node->uuid);
        config()->set('cluster.node_role', 'admin');
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'two_factor_enforce' => false,
            'recovery_codes_enabled' => true,
            'webauthn_enabled' => true,
            'single_session' => false,
            'idle_timeout_minutes' => 120,
            'login_throttle_enabled' => true,
            'login_max_attempts' => 5,
            'login_lockout_minutes' => 1,
            'password_min_length' => 12,
            'password_require_uppercase' => true,
            'password_require_lowercase' => true,
            'password_require_numbers' => true,
            'password_require_symbols' => false,
            'password_uncompromised' => false,
            'password_force_reset_first_login' => false,
            'api_rate_limit_enabled' => true,
            'api_rate_limit_per_minute' => 120,
            'audit_retention_days' => 365,
            'alerts_email' => 'security@example.test',
            'alerts_notify_suspicious_login' => false,
            'alerts_notify_role_changes' => false,
            'alerts_webhook_url' => '',
            'ip_allowlist' => '',
        ], $overrides);
    }

    #[Test]
    public function security_tab_renders_with_payload(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'security']));

        $response->assertOk();
        $response->assertSee('"activeTab":"security"', false);
        $response->assertSee('two_factor_enforce', false);
        $response->assertSee('lockdownPhrase', false);
        $response->assertSee('compliance', false);
    }

    #[Test]
    public function security_settings_can_be_saved_and_are_persisted(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'password_min_length' => 14,
            'login_max_attempts' => 7,
            'ip_allowlist' => "203.0.113.10\n198.51.100.0/24",
        ]));

        $response->assertOk();
        $this->assertSame(14, (int) Setting::get('security.password.min_length'));
        $this->assertSame(7, (int) Setting::get('security.login.max_attempts'));
        $this->assertTrue(LoginIpWhitelist::query()->where('cidr', '203.0.113.10')->where('is_active', true)->exists());
        $this->assertTrue(LoginIpWhitelist::query()->where('cidr', '198.51.100.0/24')->where('is_active', true)->exists());
    }

    #[Test]
    public function invalid_ip_allowlist_line_is_rejected(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'ip_allowlist' => "203.0.113.10\nnot-an-ip",
        ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['ip_allowlist']);
    }

    #[Test]
    public function non_software_admin_cannot_use_security_endpoints(): void
    {
        $user = User::factory()->gymOwner()->create();
        $this->actingAs($user);

        $this->putJson(route('admin.settings.security.update'), $this->validPayload())->assertForbidden();
        $this->postJson(route('admin.settings.security.scan'))->assertForbidden();
        $this->postJson(route('admin.settings.security.revoke-sessions'))->assertForbidden();
    }

    #[Test]
    public function security_scan_returns_real_checks_and_stores_result(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.security.scan'));

        $response->assertOk();
        $response->assertJsonStructure(['health' => ['score', 'level', 'checks', 'ranAt']]);
        $this->assertIsArray(Setting::get('security.scan.result'));

        $checkKeys = array_column($response->json('health.checks'), 'key');
        $this->assertContains('2fa_coverage', $checkKeys);
        $this->assertContains('throttle', $checkKeys);
    }

    #[Test]
    public function lockdown_requires_the_exact_phrase(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.security.lockdown'), [
            'enabled' => true,
            'confirm_phrase' => 'WRONG',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.security.lockdown'), [
            'enabled' => true,
            'confirm_phrase' => 'LOCKDOWN',
            'reason' => 'test drill',
        ])->assertOk();

        $this->assertTrue((bool) Setting::get('security.emergency.lockdown'));

        // Disabling requires no phrase.
        $this->postJson(route('admin.settings.security.lockdown'), ['enabled' => false])->assertOk();
        $this->assertFalse((bool) Setting::get('security.emergency.lockdown'));
    }

    #[Test]
    public function lockdown_blocks_non_admin_traffic_but_keeps_login_reachable(): void
    {
        $this->bootMasterHostContext();
        Setting::set('security.emergency.lockdown', true, 'boolean');

        $this->get('/admin/login')->assertOk();

        $owner = User::factory()->gymOwner()->create();
        $this->actingAs($owner);
        $this->get('/dashboard')->assertStatus(503);

        Setting::set('security.emergency.lockdown', false, 'boolean');
    }

    #[Test]
    public function read_only_mode_blocks_writes_for_non_admins_only(): void
    {
        Setting::set('security.emergency.read_only', true, 'boolean');

        $owner = User::factory()->gymOwner()->create();
        $response = $this->actingAs($owner)
            ->postJson('/gym/classes', ['name' => 'Blocked']);

        $response->assertStatus(503);

        Setting::set('security.emergency.read_only', false, 'boolean');
    }

    #[Test]
    public function read_only_mode_still_lets_gym_users_and_members_sign_in(): void
    {
        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
        $this->bootMasterHostContext();
        config()->set('cluster.node_role', 'client');

        $gym = \App\Models\Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
        ]);

        Setting::set('security.emergency.read_only', true, 'boolean');

        $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/gym/dashboard');
        $this->assertAuthenticatedAs($owner, 'web');

        $this->post('http://flexfitness.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'member-password',
        ])->assertRedirect('/member/dashboard');
        $this->assertAuthenticatedAs($member, 'member');

        Setting::set('security.emergency.read_only', false, 'boolean');
    }

    #[Test]
    public function revoke_sessions_keeps_the_current_session(): void
    {
        // The test environment uses the array session driver; the endpoint
        // only operates on the database driver.
        config()->set('session.driver', 'database');

        $admin = $this->softwareAdmin();
        $this->actingAs($admin);

        // Prime the current session by making a request first.
        $this->get(route('admin.settings.index'));

        DB::table('sessions')->insert([
            'id' => 'other-session-id',
            'user_id' => null,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => time(),
        ]);

        $response = $this->postJson(route('admin.settings.security.revoke-sessions'));

        $response->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'other-session-id']);
    }

    #[Test]
    public function clear_remembered_logins_clears_remember_tokens(): void
    {
        $this->actingAs($this->softwareAdmin());

        $user = User::factory()->gymOwner()->create(['remember_token' => 'remember-me-token']);

        $this->postJson(route('admin.settings.security.clear-remembered-logins'))->assertOk();

        $this->assertNull($user->fresh()->remember_token);
    }

    #[Test]
    public function force_password_reset_flags_every_user(): void
    {
        $admin = $this->softwareAdmin();
        $this->actingAs($admin);

        $user = User::factory()->gymOwner()->create(['must_change_password' => false]);

        $this->postJson(route('admin.settings.security.force-password-reset'))->assertOk();

        $this->assertTrue((bool) $user->fresh()->must_change_password);
        $this->assertTrue((bool) $admin->fresh()->must_change_password);
    }

    #[Test]
    public function webhook_secret_rotation_returns_secret_once_and_stores_it_encrypted(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.security.webhook-secret.rotate'));

        $response->assertOk();
        $secret = (string) $response->json('secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertSame($secret, (string) Setting::get('security.alerts.webhook_secret'));

        // Stored encrypted, not plaintext, in the settings table.
        $raw = DB::table('settings')->where('key', 'security.alerts.webhook_secret')->value('value');
        $this->assertNotSame($secret, $raw);
    }

    #[Test]
    public function compliance_defaults_to_not_assessed_and_records_admin_assessments(): void
    {
        $this->actingAs($this->softwareAdmin());

        $page = $this->get(route('admin.settings.index', ['tab' => 'security']));
        $page->assertSee('not_assessed', false);
        $page->assertDontSee('"status":"compliant"', false);

        $response = $this->putJson(route('admin.settings.security.compliance'), [
            'framework' => 'gdpr',
            'status' => 'in_progress',
            'note' => 'DPA review underway',
        ]);

        $response->assertOk();
        $items = collect($response->json('compliance.items'));
        $this->assertSame('in_progress', $items->firstWhere('key', 'gdpr')['status']);
        $this->assertSame('not_assessed', $items->firstWhere('key', 'soc2')['status']);
    }

    #[Test]
    public function login_throttle_settings_change_the_real_limit(): void
    {
        $this->bootMasterHostContext();
        Setting::set('security.login.throttle_enabled', true, 'boolean');
        Setting::set('security.login.max_attempts', 3, 'integer');

        $user = User::factory()->gymOwner()->create();

        for ($i = 0; $i < 3; $i++) {
            $this->post('/gym/login', ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $response = $this->post('/gym/login', ['email' => $user->email, 'password' => 'wrong-password']);
        $response->assertSessionHasErrors('email');

        $error = (string) session('errors')->first('email');
        $this->assertStringContainsString('Too many', $error);
    }

    #[Test]
    public function password_policy_settings_apply_to_password_defaults(): void
    {
        Setting::set('security.password.min_length', 16, 'integer');

        $rule = \Illuminate\Validation\Rules\Password::defaults();
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['password' => 'short1A!'],
            ['password' => [$rule]]
        );

        $this->assertTrue($validator->fails());

        $validator = \Illuminate\Support\Facades\Validator::make(
            ['password' => 'this-is-a-long-enough-password'],
            ['password' => [\Illuminate\Validation\Rules\Password::defaults()]]
        );

        $this->assertTrue($validator->passes());
    }

    #[Test]
    public function audit_export_streams_csv_for_admins_only(): void
    {
        $this->actingAs($this->softwareAdmin());
        $this->get(route('admin.settings.security.audit-export'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $owner = User::factory()->gymOwner()->create();
        $this->actingAs($owner);
        $this->get(route('admin.settings.security.audit-export'))->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function syncResult(int $attempted = 2, array $failedNodes = [], array $queuedNodes = []): array
    {
        return [
            'attempted' => $attempted,
            'successful' => $attempted - count($failedNodes),
            'failed' => count($failedNodes),
            'failed_nodes' => $failedNodes,
            'queued' => count($queuedNodes),
            'queued_nodes' => $queuedNodes,
            'message' => null,
        ];
    }

    #[Test]
    public function revoke_sessions_also_clears_remembered_sign_ins_and_reaches_the_gym_servers(): void
    {
        config()->set('session.driver', 'database');

        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncSecurityAction')
                ->once()
                ->with('revoke_sessions', [])
                ->andReturn($this->syncResult(2, ['Europe-1'], ['Europe-1']));
        });

        $this->actingAs($this->softwareAdmin());
        $this->get(route('admin.settings.index'));

        // A remembered device would sign straight back in without this.
        $remembered = User::factory()->gymOwner()->create(['remember_token' => 'remembered-device']);

        $response = $this->postJson(route('admin.settings.security.revoke-sessions'));

        $response->assertOk();
        $this->assertNull($remembered->fresh()->remember_token);
        $this->assertStringContainsString('Retrying: Europe-1.', (string) $response->json('message'));
    }

    #[Test]
    public function clear_remembered_and_force_reset_reach_the_gym_servers(): void
    {
        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncSecurityAction')->once()->with('clear_remembered_logins', [])->andReturn($this->syncResult());
            $mock->shouldReceive('syncSecurityAction')->once()->with('force_password_reset', [])->andReturn($this->syncResult());
        });

        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.security.clear-remembered-logins'))
            ->assertOk()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Also done on all 2 gym server(s).'));
        $this->postJson(route('admin.settings.security.force-password-reset'))->assertOk();
    }

    #[Test]
    public function lockdown_and_read_only_reach_the_gym_servers(): void
    {
        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncSecurityAction')->once()->with('lockdown', ['enabled' => true])
                ->andReturn($this->syncResult(2, ['Europe-1'], ['Europe-1']));
            $mock->shouldReceive('syncSecurityAction')->once()->with('lockdown', ['enabled' => false])->andReturn($this->syncResult());
            $mock->shouldReceive('syncSecurityAction')->once()->with('read_only', ['enabled' => true])->andReturn($this->syncResult());
            $mock->shouldReceive('syncSecurityAction')->once()->with('read_only', ['enabled' => false])->andReturn($this->syncResult());
        });

        $this->actingAs($this->softwareAdmin());

        // A gym server that has not taken the lockdown yet is named.
        $response = $this->postJson(route('admin.settings.security.lockdown'), [
            'enabled' => true,
            'confirm_phrase' => 'LOCKDOWN',
        ])->assertOk();
        $this->assertStringContainsString(
            'Not yet done on 1 of 2 gym server(s). Retrying: Europe-1.',
            (string) $response->json('message')
        );

        $this->postJson(route('admin.settings.security.lockdown'), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Also done on all 2 gym server(s).'));

        $this->postJson(route('admin.settings.security.read-only'), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Also done on all 2 gym server(s).'));
        $this->postJson(route('admin.settings.security.read-only'), ['enabled' => false])->assertOk();
    }

    #[Test]
    public function a_refused_lockdown_phrase_sends_nothing_to_the_gym_servers(): void
    {
        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldNotReceive('syncSecurityAction');
        });

        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.security.lockdown'), [
            'enabled' => true,
            'confirm_phrase' => 'WRONG',
        ])->assertStatus(422);
    }

    #[Test]
    public function changed_login_lockout_settings_are_sent_to_the_gym_servers(): void
    {
        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncSecurityAction')
                ->once()
                ->with('login_settings', [
                    'login_throttle_enabled' => true,
                    'login_max_attempts' => 7,
                    'login_lockout_minutes' => 15,
                ])
                ->andReturn($this->syncResult());
        });

        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'login_max_attempts' => 7,
            'login_lockout_minutes' => 15,
        ]))->assertOk();

        // Saving again with nothing changed sends nothing more (once() above).
        $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'login_max_attempts' => 7,
            'login_lockout_minutes' => 15,
        ]))->assertOk();
    }

    #[Test]
    public function an_allowlist_address_removed_earlier_can_be_added_back(): void
    {
        LoginIpWhitelist::query()->create([
            'cidr' => '203.0.113.10',
            'label' => 'Office',
            'is_active' => false,
            'expires_at' => now()->subDay(),
        ]);

        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncWhitelistUpsert')
                ->once()
                ->withArgs(fn (LoginIpWhitelist $row) => $row->cidr === '203.0.113.10')
                ->andReturn($this->syncResult());
            $mock->shouldReceive('syncWhitelistRemoval')
                ->once()
                ->with('203.0.113.10')
                ->andReturn($this->syncResult());
        });

        $this->actingAs($this->softwareAdmin());

        // This used to hit the unique cidr index and answer with a 500.
        $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'ip_allowlist' => '203.0.113.10',
        ]))->assertOk();

        $row = LoginIpWhitelist::query()->where('cidr', '203.0.113.10')->sole();
        $this->assertTrue((bool) $row->is_active);
        $this->assertNull($row->expires_at);
        $this->assertSame('Office', $row->label);

        // Removing it here reaches the gym servers too.
        $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'ip_allowlist' => '',
        ]))->assertOk();

        $this->assertFalse((bool) $row->fresh()->is_active);
    }

    #[Test]
    public function saving_keeps_the_expiry_of_a_temporary_allowlist_entry(): void
    {
        $expiresAt = now()->addHours(3)->startOfSecond();
        LoginIpWhitelist::query()->create([
            'cidr' => '198.51.100.7',
            'label' => 'Temporary',
            'is_active' => true,
            'expires_at' => $expiresAt,
        ]);

        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldNotReceive('syncWhitelistUpsert');
            $mock->shouldNotReceive('syncWhitelistRemoval');
        });

        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.security.update'), $this->validPayload([
            'ip_allowlist' => '198.51.100.7',
        ]))->assertOk();

        $row = LoginIpWhitelist::query()->where('cidr', '198.51.100.7')->sole();
        $this->assertTrue($row->expires_at->equalTo($expiresAt));
    }
}
