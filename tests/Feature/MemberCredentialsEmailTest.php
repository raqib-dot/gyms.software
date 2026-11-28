<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Mail\MemberCredentialsMail;
use App\Mail\MemberManualEmailMail;
use App\Models\Gym;
use App\Models\User;
use App\Services\QrCodeService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberCredentialsEmailTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function staff_can_generate_sign_in_qr_payload_for_a_member(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)
            ->post(route('members.regenerate-qr', $member));

        $response->assertRedirect(route('members.show', $member));
        $response->assertSessionHas('generated_sign_in_qr_payload');

        $payload = (string) session('generated_sign_in_qr_payload');
        $decoded = MemberQrPayload::decode($payload);

        $this->assertIsArray($decoded);
        $this->assertSame($member->id, (int) ($decoded['member_id'] ?? 0));
        $this->assertSame($gym->id, (int) ($decoded['gym_id'] ?? 0));
        $this->assertIsInt($decoded['generated_at'] ?? null);
    }

    #[Test]
    public function staff_can_email_new_member_credentials(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Mail::fake();
        config(['mail.from.address' => 'no-reply@gyms.software']);
        config(['cluster.cloudflare.base_domain' => 'gyms.software']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member.credentials@example.com',
            'password' => Hash::make('OldPass123!'),
            'pin_code' => User::encodePinForStorage('54321'),
            'must_change_password' => false,
        ]);

        $response = $this->actingAs($owner)
            ->post(route('members.send-credentials-email', $member));

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $response->assertSessionHas('generated_pin');
        $response->assertSessionHas('generated_sign_in_qr_payload');

        $generatedPin = (string) session('generated_pin');
        $this->assertMatchesRegularExpression('/^\d{5}$/', $generatedPin);
        $generatedPayload = (string) session('generated_sign_in_qr_payload');
        $decodedPayload = MemberQrPayload::decode($generatedPayload);
        $this->assertIsArray($decodedPayload);
        $this->assertSame($member->id, (int) ($decodedPayload['member_id'] ?? 0));
        $this->assertSame($gym->id, (int) ($decodedPayload['gym_id'] ?? 0));

        $sentTempPassword = null;
        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) use ($member, $gym, $generatedPin, &$sentTempPassword) {
            $mail->build();
            if ($mail->member->id !== $member->id) {
                return false;
            }

            $sentTempPassword = $mail->tempPassword;

            return $mail->pinCode === $generatedPin
                && $mail->loginUrl === 'https://flexfitness.gyms.software/member/login'
                && $mail->hasFrom('no-reply@gyms.software', $gym->name)
                && $mail->hasTo($member->email);
        });

        $this->assertIsString($sentTempPassword);
        $this->assertNotSame('', $sentTempPassword);

        $member->refresh();

        $this->assertTrue((bool) $member->must_change_password);
        $this->assertTrue($member->verifyPin($generatedPin));
        $this->assertSame($generatedPin, $member->revealed_pin);
        $this->assertTrue(Hash::check((string) $sentTempPassword, (string) $member->password));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function switchedOffEmail(): array
    {
        return [
            'sign-in emails switched off' => [false],
            'all outbound email switched off' => [true],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('switchedOffEmail')]
    public function send_credentials_leaves_the_password_and_pin_alone_when_the_email_is_switched_off(bool $wholeService): void
    {
        // The mailer drops a switched-off email without an error. Changing
        // the password first would lock the member out with nothing sent.
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Mail::fake();

        $settings = app(\App\Services\EmailNotificationSettingsService::class);
        $wholeService
            ? $settings->setOutboundDisabled(true)
            : $settings->setEnabled('new_user_registration', false);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member.switched.off@example.com',
            'password' => Hash::make('OldPass123!'),
            'pin_code' => User::encodePinForStorage('54321'),
            'must_change_password' => false,
        ]);

        $response = $this->actingAs($owner)
            ->post(route('members.send-credentials-email', $member));

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Sign-in emails are switched off, so nothing was sent. The member\'s password and PIN have not changed.');
        $response->assertSessionMissing('success');
        $response->assertSessionMissing('generated_pin');

        $member->refresh();
        $this->assertTrue(Hash::check('OldPass123!', (string) $member->password));
        $this->assertTrue($member->verifyPin('54321'));
        $this->assertFalse((bool) $member->must_change_password);
        Mail::assertNothingSent();
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('switchedOffEmail')]
    public function the_welcome_email_leaves_the_password_alone_when_the_email_is_switched_off(bool $wholeService): void
    {
        // Rotating the password for an email that is then dropped would lock
        // out a member who was just told their details are on the way.
        Mail::fake();

        $settings = app(\App\Services\EmailNotificationSettingsService::class);
        $wholeService
            ? $settings->setOutboundDisabled(true)
            : $settings->setEnabled('new_user_registration', false);

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'welcome.switched.off@example.com',
            'password' => Hash::make('OldPass123!'),
            'must_change_password' => false,
        ]);

        $sent = app(\App\Services\MemberCredentialsEmailService::class)->sendWelcome($member, '54321');

        $this->assertFalse($sent);
        $member->refresh();
        $this->assertTrue(Hash::check('OldPass123!', (string) $member->password));
        $this->assertFalse((bool) $member->must_change_password);
        Mail::assertNothingSent();
    }
    #[Test]
    public function credentials_email_embeds_the_qr_as_an_inline_png_not_inline_svg(): void
    {
        config(['mail.from.address' => 'no-reply@gyms.software']);

        // Gmail strips inline <svg>, so the QR must ship as a CID-embedded
        // PNG. Local PHP may lack GD, so stub the PNG writer.
        $this->swap(QrCodeService::class, new class extends QrCodeService
        {
            public function png(string $data, int $size = 160, int $margin = 1): ?string
            {
                return 'fake-png-bytes';
            }
        });

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'qr.member@example.com',
        ]);

        Mail::to($member->email)->send(new MemberCredentialsMail(
            gym: $gym,
            member: $member,
            tempPassword: 'TempPass123!',
            pinCode: '13525',
            signInQrPayload: 'qr-payload',
            signInQrSvg: '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            loginUrl: 'https://flexfitness.gyms.software/member/login',
        ));

        $messages = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $email = $messages->first()->getOriginalMessage();
        $html = (string) $email->getHtmlBody();

        $this->assertStringContainsString('cid:', $html);
        $this->assertStringNotContainsString('<svg', $html);

        $inlineParts = $email->getAttachments();
        $this->assertNotEmpty($inlineParts);
        $this->assertSame('fake-png-bytes', $inlineParts[0]->getBody());
    }

    #[Test]
    public function credentials_email_falls_back_to_inline_svg_when_png_rendering_is_unavailable(): void
    {
        config(['mail.from.address' => 'no-reply@gyms.software']);

        $this->swap(QrCodeService::class, new class extends QrCodeService
        {
            public function png(string $data, int $size = 160, int $margin = 1): ?string
            {
                return null;
            }
        });

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'qr.fallback@example.com',
        ]);

        Mail::to($member->email)->send(new MemberCredentialsMail(
            gym: $gym,
            member: $member,
            tempPassword: 'TempPass123!',
            pinCode: '13525',
            signInQrPayload: 'qr-payload',
            signInQrSvg: '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            loginUrl: 'https://flexfitness.gyms.software/member/login',
        ));

        $messages = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $html = (string) $messages->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('<svg', $html);
    }

    #[Test]
    public function gym_owner_can_send_manual_member_email(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Mail::fake();
        config(['mail.from.address' => 'no-reply@gyms.software']);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member.manual@example.com',
        ]);

        $memberPage = $this->actingAs($owner)->get(route('members.show', $member));
        $memberPage->assertOk();
        $memberPage->assertSee('Send Welcome Email');
        $memberPage->assertSee('Compose Manual Email');
        $memberPage->assertSee(route('members.send-manual-email', $member, false), false);
        $memberPage->assertDontSee('href="mailto:' . $member->email . '"', false);

        $response = $this->actingAs($owner)->post(route('members.send-manual-email', $member), [
            'subject' => 'Manual follow-up',
            'message' => "Hi {$member->first_name},\nYour membership check-in looked great today.",
        ]);

        $response->assertRedirect(route('members.show', $member));
        $response->assertSessionHas('success');

        Mail::assertSent(MemberManualEmailMail::class, function (MemberManualEmailMail $mail) use ($member, $gym) {
            $mail->build();
            $rendered = $mail->render();

            return $mail->subjectLine === 'Manual follow-up'
                && $mail->subject === 'Manual follow-up'
                && $mail->hasTo($member->email)
                && $mail->hasFrom('no-reply@gyms.software', $gym->name)
                && str_contains($rendered, e('Your membership check-in looked great today.'))
                && str_contains($rendered, 'Message from ' . e($gym->name));
        });
    }
}
