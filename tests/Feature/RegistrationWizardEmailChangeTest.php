<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An owner who mistypes their email at signup must be able to go back and
 * use the right one, including after reloading the page.
 */
class RegistrationWizardEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('app.soft_maintenance_mode', false);
        Mail::fake();
    }

    #[Test]
    public function a_code_can_be_sent_to_a_corrected_email_before_the_first_is_verified(): void
    {
        $this->postJson('/register/otp/send', [
            'email' => 'owner.typo@example.test',
            'transactional_consent' => true,
        ])->assertOk();

        $this->postJson('/register/otp/send', [
            'email' => 'owner.fixed@example.test',
            'transactional_consent' => true,
        ])->assertOk()->assertJson(['locked_email' => 'owner.fixed@example.test']);

        // The corrected address verifies; the mistyped one is no longer the session's email.
        $this->postJson('/register/otp/verify', [
            'email' => 'owner.fixed@example.test',
            'otp_code' => '123456',
        ])->assertOk();

        $this->assertSame('owner.fixed@example.test', session('registration_wizard.verified_email'));
    }

    #[Test]
    public function after_a_reload_the_code_step_can_resend_and_go_back_to_change_the_email(): void
    {
        $this->postJson('/register/otp/send', [
            'email' => 'owner.typo@example.test',
            'transactional_consent' => true,
            'marketing_consent' => true,
        ])->assertOk();

        $html = $this->get('/register')->assertOk()->getContent();

        // The consent already given stays ticked, so Resend does not fail on a hidden checkbox.
        $this->assertMatchesRegularExpression('/<input id="transactional-consent" type="checkbox"[^>]*\bchecked\b/', $html);
        $this->assertMatchesRegularExpression('/<input id="marketing-consent" type="checkbox"[^>]*\bchecked\b/', $html);

        // The code step offers a way back to the email step.
        $this->assertStringContainsString('id="change-email-btn"', $html);
    }

    #[Test]
    public function the_mistyped_email_cannot_be_verified_once_the_session_has_moved_on(): void
    {
        $this->postJson('/register/otp/send', [
            'email' => 'owner.typo@example.test',
            'transactional_consent' => true,
        ])->assertOk();

        $this->postJson('/register/otp/send', [
            'email' => 'owner.fixed@example.test',
            'transactional_consent' => true,
        ])->assertOk();

        $this->postJson('/register/otp/verify', [
            'email' => 'owner.typo@example.test',
            'otp_code' => '123456',
        ])->assertStatus(422);

        $this->assertNull(session('registration_wizard.verified_email'));
    }

    #[Test]
    public function the_mistyped_emails_code_does_not_work_from_another_browser_either(): void
    {
        $this->postJson('/register/otp/send', [
            'email' => 'owner.typo@example.test',
            'transactional_consent' => true,
        ])->assertOk();

        $this->postJson('/register/otp/send', [
            'email' => 'owner.fixed@example.test',
            'transactional_consent' => true,
        ])->assertOk();

        // A fresh browser has no lock of its own, so only the code's own state can refuse it.
        $this->flushSession();

        $this->postJson('/register/otp/verify', [
            'email' => 'owner.typo@example.test',
            'otp_code' => '123456',
        ])->assertStatus(422);

        $this->assertNull(session('registration_wizard.verified_email'));
    }

    #[Test]
    public function a_verified_email_cannot_be_claimed_by_another_browser_without_its_code(): void
    {
        $this->postJson('/register/otp/send', [
            'email' => 'owner.real@example.test',
            'transactional_consent' => true,
        ])->assertOk();

        $this->postJson('/register/otp/verify', [
            'email' => 'owner.real@example.test',
            'otp_code' => '123456',
        ])->assertOk();

        $this->flushSession();

        $this->postJson('/register/otp/verify', [
            'email' => 'owner.real@example.test',
            'otp_code' => '000000',
        ])->assertStatus(422);

        $this->assertNull(session('registration_wizard.verified_email'));

        // With the right code it still goes through, for the owner on a second device.
        $this->postJson('/register/otp/verify', [
            'email' => 'owner.real@example.test',
            'otp_code' => '123456',
        ])->assertOk();

        $this->assertSame('owner.real@example.test', session('registration_wizard.verified_email'));
    }
}
