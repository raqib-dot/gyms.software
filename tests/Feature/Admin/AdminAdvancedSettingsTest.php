<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\AdminAdvancedSettingsController;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoginSecurityClusterSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminAdvancedSettingsTest extends TestCase
{
    use RefreshDatabase;

    private ?string $envBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Runtime saves write APP_DEBUG / LOG_LEVEL into the real .env
        // file. Snapshot it so tests can never change the developer's
        // environment.
        $envPath = base_path('.env');
        $this->envBackup = is_file($envPath) ? (string) file_get_contents($envPath) : null;
    }

    protected function tearDown(): void
    {
        if ($this->envBackup !== null) {
            file_put_contents(base_path('.env'), $this->envBackup);
        }

        parent::tearDown();
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function advanced_payload_is_included_on_the_advanced_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'advanced']));

        $response->assertOk();
        $response->assertSee('"activeTab":"advanced"', false);
        $response->assertSee('advancedTab', false);
        $response->assertSee('confirmPhrases', false);
        $response->assertSee('RESET ADVANCED SETTINGS', false);
    }

    #[Test]
    public function non_admins_cannot_use_the_advanced_endpoints(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson(route('admin.settings.advanced.state'))->assertForbidden();
        $this->putJson(route('admin.settings.advanced.runtime'))->assertForbidden();
        $this->putJson(route('admin.settings.advanced.jobs'))->assertForbidden();
        $this->postJson(route('admin.settings.advanced.danger.reset'))->assertForbidden();
        $this->getJson(route('admin.settings.advanced.snapshot'))->assertForbidden();
        $this->getJson(route('admin.settings.advanced.settings-export'))->assertForbidden();
    }

    #[Test]
    public function state_returns_flags_health_and_managed_notes(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.advanced.state'));

        $response->assertOk();
        $flags = $response->json('advancedTab.flags');
        $this->assertIsArray($flags);
        $this->assertCount(count(AdminAdvancedSettingsController::FEATURE_FLAGS), $flags);
        $this->assertIsInt($response->json('advancedTab.health.score'));
        $this->assertNotEmpty($response->json('advancedTab.health.checks'));
        $this->assertNotEmpty($response->json('advancedTab.managed.horizon'));
        $this->assertSame('local', array_key_first($response->json('advancedTab.resources')));
    }

    #[Test]
    public function runtime_settings_save_persists_and_audits(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.advanced.runtime'), [
            'debug_mode' => false,
            'read_only' => true,
            'log_level' => 'warning',
        ]);

        $response->assertOk();
        $this->assertFalse(filter_var(Setting::get('debug_mode'), FILTER_VALIDATE_BOOLEAN));
        $this->assertTrue(filter_var(Setting::get('security.emergency.read_only'), FILTER_VALIDATE_BOOLEAN));
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_runtime_updated')->exists()
        );
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.read_only_enabled')->exists()
        );
        $this->assertTrue($response->json('advancedTab.runtime.readOnly'));
    }

    #[Test]
    public function a_changed_read_only_switch_is_sent_to_the_gym_servers(): void
    {
        $this->mock(LoginSecurityClusterSyncService::class, function ($mock): void {
            $mock->shouldReceive('syncSecurityAction')
                ->once()
                ->with('read_only', ['enabled' => true])
                ->andReturn([
                    'attempted' => 2,
                    'successful' => 2,
                    'failed' => 0,
                    'failed_nodes' => [],
                    'queued' => 0,
                    'queued_nodes' => [],
                    'message' => null,
                ]);
        });

        $this->actingAs($this->softwareAdmin());

        $payload = ['debug_mode' => false, 'read_only' => true, 'log_level' => 'warning'];

        $response = $this->putJson(route('admin.settings.advanced.runtime'), $payload)->assertOk();
        $this->assertStringContainsString(
            'Read-only mode is on. Also done on all 2 gym server(s).',
            (string) $response->json('message')
        );

        // Saving again with read-only unchanged sends nothing more (once() above).
        $response = $this->putJson(route('admin.settings.advanced.runtime'), $payload)->assertOk();
        $this->assertStringNotContainsString('gym server', (string) $response->json('message'));
    }

    #[Test]
    public function runtime_settings_reject_unknown_log_levels(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.advanced.runtime'), [
            'debug_mode' => false,
            'read_only' => false,
            'log_level' => 'verbose',
        ])->assertStatus(422);
    }

    #[Test]
    public function feature_flags_toggle_their_backing_setting_and_audit(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(
            route('admin.settings.advanced.flags.toggle', 'ip_country_localization'),
            ['enabled' => false]
        );

        $response->assertOk();
        $this->assertFalse(filter_var(Setting::get('localization.ip_country.enabled'), FILTER_VALIDATE_BOOLEAN));

        $flag = collect($response->json('advancedTab.flags'))->firstWhere('key', 'ip_country_localization');
        $this->assertFalse($flag['enabled']);
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_flag_updated')->exists()
        );
    }

    #[Test]
    public function inverted_flags_store_the_inverse_value(): void
    {
        $this->actingAs($this->softwareAdmin());

        // Disabling "Background Queue Processing" pauses the queue.
        $this->postJson(
            route('admin.settings.advanced.flags.toggle', 'queue_processing'),
            ['enabled' => false]
        )->assertOk();

        $this->assertTrue(filter_var(Setting::get('maintenance.queue.paused'), FILTER_VALIDATE_BOOLEAN));
    }

    #[Test]
    public function managed_flags_cannot_be_toggled_here(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(
            route('admin.settings.advanced.flags.toggle', 'turnstile_bot_protection'),
            ['enabled' => true]
        )->assertStatus(422);

        $this->postJson(
            route('admin.settings.advanced.flags.toggle', 'nope'),
            ['enabled' => true]
        )->assertNotFound();
    }

    #[Test]
    public function job_settings_save_validates_and_persists(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.advanced.jobs'), [
            'job_timeout' => 5,
            'retry_attempts' => 3,
            'backoff_strategy' => 'exponential',
            'auto_restart' => true,
        ])->assertStatus(422);

        $response = $this->putJson(route('admin.settings.advanced.jobs'), [
            'job_timeout' => 120,
            'retry_attempts' => 3,
            'backoff_strategy' => 'exponential',
            'auto_restart' => false,
        ]);

        $response->assertOk();
        $this->assertSame(120, (int) Setting::get('advanced.queue.job_timeout'));
        $this->assertSame('exponential', (string) Setting::get('advanced.queue.backoff_strategy'));
        $this->assertFalse(filter_var(Setting::get('advanced.queue.auto_restart'), FILTER_VALIDATE_BOOLEAN));
        $this->assertSame(120, $response->json('advancedTab.jobs.settings.job_timeout'));
    }

    #[Test]
    public function backup_settings_save_validates_the_time_format(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.advanced.backups'), [
            'daily_enabled' => true,
            'time' => '26:99',
            'retention_days' => 30,
            'encrypt' => true,
        ])->assertStatus(422);

        $response = $this->putJson(route('admin.settings.advanced.backups'), [
            'daily_enabled' => true,
            'time' => '03:30',
            'retention_days' => 45,
            'encrypt' => true,
        ]);

        $response->assertOk();
        $this->assertSame('03:30', (string) Setting::get('advanced.backup.time'));
        $this->assertSame(45, (int) Setting::get('advanced.backup.retention_days'));
    }

    #[Test]
    public function backup_delete_rejects_arbitrary_paths(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.backups.delete'), [
            'file' => '../../.env',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.advanced.backups.delete'), [
            'file' => 'cluster-registry-20990101-000000.json',
        ])->assertNotFound();
    }

    #[Test]
    public function running_a_backup_creates_a_listed_backup_file(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.advanced.backups.run'));

        $response->assertOk();
        $backups = $this->getJson(route('admin.settings.advanced.backups.list'))->json('backups');
        $this->assertNotEmpty($backups);
        $this->assertTrue((bool) $backups[0]['encrypted']);
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_backup_created')->exists()
        );

        // Clean up the file the test created.
        $this->postJson(route('admin.settings.advanced.backups.delete'), [
            'file' => $backups[0]['file'],
        ])->assertOk();
    }

    #[Test]
    public function developer_modes_map_to_real_rate_limits(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.advanced.developer'), [
            'rate_limiter_enabled' => true,
            'rate_limiter_mode' => 'strict',
            'rate_limit_per_minute' => null,
        ])->assertOk();

        $this->assertSame(60, (int) Setting::get('security.api.rate_limit_per_minute'));

        $this->putJson(route('admin.settings.advanced.developer'), [
            'rate_limiter_enabled' => true,
            'rate_limiter_mode' => 'custom',
            'rate_limit_per_minute' => null,
        ])->assertStatus(422);

        $this->putJson(route('admin.settings.advanced.developer'), [
            'rate_limiter_enabled' => true,
            'rate_limiter_mode' => 'custom',
            'rate_limit_per_minute' => 250,
        ])->assertOk();

        $this->assertSame(250, (int) Setting::get('security.api.rate_limit_per_minute'));
    }

    #[Test]
    public function governance_retention_enforces_the_platform_minimum(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.advanced.governance'), [
            'audit_retention_days' => 5,
        ])->assertStatus(422);

        $this->putJson(route('admin.settings.advanced.governance'), [
            'audit_retention_days' => 365,
        ])->assertOk();

        $this->assertSame(365, (int) Setting::get('security.audit.retention_days'));
    }

    #[Test]
    public function settings_export_contains_only_allowlisted_non_secret_keys(): void
    {
        Setting::set('services.stripe.secret', 'sk_live_super-secret-value', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.advanced.settings-export'));

        $response->assertOk();
        $response->assertDontSee('sk_live_super-secret-value', false);
        $this->assertSame(1, $response->json('schema_version'));

        $keys = array_keys($response->json('settings'));
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, AdminAdvancedSettingsController::EXPORTABLE_SETTINGS);
        }
    }

    #[Test]
    public function settings_import_previews_a_dry_run(): void
    {
        $this->actingAs($this->softwareAdmin());

        $document = json_encode([
            'schema_version' => 1,
            'settings' => [
                'advanced.queue.job_timeout' => ['value' => 300, 'type' => 'integer'],
                'advanced.queue.retry_attempts' => ['value' => 99, 'type' => 'integer'],
                'services.stripe.secret' => ['value' => 'evil', 'type' => 'string'],
            ],
        ]);

        $response = $this->postJson(route('admin.settings.advanced.import.preview'), [
            'document' => $document,
        ]);

        $response->assertOk();
        $this->assertCount(1, $response->json('preview.added'));
        $this->assertCount(1, $response->json('preview.invalid'));
        $this->assertSame(['services.stripe.secret'], $response->json('preview.unknown'));

        // Nothing was written by the preview.
        $this->assertFalse(Setting::query()->where('key', 'advanced.queue.job_timeout')->exists());
    }

    #[Test]
    public function settings_import_rejects_invalid_documents_and_applies_valid_ones(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.import.apply'), [
            'document' => 'not-json',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.advanced.import.apply'), [
            'document' => json_encode(['schema_version' => 99, 'settings' => []]),
        ])->assertStatus(422);

        $invalid = json_encode([
            'schema_version' => 1,
            'settings' => ['advanced.queue.job_timeout' => ['value' => 5, 'type' => 'integer']],
        ]);
        $this->postJson(route('admin.settings.advanced.import.apply'), [
            'document' => $invalid,
        ])->assertStatus(422);

        $valid = json_encode([
            'schema_version' => 1,
            'settings' => ['advanced.queue.job_timeout' => ['value' => 300, 'type' => 'integer']],
        ]);
        $this->postJson(route('admin.settings.advanced.import.apply'), [
            'document' => $valid,
        ])->assertOk();

        $this->assertSame(300, (int) Setting::get('advanced.queue.job_timeout'));
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_settings_imported')->exists()
        );
    }

    #[Test]
    public function diagnostics_run_returns_individual_checks(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.advanced.diagnostics'));

        $response->assertOk();
        $checks = collect($response->json('checks'));
        $this->assertTrue($checks->contains(fn (array $check): bool => $check['key'] === 'database'));
        $this->assertTrue($checks->contains(fn (array $check): bool => $check['key'] === 'scheduler'));
        $this->assertTrue($checks->contains(fn (array $check): bool => $check['key'] === 'backups'));
    }

    #[Test]
    public function system_snapshot_contains_no_secret_material(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.advanced.snapshot'));

        $response->assertOk();
        $body = $response->getContent();
        $this->assertStringNotContainsString((string) config('app.key'), $body);
        $this->assertStringNotContainsString('DB_PASSWORD', $body);
        $dbPassword = (string) config('database.connections.mysql.password');
        if ($dbPassword !== '') {
            $this->assertStringNotContainsString($dbPassword, $body);
        }
        $this->assertNotEmpty($response->json('environment.phpVersion'));
        $this->assertArrayHasKey('failed', $response->json('queue'));
    }

    #[Test]
    public function environment_report_exposes_only_approved_metadata(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.advanced.environment-report'));

        $response->assertOk();
        $report = $response->json('report');
        $this->assertArrayHasKey('laravelVersion', $report);
        $this->assertArrayNotHasKey('env', $report);
        $this->assertStringNotContainsString((string) config('app.key'), $response->getContent());
    }

    #[Test]
    public function danger_reset_requires_the_typed_phrase(): void
    {
        Setting::set('advanced.queue.job_timeout', 300, 'integer');
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.danger.reset'), [
            'confirm_phrase' => 'RESET',
        ])->assertStatus(422);

        $this->assertTrue(Setting::query()->where('key', 'advanced.queue.job_timeout')->exists());

        $this->postJson(route('admin.settings.advanced.danger.reset'), [
            'confirm_phrase' => 'RESET ADVANCED SETTINGS',
        ])->assertOk();

        $this->assertFalse(Setting::query()->where('key', 'advanced.queue.job_timeout')->exists());
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_settings_reset')->exists()
        );
    }

    #[Test]
    public function danger_disable_flags_keeps_core_and_managed_flags(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.danger.disable-flags'), [
            'confirm_phrase' => 'nope',
        ])->assertStatus(422);

        $response = $this->postJson(route('admin.settings.advanced.danger.disable-flags'), [
            'confirm_phrase' => 'DISABLE ALL FEATURE FLAGS',
        ]);

        $response->assertOk();
        $this->assertFalse(filter_var(Setting::get('localization.ip_country.enabled'), FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var(Setting::get('localization.accept_language.enabled'), FILTER_VALIDATE_BOOLEAN));

        // The core queue-processing flag is untouched, so the queue is not paused.
        $this->assertFalse(Setting::query()->where('key', 'maintenance.queue.paused')->exists());

        $flags = collect($response->json('advancedTab.flags'));
        $this->assertTrue($flags->firstWhere('key', 'queue_processing')['enabled']);
    }

    #[Test]
    public function danger_purge_failed_jobs_requires_phrase_and_deletes_rows(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ProcessBilling', 'attempts' => 1]),
            'exception' => 'RuntimeException: boom',
            'failed_at' => now(),
        ]);
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.danger.purge-failed'), [
            'confirm_phrase' => 'PURGE',
        ])->assertStatus(422);
        $this->assertSame(1, (int) DB::table('failed_jobs')->count());

        $this->postJson(route('admin.settings.advanced.danger.purge-failed'), [
            'confirm_phrase' => 'PURGE FAILED JOBS',
        ])->assertOk();

        $this->assertSame(0, (int) DB::table('failed_jobs')->count());
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_failed_jobs_purged')->exists()
        );
    }

    #[Test]
    public function failed_jobs_listing_redacts_payload_contents(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'database',
            'queue' => 'gym-emails',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\SendEmail',
                'attempts' => 2,
                'data' => ['command' => 'serialized-with-member-email@example.com'],
            ]),
            'exception' => "RuntimeException: SMTP down\nstack trace line",
            'failed_at' => now(),
        ]);
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.advanced.failed-jobs'));

        $response->assertOk();
        $this->assertSame('App\\Jobs\\SendEmail', $response->json('jobs.0.name'));
        $response->assertDontSee('serialized-with-member-email@example.com', false);
        $this->assertStringNotContainsString('stack trace line', (string) $response->json('jobs.0.error'));
    }

    #[Test]
    public function safe_mode_requires_the_typed_phrase_to_enable_but_not_to_exit(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.danger.safe-mode'), [
            'enabled' => true,
            'confirm_phrase' => 'SAFE MODE',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.advanced.danger.safe-mode'), [
            'enabled' => true,
            'reason' => 'Billing incident drill',
            'confirm_phrase' => 'ENABLE SAFE MODE',
        ])->assertOk();

        $this->assertTrue(filter_var(Setting::get('advanced.safe_mode.enabled'), FILTER_VALIDATE_BOOLEAN));
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_safe_mode_enabled')->exists()
        );

        $exit = $this->postJson(route('admin.settings.advanced.danger.safe-mode'), [
            'enabled' => false,
        ]);

        $exit->assertOk();
        $this->assertFalse(filter_var(Setting::get('advanced.safe_mode.enabled'), FILTER_VALIDATE_BOOLEAN));
        $this->assertNotNull($exit->json('exitChecks'));
    }

    #[Test]
    public function cache_clear_accepts_only_allowlisted_scopes(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.advanced.cache.clear'), [
            'scopes' => ['sessions'],
        ])->assertStatus(422);

        $response = $this->postJson(route('admin.settings.advanced.cache.clear'), [
            'scopes' => ['application', 'views'],
        ]);

        $response->assertOk();
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_cache_cleared')->exists()
        );
    }

    #[Test]
    public function workers_restart_signals_the_queue(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.advanced.workers.restart'));

        $response->assertOk();
        $this->assertTrue(
            AuditLog::withoutGymScope()->where('event', 'system.advanced_workers_restarted')->exists()
        );
    }
}
