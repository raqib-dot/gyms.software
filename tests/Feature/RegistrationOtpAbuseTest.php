<?php

namespace Tests\Feature;

use App\Mail\GymOwnerRegistrationOtpMail;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The signup code form mails whatever address is typed. It must not become a
 * way to mail any number of inboxes from one IP, or to find out which
 * addresses belong to gym owners.
 */
class RegistrationOtpAbuseTest extends TestCase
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
    public function one_ip_cannot_mail_codes_to_any_number_of_addresses(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->sendCode("owner{$i}@example.test")->assertOk();
        }

        // Changing the address every time no longer gets round the limit.
        $this->sendCode('owner11@example.test')
            ->assertStatus(429)
            ->assertJsonPath('success', false);

        Mail::assertSent(GymOwnerRegistrationOtpMail::class, 10);
        Mail::assertNotSent(GymOwnerRegistrationOtpMail::class, fn ($mail) => $mail->hasTo('owner11@example.test'));
    }

    #[Test]
    public function one_inbox_cannot_be_flooded_from_many_ips(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->sendCode('target@example.test', "203.0.113.{$i}")->assertOk();
        }

        $this->sendCode('target@example.test', '203.0.113.99')->assertStatus(429);

        Mail::assertSent(GymOwnerRegistrationOtpMail::class, 10);
    }

    #[Test]
    public function asking_for_a_code_does_not_say_whether_an_owner_has_the_email(): void
    {
        $gym = Gym::factory()->create(['email' => 'known-owner@example.test']);
        User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'email' => 'known-owner@example.test',
        ]);

        $known = $this->sendCode('known-owner@example.test')->assertOk();
        $this->flushSession();
        $unknown = $this->sendCode('nobody@example.test', '198.51.100.7')->assertOk();

        // Same answer either way, and no link to the password reset page.
        $this->assertSame(
            array_keys($unknown->json()),
            array_keys($known->json()),
        );
        $this->assertArrayNotHasKey('redirect_url', $known->json());
        Mail::assertSent(GymOwnerRegistrationOtpMail::class, fn ($mail) => $mail->hasTo('known-owner@example.test'));
    }

    #[Test]
    public function the_right_code_sends_an_existing_owner_to_reset_their_password(): void
    {
        $gym = Gym::factory()->create(['email' => 'known-owner@example.test']);
        User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'email' => 'known-owner@example.test',
        ]);

        $this->sendCode('known-owner@example.test')->assertOk();

        // A wrong code still gives nothing away.
        $this->postJson('/register/otp/verify', [
            'email' => 'known-owner@example.test',
            'otp_code' => '000000',
        ])->assertStatus(422)->assertJsonMissingPath('redirect_url');

        $this->postJson('/register/otp/verify', [
            'email' => 'known-owner@example.test',
            'otp_code' => '123456',
        ])
            ->assertStatus(409)
            ->assertJsonPath('redirect_url', route('password.request', [
                'email' => 'known-owner@example.test',
                'surface' => 'gym',
            ], false));

        // The owner is not treated as a verified new signup.
        $this->assertNull(session('registration_wizard.verified_email'));
        $this->assertSame(1, User::query()->where('email', 'known-owner@example.test')->count());
    }

    private function sendCode(string $email, string $ip = '127.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/register/otp/send', [
                'email' => $email,
                'transactional_consent' => true,
            ]);
    }
}
