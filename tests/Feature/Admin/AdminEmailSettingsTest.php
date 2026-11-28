<?php

namespace Tests\Feature\Admin;

use App\Mail\GymOwnerWelcomeMail;
use App\Mail\ReachCampaignMail;
use App\Models\EmailLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\EmailNotificationSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminEmailSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function email_payload_is_included_on_the_email_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'email']));

        $response->assertOk();
        $response->assertSee('"activeTab":"email"', false);
        $response->assertSee('emailTab', false);
        $response->assertSee('platform_mailer', false);
        $response->assertSee('deliveryRate', false);
    }

    #[Test]
    public function email_payload_never_contains_the_smtp_password(): void
    {
        Setting::set('mail.mailers.mailcow.password', 'super-secret-password-value', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'email']));

        $response->assertOk();
        $response->assertDontSee('super-secret-password-value', false);
        $response->assertSee('password_set', false);
    }

    #[Test]
    public function non_admins_cannot_save_email_settings(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->putJson(route('admin.settings.email.update'), ['section' => 'provider'])
            ->assertForbidden();
    }

    #[Test]
    public function provider_section_saves_mailer_and_addresses(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.email.update'), [
            'section' => 'provider',
            'platform_mailer' => 'log',
            'from_name' => 'Gyms Software',
            'from_email' => 'no-reply@example.test',
            'reply_to_email' => 'support@example.test',
            'return_path_enabled' => true,
            'return_path_email' => 'bounces@example.test',
        ]);

        $response->assertOk();
        $this->assertSame('log', (string) Setting::get('mail.platform_mailer'));
        $this->assertSame('no-reply@example.test', (string) Setting::get('mail_from_address'));
        $this->assertSame('support@example.test', (string) Setting::get('mail.reply_to.address'));
        $this->assertSame('bounces@example.test', (string) Setting::get('mail.return_path.address'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_settings_updated']);
    }

    #[Test]
    public function return_path_email_is_required_when_return_path_is_enabled(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.email.update'), [
            'section' => 'provider',
            'platform_mailer' => 'log',
            'return_path_enabled' => true,
            'return_path_email' => '',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['return_path_email']);
    }

    #[Test]
    public function smtp_section_saves_connection_settings_and_keeps_masked_password(): void
    {
        Setting::set('mail.mailers.mailcow.password', 'existing-password', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.email.update'), [
            'section' => 'smtp',
            'host' => 'smtp.example.test',
            'port' => 465,
            'encryption' => 'smtps',
            'username' => 'mailer@example.test',
            'password' => '********',
            'timeout' => 30,
            'ehlo_domain' => 'example.test',
        ]);

        $response->assertOk();
        $this->assertSame('smtp.example.test', (string) Setting::get('mail.mailers.mailcow.host'));
        $this->assertSame(465, (int) Setting::get('mail.mailers.mailcow.port'));
        $this->assertSame('smtps', (string) Setting::get('mail.mailers.mailcow.scheme'));
        // The masked placeholder must keep the stored password, not overwrite it.
        $this->assertSame('existing-password', (string) Setting::get('mail.mailers.mailcow.password'));
    }

    #[Test]
    public function notifications_section_saves_category_switches(): void
    {
        $this->actingAs($this->softwareAdmin());

        $payload = ['section' => 'notifications'];
        foreach (array_keys(EmailNotificationSettingsService::CATEGORIES) as $category) {
            $payload[$category] = true;
        }
        $payload['marketing_emails'] = false;
        $payload['class_reminders'] = false;

        $response = $this->putJson(route('admin.settings.email.update'), $payload);

        $response->assertOk();
        $service = app(EmailNotificationSettingsService::class);
        $this->assertTrue($service->enabled('new_user_registration'));
        $this->assertFalse($service->enabled('marketing_emails'));
        $this->assertFalse($service->enabled('class_reminders'));
    }

    #[Test]
    public function disabled_notification_category_blocks_that_category_of_email(): void
    {
        config(['mail.default' => 'array', 'cluster.node_role' => 'admin']);
        app(EmailNotificationSettingsService::class)->setEnabled('marketing_emails', false);

        Mail::to('member@example.test')->send(new ReachCampaignMail('Hello', '<p>Hi</p>'));

        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
    }

    #[Test]
    public function enabled_notification_category_sends_normally(): void
    {
        config(['mail.default' => 'array', 'cluster.node_role' => 'admin']);
        app(EmailNotificationSettingsService::class)->setEnabled('marketing_emails', true);

        Mail::to('member@example.test')->send(new ReachCampaignMail('Hello', '<p>Hi</p>'));

        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
    }

    #[Test]
    public function disabling_the_email_service_blocks_every_send(): void
    {
        config(['mail.default' => 'array', 'cluster.node_role' => 'admin']);
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.email.outbound'), [
            'disabled' => true,
            'confirm_text' => 'DISABLE',
        ])->assertOk();

        $gym = \App\Models\Gym::factory()->create();
        $owner = User::factory()->create(['gym_id' => $gym->id]);
        Mail::to('owner@example.test')->send(new GymOwnerWelcomeMail($gym, $owner));

        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_service_disabled']);
    }

    #[Test]
    public function disabling_the_email_service_requires_typed_confirmation(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.email.outbound'), [
            'disabled' => true,
            'confirm_text' => 'nope',
        ])->assertStatus(422);
    }

    #[Test]
    public function clearing_email_logs_deletes_all_rows(): void
    {
        EmailLog::logPending('transactional', 'a@example.test', 'Subject A');
        EmailLog::logPending('transactional', 'b@example.test', 'Subject B');
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.email.logs.clear'), [
            'confirm_text' => 'CLEAR',
        ]);

        $response->assertOk();
        $this->assertSame(0, EmailLog::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_logs_cleared']);
    }

    #[Test]
    public function resetting_email_settings_removes_stored_overrides(): void
    {
        Setting::set('mail.platform_mailer', 'log');
        Setting::set('mail_from_address', 'custom@example.test');
        Setting::set('mail.notifications.marketing_emails', true, 'boolean');
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.email.reset'), [
            'confirm_text' => 'RESET',
        ]);

        $response->assertOk();
        $this->assertDatabaseMissing('settings', ['key' => 'mail.platform_mailer']);
        $this->assertDatabaseMissing('settings', ['key' => 'mail_from_address']);
        $this->assertDatabaseMissing('settings', ['key' => 'mail.notifications.marketing_emails']);
    }

    #[Test]
    public function template_detail_returns_real_template_metadata(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.email.template', ['key' => 'gym_owner_welcome']));

        $response->assertOk();
        $response->assertJsonPath('template.name', 'Gym Owner Welcome');
        $this->assertNotEmpty($response->json('template.source'));
        $this->assertStringContainsString('resources/views/emails', (string) $response->json('template.file'));
    }

    #[Test]
    public function template_detail_rejects_unknown_keys(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->getJson(route('admin.settings.email.template', ['key' => '../../etc/passwd']))
            ->assertNotFound();
    }

    #[Test]
    public function smtp_test_reports_non_smtp_mailers_honestly(): void
    {
        Setting::set('mail.platform_mailer', 'log');
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.email.test-smtp'));

        $response->assertStatus(422);
        $this->assertFalse((bool) $response->json('ok'));
        $this->assertStringContainsString('does not use SMTP', (string) $response->json('message'));
    }
}
