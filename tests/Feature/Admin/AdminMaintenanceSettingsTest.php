<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\MaintenanceModeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminMaintenanceSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep maintenance-mode env writes away from the real .env file.
        $this->app->singleton(MaintenanceModeService::class, function () {
            $envPath = storage_path('framework/testing/maintenance-env-'.getmypid());
            @mkdir(dirname($envPath), 0775, true);
            file_put_contents($envPath, "MAINTENANCE_MODE=false\n");

            return new class($envPath) extends MaintenanceModeService
            {
                public function __construct(private readonly string $testEnvPath)
                {
                }

                protected function envFilePath(): string
                {
                    return $this->testEnvPath;
                }
            };
        });
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function maintenance_tab_payload_is_included_on_the_maintenance_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'maintenance']));

        $response->assertOk();
        $response->assertSee('"activeTab":"maintenance"', false);
        $response->assertSee('maintenanceTab', false);
        $response->assertSee('retry_after_seconds', false);
        $response->assertSee('schedule_enabled', false);
        $response->assertSee('checklist', false);
    }

    #[Test]
    public function controls_section_saves_and_records_an_event(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'controls',
            'retry_after_seconds' => 600,
            'allow_ips' => true,
        ]);

        $response->assertOk();
        $this->assertSame(600, (int) Setting::get('maintenance.retry_after_seconds'));
        $this->assertTrue((bool) Setting::get('maintenance.access.allow_ips'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.maintenance_settings_updated']);
    }

    #[Test]
    public function schedule_section_rejects_a_window_that_ends_before_it_starts(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'schedule',
            'schedule_enabled' => true,
            'schedule_start_date' => '2030-01-02',
            'schedule_start_time' => '04:00',
            'schedule_end_date' => '2030-01-02',
            'schedule_end_time' => '02:00',
            'schedule_timezone' => 'UTC',
            'schedule_recurrence' => 'one_time',
            'schedule_auto_disable' => true,
            'schedule_note' => '',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['schedule_end_time']);
    }

    #[Test]
    public function schedule_section_saves_a_valid_window(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'schedule',
            'schedule_enabled' => true,
            'schedule_start_date' => '2030-01-02',
            'schedule_start_time' => '02:00',
            'schedule_end_date' => '2030-01-02',
            'schedule_end_time' => '04:00',
            'schedule_timezone' => 'Europe/London',
            'schedule_recurrence' => 'weekly',
            'schedule_auto_disable' => true,
            'schedule_note' => 'Database optimisations',
        ]);

        $response->assertOk();
        $this->assertTrue((bool) Setting::get('maintenance.schedule.enabled'));
        $this->assertSame('2030-01-02', (string) Setting::get('maintenance.schedule.start_date'));
        $this->assertSame('weekly', (string) Setting::get('maintenance.schedule.recurrence'));

        $window = app(MaintenanceModeService::class)->scheduleWindow();
        $this->assertNotNull($window);
        $this->assertSame('Europe/London', $window['timezone']);
        $response->assertJsonPath('maintenanceTab.overview.schedule.recurrence', 'weekly');
    }

    #[Test]
    public function access_section_rejects_invalid_ip_lines(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'access',
            'allowed_ips' => "203.0.113.10\nnot-an-ip",
            'require_confirm_phrase' => true,
            'auto_logout_users' => false,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['allowed_ips']);
    }

    #[Test]
    public function preflight_returns_scored_checks_and_stores_the_result(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.system.maintenance.preflight'));

        $response->assertOk();
        $response->assertJsonStructure([
            'health' => ['score', 'level', 'passed', 'failed', 'recommendations', 'checks', 'ranAt'],
            'maintenanceTab' => ['settings', 'overview', 'checklist', 'events'],
        ]);
        $this->assertIsArray(Setting::get('maintenance.preflight.result'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.maintenance_preflight_completed']);
    }

    #[Test]
    public function bypass_token_can_be_rotated_and_revoked(): void
    {
        $this->actingAs($this->softwareAdmin());

        $rotate = $this->postJson(route('admin.settings.system.maintenance.bypass-token.rotate'));
        $rotate->assertOk();
        $token = $rotate->json('token');
        $this->assertStringStartsWith('mnt_', (string) $token);
        $this->assertTrue(app(MaintenanceModeService::class)->bypassTokenValid($token));

        $revoke = $this->postJson(route('admin.settings.system.maintenance.bypass-token.revoke'));
        $revoke->assertOk();
        $this->assertFalse(app(MaintenanceModeService::class)->bypassTokenValid($token));
    }

    #[Test]
    public function queue_pause_endpoint_flips_the_pause_flag(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.system.maintenance.queue-pause'), ['paused' => true])->assertOk();
        $this->assertTrue((bool) Setting::get('maintenance.queue.paused'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.maintenance_queue_paused']);

        $this->postJson(route('admin.settings.system.maintenance.queue-pause'), ['paused' => false])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.maintenance_queue_resumed']);
    }

    #[Test]
    public function force_enter_requires_the_confirmation_phrase_when_enabled(): void
    {
        $this->actingAs($this->softwareAdmin());
        Setting::set('maintenance.safety.require_confirm_phrase', true, 'boolean');

        $this->postJson(route('admin.settings.system.maintenance.force'), ['confirm_phrase' => 'nope'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_phrase']);

        $this->assertFalse((bool) config('app.soft_maintenance_mode'));

        $this->postJson(route('admin.settings.system.maintenance.force'), ['confirm_phrase' => 'MAINTENANCE'])
            ->assertOk();

        $this->assertTrue((bool) config('app.soft_maintenance_mode'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.maintenance_enabled']);

        config()->set('app.soft_maintenance_mode', false);
    }

    #[Test]
    public function test_notice_is_sent_to_the_current_admin(): void
    {
        Mail::fake();
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.system.maintenance.test-notice'))
            ->assertOk()
            ->assertJsonFragment(['message' => 'Test notice sent to '.auth()->user()->email.'.']);
    }

    #[Test]
    public function preview_renders_the_maintenance_page_with_saved_copy(): void
    {
        $this->actingAs($this->softwareAdmin());
        Setting::set('maintenance.page.title', 'Back at dawn');

        $response = $this->get(route('admin.settings.system.maintenance.preview'));

        $response->assertOk();
        $response->assertSee('Back at dawn');
    }

    #[Test]
    public function non_software_admin_cannot_use_maintenance_endpoints(): void
    {
        $this->actingAs(User::factory()->gymOwner()->create());

        $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'controls',
            'retry_after_seconds' => 600,
            'allow_ips' => false,
        ])->assertForbidden();

        $this->postJson(route('admin.settings.system.maintenance.preflight'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Middleware behaviour during maintenance
    // ------------------------------------------------------------------

    #[Test]
    public function bypass_token_lets_a_guest_through_during_maintenance(): void
    {
        Setting::set('maintenance.bypass.token', 'mnt_test_token_1234567890', 'encrypted');
        config()->set('app.soft_maintenance_mode', true);

        $this->get('/pricing')->assertStatus(503);
        $this->get('/pricing?maintenance_token=wrong')->assertStatus(503);

        $allowed = $this->get('/pricing?maintenance_token=mnt_test_token_1234567890');
        $this->assertNotEquals(503, $allowed->getStatusCode());
    }

    #[Test]
    public function bypass_cookie_lets_a_guest_through_on_later_requests(): void
    {
        Setting::set('maintenance.bypass.token', 'mnt_test_token_1234567890', 'encrypted');
        config()->set('app.soft_maintenance_mode', true);

        $cookieValue = app(MaintenanceModeService::class)->bypassCookieValue();

        $allowed = $this->withCookie('maintenance_bypass', $cookieValue)->get('/pricing');
        $this->assertNotEquals(503, $allowed->getStatusCode());
    }

    #[Test]
    public function allowed_ips_let_a_guest_through_when_enabled(): void
    {
        Setting::set('maintenance.access.allow_ips', true, 'boolean');
        Setting::set('maintenance.access.allowed_ips', ['127.0.0.1'], 'json');
        config()->set('app.soft_maintenance_mode', true);

        $allowed = $this->get('/pricing');
        $this->assertNotEquals(503, $allowed->getStatusCode());

        Setting::set('maintenance.access.allow_ips', false, 'boolean');
        $this->get('/pricing')->assertStatus(503);
    }

    #[Test]
    public function retry_after_header_uses_the_configured_seconds(): void
    {
        Setting::set('maintenance.retry_after_seconds', 900, 'integer');
        config()->set('app.soft_maintenance_mode', true);

        $response = $this->get('/pricing');

        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '900');
    }
}
