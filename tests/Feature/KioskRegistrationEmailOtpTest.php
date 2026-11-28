<?php

namespace Tests\Feature;

use App\Mail\KioskMemberPinMail;
use App\Mail\KioskRegistrationEmailConfirmationMail;
use App\Mail\KioskRegistrationEmailVerificationMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskRegistrationEmailOtpTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function registration_requires_verified_email_otp_when_enabled(): void
    {
        Mail::fake();

        $fixture = $this->makeOtpRegistrationFixture();
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $payload = $fixture['payload'];

        $withoutOtp = $this->postJson(
            "/api/kiosk/{$token}/register/member",
            $payload,
            ['X-Kiosk-Secret' => $secret]
        );

        $withoutOtp->assertStatus(422);
        $withoutOtp->assertJson([
            'success' => false,
        ]);

        $sendLink = $this->postJson(
            "/api/kiosk/{$token}/register/member/email-verification",
            ['email' => $payload['email']],
            ['X-Kiosk-Secret' => $secret]
        );

        $sendLink->assertOk();
        $sendLink->assertJson([
            'success' => true,
            'otp_required' => true,
            'verified' => false,
        ]);

        $verificationUrl = $this->capturedVerificationUrl($payload['email']);
        $this->assertStringContainsString('signature=', $verificationUrl);

        $this->assertVerificationStatus($token, $secret, $payload['email'], verified: false);

        // A mail scanner fetching the link must not verify anything: opening it
        // only draws the button.
        $this->get($verificationUrl)->assertOk()->assertSee('This is my email');
        $this->assertVerificationStatus($token, $secret, $payload['email'], verified: false);

        // And registering is still refused until the member presses it.
        $this->postJson(
            "/api/kiosk/{$token}/register/member",
            $payload,
            ['X-Kiosk-Secret' => $secret]
        )->assertStatus(422);

        $this->post($verificationUrl)->assertOk()->assertSee('Email verified');
        $this->assertVerificationStatus($token, $secret, $payload['email'], verified: true);

        $registered = $this->postJson(
            "/api/kiosk/{$token}/register/member",
            $payload,
            ['X-Kiosk-Secret' => $secret]
        );

        $registered->assertCreated();
        $registered->assertJson([
            'success' => true,
            'pin_delivery' => [
                'method' => 'email',
                'status' => 'sent',
            ],
        ]);
        $registered->assertJsonMissingPath('pin');

        $member = User::query()->where('email', $payload['email'])->firstOrFail();
        $this->assertNotNull($member->email_verified_at);
        $this->assertNotNull($member->registration_email_otp_verified_at);

        Mail::assertSent(KioskMemberPinMail::class, function (KioskMemberPinMail $mail) use ($member): bool {
            return $mail->member->is($member)
                && $mail->hasTo($member->email)
                && $member->verifyPin($mail->pinCode)
                && $this->assertPinMailHasSignInQrAttachment($mail, $member);
        });
    }

    #[Test]
    public function registration_without_pre_verified_email_sends_confirmation_before_pin_email(): void
    {
        Mail::fake();

        $fixture = $this->makeOtpRegistrationFixture(requiresEmailOtp: false);
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $payload = $fixture['payload'];

        $registered = $this->postJson(
            "/api/kiosk/{$token}/register/member",
            $payload,
            ['X-Kiosk-Secret' => $secret]
        );

        $registered->assertCreated();
        $registered->assertJson([
            'success' => true,
            'pin_delivery' => [
                'method' => 'email_confirmation',
                'status' => 'confirmation_required',
            ],
        ]);
        $registered->assertJsonMissingPath('pin');

        $member = User::query()->where('email', $payload['email'])->firstOrFail();
        $this->assertNull($member->email_verified_at);
        $this->assertNull($member->registration_email_otp_verified_at);

        $confirmationUrl = null;
        Mail::assertSent(KioskRegistrationEmailConfirmationMail::class, function (KioskRegistrationEmailConfirmationMail $mail) use ($member, &$confirmationUrl): bool {
            $confirmationUrl = $mail->confirmationUrl;

            return $mail->member->is($member)
                && $mail->hasTo($member->email)
                && str_contains($mail->confirmationUrl, 'signature=');
        });
        Mail::assertNotSent(KioskMemberPinMail::class);

        $this->assertIsString($confirmationUrl);
        $this->assertNotSame('', $confirmationUrl);

        $confirmed = $this->get($confirmationUrl);

        $confirmed->assertOk();
        $confirmed->assertSee('Your PIN has been sent to your email address.');

        $member->refresh();
        $this->assertNotNull($member->email_verified_at);
        $this->assertNotNull($member->registration_email_otp_verified_at);

        Mail::assertSent(KioskMemberPinMail::class, function (KioskMemberPinMail $mail) use ($member): bool {
            return $mail->member->is($member)
                && $mail->hasTo($member->email)
                && $member->verifyPin($mail->pinCode)
                && $this->assertPinMailHasSignInQrAttachment($mail, $member);
        });
    }

    #[Test]
    public function otp_send_locks_email_to_first_address_until_flow_is_completed(): void
    {
        Mail::fake();

        $fixture = $this->makeOtpRegistrationFixture();
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $firstEmail = $fixture['payload']['email'];
        $secondEmail = 'other.member@example.com';

        $sendFirst = $this->postJson(
            "/api/kiosk/{$token}/register/member/email-verification",
            ['email' => $firstEmail],
            ['X-Kiosk-Secret' => $secret]
        );

        $sendFirst->assertOk();
        $sendFirst->assertJson([
            'success' => true,
            'locked' => true,
            'locked_email' => $firstEmail,
        ]);

        $sendSecond = $this->postJson(
            "/api/kiosk/{$token}/register/member/email-verification",
            ['email' => $secondEmail],
            ['X-Kiosk-Secret' => $secret]
        );

        // An unverified address no longer holds the terminal: the next person
        // may take it over. What stops a second address being emailed straight
        // after the first is the terminal's send cooldown.
        $sendSecond->assertStatus(429);
        $sendSecond->assertJson(['success' => false]);
        Mail::assertSentCount(1);

        // The second address was never sent a link, so nothing can verify it.
        $this->assertVerificationStatus($token, $secret, $secondEmail, verified: false);
    }

    #[Test]
    public function registration_rejects_email_change_after_otp_verification(): void
    {
        Mail::fake();

        $fixture = $this->makeOtpRegistrationFixture();
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $payload = $fixture['payload'];

        $this->postJson(
            "/api/kiosk/{$token}/register/member/email-verification",
            ['email' => $payload['email']],
            ['X-Kiosk-Secret' => $secret]
        )->assertOk();

        $this->post($this->capturedVerificationUrl($payload['email']))->assertOk();

        $tamperedPayload = $payload;
        $tamperedPayload['email'] = 'tampered@example.com';

        $tamperedRegistration = $this->postJson(
            "/api/kiosk/{$token}/register/member",
            $tamperedPayload,
            ['X-Kiosk-Secret' => $secret]
        );

        $tamperedRegistration->assertStatus(422);
        $tamperedRegistration->assertJson([
            'success' => false,
        ]);
    }

    #[Test]
    public function otp_send_rejects_existing_member_email_and_returns_sign_in_link(): void
    {
        Mail::fake();

        $fixture = $this->makeOtpRegistrationFixture();
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $payload = $fixture['payload'];

        $gymId = (int) MembershipPlan::query()
            ->findOrFail((int) $payload['membership_plan_id'])
            ->gym_id;

        User::factory()->create([
            'gym_id' => $gymId,
            'email' => $payload['email'],
            'role' => 'member',
        ]);

        $response = $this->postJson(
            "/api/kiosk/{$token}/register/member/email-verification",
            ['email' => $payload['email']],
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'existing_member' => true,
        ]);
        $this->assertSame(route('kiosk.registration', ['token' => $token]), $response->json('sign_in_url'));
    }

    /**
     * @return array{token:string,secret:string,payload:array<string,mixed>}
     */
    #[Test]
    public function a_verification_link_that_has_expired_says_so_instead_of_verifying(): void
    {
        Mail::fake();

        $fixture = $this->makeOtpRegistrationFixture();
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $payload = $fixture['payload'];

        $this->postJson(
            "/api/kiosk/{$token}/register/member/email-verification",
            ['email' => $payload['email']],
            ['X-Kiosk-Secret' => $secret]
        )->assertOk();

        $url = $this->capturedVerificationUrl($payload['email']);

        // The member left it too long and the window closed behind them.
        Cache::flush();

        $this->get($url)->assertStatus(410);
        $this->post($url)->assertStatus(410);

        // And nothing was verified on the way past.
        $this->assertVerificationStatus($token, $secret, $payload['email'], verified: false);
    }

    /** The link the kiosk emailed, pulled back out of the faked mailer. */
    private function capturedVerificationUrl(string $email): string
    {
        $url = null;

        Mail::assertSent(KioskRegistrationEmailVerificationMail::class, function (KioskRegistrationEmailVerificationMail $mail) use ($email, &$url): bool {
            if (! $mail->hasTo($email)) {
                return false;
            }

            $url = $mail->verificationUrl;

            return true;
        });

        $this->assertIsString($url, "No verification email was sent to {$email}.");

        return $url;
    }

    private function assertVerificationStatus(string $token, string $secret, string $email, bool $verified): void
    {
        $this->getJson(
            "/api/kiosk/{$token}/register/member/email-verification?email=".urlencode($email),
            ['X-Kiosk-Secret' => $secret]
        )->assertOk()->assertJson(['verified' => $verified]);
    }

    #[Test]
    public function step_one_turns_away_an_existing_email_even_without_email_verification(): void
    {
        $fixture = $this->makeOtpRegistrationFixture(requiresEmailOtp: false);
        $token = $fixture['token'];
        $secret = $fixture['secret'];
        $email = $fixture['payload']['email'];
        $gymId = (int) MembershipPlan::query()->findOrFail($fixture['payload']['membership_plan_id'])->gym_id;

        $this->postJson(
            "/api/kiosk/{$token}/register/member/email-check",
            ['email' => $email],
            ['X-Kiosk-Secret' => $secret]
        )->assertOk()->assertJson(['can_register' => true, 'existing_member' => false]);

        User::factory()->create(['gym_id' => $gymId, 'email' => $email]);

        $this->postJson(
            "/api/kiosk/{$token}/register/member/email-check",
            ['email' => strtoupper($email)],
            ['X-Kiosk-Secret' => $secret]
        )->assertStatus(422)->assertJson(['can_register' => false, 'existing_member' => true]);

        // And no payment can be started for it either.
        $this->postJson(
            "/api/kiosk/{$token}/register/member/payment-session",
            [
                'provider' => 'card_present',
                'membership_plan_id' => $fixture['payload']['membership_plan_id'],
                'email' => $email,
            ],
            ['X-Kiosk-Secret' => $secret]
        )->assertStatus(422)->assertJson(['existing_member' => true]);
    }

    private function makeOtpRegistrationFixture(bool $requiresEmailOtp = true): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'OTP package',
            'description' => 'OTP package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_register_enabled' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
                'kiosk_register_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'registration_require_email_otp' => $requiresEmailOtp,
                'registration_collect_fingerprint' => false,
            ],
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        return [
            'token' => $token,
            'secret' => $secret,
            'payload' => [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'email' => 'jane.otp@example.com',
                'phone' => '+447700900000',
                'date_of_birth' => '1990-01-01',
                'emergency_contact_name' => 'John Doe',
                'emergency_contact_phone' => '+447700900001',
                'transactional_consent' => true,
                'marketing_consent' => false,
                'waiver_accepted' => true,
                'membership_plan_id' => $plan->id,
                'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
            ],
        ];
    }

    private function assertPinMailHasSignInQrAttachment(KioskMemberPinMail $mail, User $member): bool
    {
        $this->assertObjectHasProperty('signInQrPayload', $mail);
        $this->assertObjectHasProperty('signInQrSvg', $mail);
        $this->assertIsString($mail->signInQrPayload);
        $this->assertIsString($mail->signInQrSvg);
        $this->assertStringStartsWith('m1.', $mail->signInQrPayload);
        $this->assertStringContainsString('<svg', $mail->signInQrSvg);

        $decoded = MemberQrPayload::decode($mail->signInQrPayload);
        $this->assertSame((int) $member->id, $decoded['member_id'] ?? null);
        $this->assertSame((int) $member->gym_id, $decoded['gym_id'] ?? null);

        $mail->assertHasAttachedData($mail->signInQrSvg, 'member-sign-in-qr.svg', [
            'mime' => 'image/svg+xml',
        ]);

        return true;
    }
}
