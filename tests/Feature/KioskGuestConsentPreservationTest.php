<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The kiosk guest form sends a definite marketing_consent=false, and
 * mergePreferences treats a definite false as "opt them out" — so a member who
 * had opted in elsewhere was silently opted back out, with a fresh consent
 * timestamp written over the record of their original choice, every time they
 * signed a visitor in.
 */
class KioskGuestConsentPreservationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function guest_check_in_does_not_withdraw_an_existing_marketing_opt_in(): void
    {
        $gym = Gym::factory()->create();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'email' => 'opted.in@example.test',
            'notification_preferences' => [
                'marketing_opt_in' => true,
                'transactional_opt_in' => true,
                'email_consent_collected_at' => '2020-01-01T00:00:00.000000Z',
                'email_consent_source' => 'signup_form',
            ],
        ]);

        app(CheckInService::class)->guestCheckIn($gym->id, [
            'name' => 'Opted In',
            'first_name' => 'Opted',
            'last_name' => 'In',
            'email' => 'opted.in@example.test',
            'transactional_consent' => true,
            'marketing_consent' => false,
        ]);

        $member->refresh();

        $this->assertTrue(
            (bool) ($member->notification_preferences['marketing_opt_in'] ?? false),
            'the kiosk guest form withdrew a marketing consent it never asked about'
        );
        $this->assertSame(
            'signup_form',
            $member->notification_preferences['email_consent_source'] ?? null,
            'the original consent record was overwritten'
        );
    }

    #[Test]
    public function guest_check_in_can_still_grant_marketing_consent(): void
    {
        $gym = Gym::factory()->create();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'email' => 'opted.out@example.test',
            'notification_preferences' => ['marketing_opt_in' => false],
        ]);

        app(CheckInService::class)->guestCheckIn($gym->id, [
            'name' => 'Opted Out',
            'first_name' => 'Opted',
            'last_name' => 'Out',
            'email' => 'opted.out@example.test',
            'transactional_consent' => true,
            'marketing_consent' => true,
        ]);

        $member->refresh();

        $this->assertTrue((bool) ($member->notification_preferences['marketing_opt_in'] ?? false));
        $this->assertSame('kiosk_guest_check_in', $member->notification_preferences['email_consent_source'] ?? null);
    }

    #[Test]
    public function a_brand_new_guest_still_records_the_answer_they_gave(): void
    {
        $gym = Gym::factory()->create();

        app(CheckInService::class)->guestCheckIn($gym->id, [
            'name' => 'Brand New',
            'first_name' => 'Brand',
            'last_name' => 'New',
            'email' => 'brand.new@example.test',
            'transactional_consent' => true,
            'marketing_consent' => false,
        ]);

        $created = User::query()
            ->where('gym_id', $gym->id)
            ->where('email', 'brand.new@example.test')
            ->firstOrFail();

        $this->assertFalse((bool) ($created->notification_preferences['marketing_opt_in'] ?? true));
    }
}
