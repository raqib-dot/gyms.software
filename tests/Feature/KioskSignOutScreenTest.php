<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use App\Services\BiometricService;
use App\Support\MemberQrPayload;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sign-out kiosk landing: RFID and visitor sign-out endpoints, the payload
 * gates behind the mockup's five method cards, and check-out fingerprint
 * behaving exactly like check-in's.
 */
class KioskSignOutScreenTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function check_out_screen_payload_carries_rfid_and_visitor_gates(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $response = $this->getJson(
            '/kiosk/'.$link->token().'/screen/check-out',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()
            ->assertJsonPath('methods.rfid', true)
            ->assertJsonPath('methods.pin', true)
            ->assertJsonPath('data.allowSiteVisitors', true);
    }

    #[Test]
    public function rfid_method_flag_follows_the_gym_setting(): void
    {
        $gym = $this->createGym(checkInMethods: ['pin', 'qr_code', 'fingerprint']);
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $response = $this->getJson(
            '/kiosk/'.$link->token().'/screen/check-out',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()->assertJsonPath('methods.rfid', false);
    }

    #[Test]
    public function check_out_screen_is_not_served_to_a_check_in_link(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->getJson(
            '/kiosk/'.$link->token().'/screen/check-out',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertNotFound();
    }

    #[Test]
    public function feedback_screen_is_served_to_a_check_out_link(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $this->getJson(
            '/kiosk/'.$link->token().'/screen/feedback',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJsonPath('screen', 'feedback');
    }

    #[Test]
    public function rfid_card_programmed_with_the_member_number_signs_out(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $member = $this->createCheckedInMember($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('member.id', $member->id);

        $this->assertNotNull(
            CheckIn::forGym($gym->id)->byMember($member->id)->first()->checked_out_at
        );
    }

    #[Test]
    public function rfid_card_programmed_with_the_member_qr_payload_signs_out(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $member = $this->createCheckedInMember($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/rfid',
            ['card_id' => MemberQrPayload::build($member->id, $gym->id)],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $response->assertOk()->assertJsonPath('member.id', $member->id);
    }

    #[Test]
    public function rfid_check_out_refuses_unknown_cards_and_disabled_settings(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/rfid',
            ['card_id' => 'not-a-known-card'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        )->assertStatus(400)->assertJsonPath('success', false);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/rfid',
            ['card_id' => 'anything'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        )->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'RFID check-out is not enabled for this gym.',
        ]);
    }

    #[Test]
    public function repeated_unknown_cards_are_locked_out_before_the_roster_can_be_swept(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $member = $this->createCheckedInMember($gym);

        // Member numbers are sequential, so an unthrottled card field would
        // enumerate the roster, name whoever is inside, and sign them out.
        $statuses = [];
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $statuses[] = $this->postJson(
                '/api/kiosk/'.$link->token().'/check-out/rfid',
                ['card_id' => 'guess-'.$attempt],
                ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
            )->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'sequential card guesses were never locked out');
        $this->assertNotNull($member->member_number);

        // And the lockout holds even for a card that would have resolved, so a
        // sweep cannot fall through to a real member.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        )->assertStatus(429);

        $this->assertNull(
            CheckIn::forGym($gym->id)->byMember($member->id)->first()->checked_out_at,
            'a locked-out sweep still signed the member out'
        );
    }

    #[Test]
    public function a_sweep_of_cards_that_actually_resolve_is_locked_out_too(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        // Member numbers are sequential, so almost every guess in a sweep
        // RESOLVES. Metering only the misses left that sweep free: the whole
        // roster's presence readable and everyone inside signed out.
        $members = [];
        for ($i = 0; $i < 40; $i++) {
            $members[] = $this->createCheckedInMember($gym);
        }

        $statuses = [];
        foreach ($members as $member) {
            $statuses[] = $this->postJson(
                '/api/kiosk/'.$link->token().'/check-out/rfid',
                ['card_id' => (string) $member->member_number],
                ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
            )->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'a sweep of valid member numbers was never locked out');

        // The tail of the sweep never reached those members' visits.
        $stillIn = CheckIn::forGym($gym->id)->successful()->currentlyInGym()->count();
        $this->assertGreaterThan(0, $stillIn, 'the sweep signed out every member before the lockout');
    }

    #[Test]
    public function the_visitor_sheet_cannot_be_swept_at_machine_speed(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $statuses = [];
        for ($attempt = 0; $attempt < 70; $attempt++) {
            $statuses[] = $this->getJson(
                '/api/kiosk/'.$link->token().'/check-out/visitors',
                ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
            )->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'the visitor roster could be scraped without limit');
    }

    #[Test]
    public function visitor_list_shows_only_open_guest_visits(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $open = CheckIn::createGuestCheckIn($gym->id, 'Robin Carter', null, null, null, null, 'Acme Couriers', 'Parcel delivery');
        $closed = CheckIn::createGuestCheckIn($gym->id, 'Sam Leaver', null, null, null, null, null, null);
        $closed->update(['checked_out_at' => now()->subMinutes(5), 'duration_minutes' => 12]);
        $this->createCheckedInMember($gym);

        $response = $this->getJson(
            '/api/kiosk/'.$link->token().'/check-out/visitors',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()
            ->assertJsonCount(1, 'visitors')
            ->assertJsonPath('visitors.0.id', $open->id)
            ->assertJsonPath('visitors.0.name', 'Robin Carter')
            ->assertJsonPath('visitors.0.company', 'Acme Couriers');

        // The reason somebody gave for their visit is not read back out at a
        // terminal anyone can query with the device token.
        $response->assertJsonMissingPath('visitors.0.reason');
    }

    #[Test]
    public function a_visitor_who_arrived_before_midnight_can_still_sign_out(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        // Pinned rather than relative: a visitor who arrived at 22:00 and is
        // signing out at 02:00 is four hours into their visit and a calendar
        // day behind it, which is the case ->today() used to lose.
        $this->travelTo(Carbon::parse('2026-08-27 02:00:00'));

        $overnight = CheckIn::createGuestCheckIn($gym->id, 'Jo Nightshift', null, null, null, null, null, null);
        $overnight->update(['checked_in_at' => Carbon::parse('2026-08-26 22:00:00')]);

        $this->getJson(
            '/api/kiosk/'.$link->token().'/check-out/visitors',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJsonPath('visitors.0.name', 'Jo Nightshift');
    }

    #[Test]
    public function a_visitor_signs_out_once_and_only_once(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $visit = CheckIn::createGuestCheckIn($gym->id, 'Robin Carter', null, null, null, null, 'Acme Couriers', 'Parcel delivery');

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/guest',
            ['check_in_id' => $visit->id],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('guest', true)
            ->assertJsonPath('member.name', 'Robin Carter');

        $this->assertNotNull($visit->fresh()->checked_out_at);

        // The same visit cannot be closed twice — a second tap from the list
        // (or a visit staff already closed) answers 404, not a double receipt.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/guest',
            ['check_in_id' => $visit->id],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        )->assertNotFound();
    }

    #[Test]
    public function sign_out_stores_the_real_session_duration(): void
    {
        $gym = $this->createGym();
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        // Carbon 3 signs diffInMinutes, and the service diffed towards the
        // past — every sign-out stored a negative duration, which the
        // confirmation screen could only render as "--".
        $this->travelTo(Carbon::parse('2026-08-28 18:00:00'));
        $member = $this->createCheckedInMember($gym);
        CheckIn::forGym($gym->id)->byMember($member->id)->first()
            ->update(['checked_in_at' => Carbon::parse('2026-08-28 16:28:00')]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/rfid',
            ['card_id' => (string) $member->member_number],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $response->assertOk()->assertJsonPath('check_in.duration_minutes', 92);
    }

    #[Test]
    public function unclear_fingerprint_at_sign_out_asks_for_the_finger_again(): void
    {
        $gym = $this->createGym(checkInMethods: ['fingerprint']);
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('identifyMember')->once()->andReturnNull();
        $biometric->shouldReceive('lastIdentificationResult')->once()->andReturn([
            'fingerprint_retryable' => true,
            'match_score' => 0.41,
            'threshold' => 0.7,
        ]);
        $this->app->instance(BiometricService::class, $biometric);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/fingerprint',
            ['fingerprint_data' => base64_encode(str_repeat('A', 200))],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $response->assertStatus(422)
            ->assertJsonPath('fingerprint_retryable', true)
            ->assertJsonPath('failure_reason', 'fingerprint_unclear')
            ->assertJsonPath('match_score', 0.41);
    }

    #[Test]
    public function unrecognised_fingerprint_at_sign_out_names_its_reason(): void
    {
        $gym = $this->createGym(checkInMethods: ['fingerprint']);
        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('identifyMember')->once()->andReturnNull();
        $biometric->shouldReceive('lastIdentificationResult')->once()->andReturnNull();
        $this->app->instance(BiometricService::class, $biometric);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-out/fingerprint',
            ['fingerprint_data' => base64_encode(str_repeat('A', 200))],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $response->assertStatus(400)
            ->assertJsonPath('failure_reason', 'fingerprint_not_recognized');
    }

    /**
     * A gym whose package includes every access method, so the check-out link
     * supports fingerprint the same way sign-in terminals do.
     *
     * @param  array<int, string>|null  $checkInMethods
     */
    private function createGym(?array $checkInMethods = null): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Sign-out kiosk package',
            'description' => 'Sign-out kiosk package',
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

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => $checkInMethods ?? ['pin', 'qr_code', 'fingerprint', 'rfid'],
            ],
        ]);
    }

    private function createLink(Gym $gym, string $type): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
        ]);
    }

    private function createCheckedInMember(Gym $gym): User
    {
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);

        CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
            'status' => 'success',
            'is_valid' => true,
            'checked_in_at' => now()->subHour(),
        ]);

        return $member->fresh();
    }
}
