<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\TurnstileService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * RFID sign-in: the fourth tile on the sign-in kiosk. A card tap must run the
 * same membership checks as PIN and QR — not just stamp a row.
 */
class KioskRfidCheckInTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function check_in_screen_payload_offers_rfid_when_enabled(): void
    {
        [$gym, , $link] = $this->createGymWithActiveMember();

        $this->getJson(
            '/kiosk/'.$link->token().'/screen/check-in',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJsonPath('methods.rfid', true);
    }

    #[Test]
    public function rfid_card_with_the_member_number_signs_the_member_in(): void
    {
        [$gym, $member, $link] = $this->createGymWithActiveMember();

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        );

        $response->assertOk()->assertJsonPath('success', true);

        $checkIn = CheckIn::forGym($gym->id)->byMember($member->id)->successful()->first();
        $this->assertNotNull($checkIn);
        $this->assertSame('rfid', $checkIn->check_in_method);
    }

    #[Test]
    public function rfid_card_with_the_member_qr_payload_signs_the_member_in(): void
    {
        [$gym, $member, $link] = $this->createGymWithActiveMember();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => MemberQrPayload::build($member->id, $gym->id)],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        )->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function an_rfid_check_in_never_pulses_the_turnstile(): void
    {
        [, $member, $link] = $this->createGymWithActiveMember();

        // A card number is printed on the member card and sequential at most
        // gyms, and the kiosk offers a field to type it into — so it must not
        // move a physical barrier. QR is excluded on the same grounds.
        $turnstile = Mockery::mock(TurnstileService::class);
        $turnstile->shouldNotReceive('requestUnlock');
        $this->app->instance(TurnstileService::class, $turnstile);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        )->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function an_unknown_card_fails_with_an_audit_anchor(): void
    {
        [, , $link] = $this->createGymWithActiveMember();

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => 'not-a-card'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        );

        // The failed attempt is logged with a check_in_id so the kiosk can
        // attach the webcam capture, exactly like a wrong PIN.
        $response->assertStatus(400)
            ->assertJsonPath('success', false);
        $this->assertIsInt($response->json('check_in_id'));
    }

    #[Test]
    public function rfid_check_in_is_refused_when_the_method_is_off(): void
    {
        [$gym, $member, $link] = $this->createGymWithActiveMember();

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        )->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'RFID check-in is not enabled for this gym.',
        ]);
    }

    #[Test]
    public function a_lapsed_member_is_identified_and_offered_what_pin_offers(): void
    {
        [$gym, $member, $link] = $this->createGymWithActiveMember();
        Membership::query()->where('user_id', $member->id)->update([
            'status' => Membership::STATUS_EXPIRED,
        ]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        );

        // The card identified the member, so the response names them — the
        // same contract the PIN endpoint keeps for the renewal flow.
        $response->assertJsonPath('success', false)
            ->assertJsonPath('member.id', $member->id);
        $this->assertIsInt($response->json('check_in_id'));
    }

    /**
     * @return array{0: Gym, 1: User, 2: KioskLink}
     */
    private function createGymWithActiveMember(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'RFID sign-in package',
            'description' => 'RFID sign-in package',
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
                'fingerprint' => true,
                'kiosk_rfid' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint', 'rfid'],
            ],
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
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
        ]);

        return [$gym, $member->fresh(), $link];
    }
}
