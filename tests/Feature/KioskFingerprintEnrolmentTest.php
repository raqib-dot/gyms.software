<?php

namespace Tests\Feature;

use App\Exceptions\BiometricException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\BiometricService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A member who signs in at the kiosk without a fingerprint is asked for one:
 * the sign-in answer carries a short-lived token, and the kiosk's three scans
 * are checked and saved against it.
 */
class KioskFingerprintEnrolmentTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_pin_sign_in_without_a_fingerprint_offers_enrolment(): void
    {
        [, $member, $link] = $this->gymWithMember();

        $response = $this->signInByPin($link);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertNotEmpty($response->json('fingerprint_enrolment.token'));
        $this->assertSame((int) $member->id, (int) $response->json('member.id'));
    }

    #[Test]
    public function a_qr_code_sign_in_is_not_asked_for_a_fingerprint(): void
    {
        // The QR image is in the member's email and on their card, and it
        // never expires. Whoever holds it must not be able to put their own
        // finger on the member, because a finger opens the turnstile.
        [$gym, $member, $link] = $this->gymWithMember(methods: ['pin', 'fingerprint', 'qr_code', 'rfid']);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/qr',
            ['qr_code' => MemberQrPayload::build((int) $member->id, (int) $gym->id)],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'enrol-1']
        );

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame((int) $member->id, (int) $response->json('member.id'));
        $this->assertNull($response->json('fingerprint_enrolment'));
    }

    #[Test]
    public function a_card_carrying_the_signed_member_code_is_not_asked_for_a_fingerprint(): void
    {
        [$gym, $member, $link] = $this->gymWithMember(methods: ['pin', 'fingerprint', 'qr_code', 'rfid']);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => MemberQrPayload::build((int) $member->id, (int) $gym->id)],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'enrol-1']
        );

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame((int) $member->id, (int) $response->json('member.id'));
        $this->assertNull($response->json('fingerprint_enrolment'));
    }

    #[Test]
    public function a_member_who_already_has_a_fingerprint_is_not_asked_again(): void
    {
        [, $member, $link] = $this->gymWithMember();
        $member->forceFill([
            'has_biometric_enrolled' => true,
            'biometric_template' => base64_encode(str_repeat('F', 200)),
        ])->save();

        $this->signInByPin($link)
            ->assertOk()
            ->assertJsonPath('fingerprint_enrolment', null);
    }

    #[Test]
    public function no_fingerprint_engine_means_no_offer(): void
    {
        [, , $link] = $this->gymWithMember(engine: false);

        $this->signInByPin($link)
            ->assertOk()
            ->assertJsonPath('fingerprint_enrolment', null);
    }

    #[Test]
    public function fingerprint_turned_off_on_the_terminal_means_no_offer(): void
    {
        [, , $link] = $this->gymWithMember(methods: ['pin']);

        $this->signInByPin($link)
            ->assertOk()
            ->assertJsonPath('fingerprint_enrolment', null);
    }

    #[Test]
    public function three_matching_scans_are_saved_to_the_member(): void
    {
        [, $member, $link] = $this->gymWithMember();
        $enrolmentToken = (string) $this->signInByPin($link)->json('fingerprint_enrolment.token');
        $samples = $this->samples();

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('enrollFingerprint')
            ->once()
            ->withArgs(fn (User $user, array $templates) => (int) $user->id === (int) $member->id && $templates === $samples)
            ->andReturn(['success' => true]);
        $this->app->instance(BiometricService::class, $biometric);

        $this->enrol($link, $enrolmentToken, $samples)
            ->assertOk()
            ->assertJsonPath('success', true);

        // The token is spent.
        $this->enrol($link, $enrolmentToken, $samples)
            ->assertStatus(410)
            ->assertJsonPath('enrolment_closed', true);
    }

    #[Test]
    public function a_different_finger_is_reported_so_the_kiosk_starts_again(): void
    {
        [$gym, , $link] = $this->gymWithMember();
        $enrolmentToken = (string) $this->signInByPin($link)->json('fingerprint_enrolment.token');
        $samples = array_slice($this->samples(), 0, 2);

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('validateEnrollmentConsistency')
            ->once()
            ->with($samples, (int) $gym->id)
            ->andThrow(BiometricException::mixedFingerEnrollment(2, 0.1, 0.84));
        $this->app->instance(BiometricService::class, $biometric);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/fingerprint-enrolment/precheck',
            ['enrolment_token' => $enrolmentToken, 'fingerprint_data' => $samples],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )
            ->assertStatus(422)
            ->assertJsonPath('mixed_finger', true);
    }

    #[Test]
    public function a_finger_that_belongs_to_someone_else_is_refused(): void
    {
        [$gym, , $link] = $this->gymWithMember();
        $enrolmentToken = (string) $this->signInByPin($link)->json('fingerprint_enrolment.token');
        $samples = array_slice($this->samples(), 0, 1);
        $someoneElse = User::factory()->member()->create(['gym_id' => $gym->id]);

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('validateEnrollmentConsistency')->once();
        $biometric->shouldReceive('identifyMember')->once()->andReturn($someoneElse);
        $this->app->instance(BiometricService::class, $biometric);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/fingerprint-enrolment/precheck',
            ['enrolment_token' => $enrolmentToken, 'fingerprint_data' => $samples],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )
            ->assertStatus(409)
            ->assertJsonPath('finger_in_use', true);
    }

    #[Test]
    public function a_made_up_token_enrols_nobody(): void
    {
        [, , $link] = $this->gymWithMember();

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldNotReceive('enrollFingerprint');
        $this->app->instance(BiometricService::class, $biometric);

        $this->enrol($link, Str::random(48), $this->samples())
            ->assertStatus(410)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function a_token_from_another_terminal_is_refused(): void
    {
        [$gym, , $link] = $this->gymWithMember();
        $enrolmentToken = (string) $this->signInByPin($link)->json('fingerprint_enrolment.token');

        $otherLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['plus_enabled' => true, 'check_in_methods' => ['pin', 'fingerprint']],
        ]);

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldNotReceive('enrollFingerprint');
        $this->app->instance(BiometricService::class, $biometric);

        $this->enrol($otherLink, $enrolmentToken, $this->samples())->assertStatus(410);
    }

    #[Test]
    public function a_pin_sign_out_without_a_fingerprint_offers_enrolment_that_saves(): void
    {
        // Signed up on a tablet with no reader, met one at the sign-out door.
        [$gym, $member, $link] = $this->gymWithMember();
        $this->signInByPin($link)->assertOk();
        $outLink = $this->checkOutLink($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$outLink->token().'/check-out/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $outLink->secret(), 'X-Terminal-Id' => 'enrol-out-1']
        );

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame((int) $member->id, (int) $response->json('member.id'));
        $enrolmentToken = (string) $response->json('fingerprint_enrolment.token');
        $this->assertNotSame('', $enrolmentToken);

        $samples = $this->samples();
        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('enrollFingerprint')
            ->once()
            ->withArgs(fn (User $user, array $templates) => (int) $user->id === (int) $member->id && $templates === $samples)
            ->andReturn(['success' => true]);
        $this->app->instance(BiometricService::class, $biometric);

        $this->enrol($outLink, $enrolmentToken, $samples)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function a_qr_code_sign_out_is_not_asked_for_a_fingerprint(): void
    {
        [$gym, $member, $link] = $this->gymWithMember(methods: ['pin', 'fingerprint', 'qr_code']);
        $this->signInByPin($link)->assertOk();
        $outLink = $this->checkOutLink($gym, ['pin', 'fingerprint', 'qr_code']);

        $response = $this->postJson(
            '/api/kiosk/'.$outLink->token().'/check-out/qr',
            ['qr_code' => MemberQrPayload::build((int) $member->id, (int) $gym->id)],
            ['X-Kiosk-Secret' => (string) $outLink->secret(), 'X-Terminal-Id' => 'enrol-out-1']
        );

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertNull($response->json('fingerprint_enrolment'));
    }

    /**
     * @param  array<int, string>  $methods
     */
    private function checkOutLink(Gym $gym, array $methods = ['pin', 'fingerprint']): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => ['plus_enabled' => true, 'check_in_methods' => $methods],
        ]);
    }

    private function signInByPin(KioskLink $link): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'enrol-1']
        );
    }

    /**
     * @param  array<int, string>  $samples
     */
    private function enrol(KioskLink $link, string $enrolmentToken, array $samples): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            '/api/kiosk/'.$link->token().'/fingerprint-enrolment',
            ['enrolment_token' => $enrolmentToken, 'fingerprint_data' => $samples],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
    }

    /**
     * @return array<int, string>
     */
    private function samples(): array
    {
        return [
            base64_encode(str_repeat('A', 200)),
            base64_encode(str_repeat('B', 200)),
            base64_encode(str_repeat('C', 200)),
        ];
    }

    /**
     * @param  array<int, string>  $methods
     * @return array{0: Gym, 1: User, 2: KioskLink}
     */
    private function gymWithMember(bool $engine = true, array $methods = ['pin', 'fingerprint']): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Fingerprint enrolment package',
            'description' => 'Fingerprint enrolment package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'fingerprint' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => true,
                'kiosk_qr_code' => true,
                'kiosk_rfid' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
                'kiosk_signin_register_licenses' => 2,
                'kiosk_signin_register_plus_licenses' => 2,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => $methods,
            ],
        ]);

        if ($engine) {
            $gym->setSetting('biometric.url', 'https://engine.example.test');
            $gym->setSetting('biometric.api_key', 'test-key');
        }

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
            'biometric_template' => null,
            'has_biometric_enrolled' => false,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(7)->toDateString(),
            'next_billing_date' => now()->addDays(21)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['plus_enabled' => true, 'check_in_methods' => $methods],
        ]);

        return [$gym->fresh(), $member, $link];
    }
}
