<?php

namespace Tests\Feature;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\OfflineCursor;
use App\Models\OfflineLease;
use App\Models\User;
use App\Services\Offline\OfflineEntitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * One classes kiosk books while the gym's PC has lost the gym's server.
 *
 * The rule has to bite in exactly one situation and stay out of the way in
 * every other, because the other situations are every gym that exists today:
 * no PC at all, or a PC whose line is up. A rule that refused the second
 * classes screen in a gym with working internet would be a fault this feature
 * introduced, not one it prevented.
 */
class OfflineClassesBookingLeaseTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private ClassSchedule $schedule;

    private KioskLink $first;

    private KioskLink $second;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'offline-lease',
            'name' => 'Offline lease',
            'description' => 'Offline classes lease test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => true, 'kiosk' => true],
            'limits' => ['non_pos_kiosk_licenses' => 2],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'settings' => ['kiosk_enabled' => true],
        ]);

        $this->first = KioskLink::factory()->create(['gym_id' => $this->gym->id, 'type' => KioskLink::TYPE_CLASSES]);
        $this->second = KioskLink::factory()->create(['gym_id' => $this->gym->id, 'type' => KioskLink::TYPE_CLASSES]);

        foreach (['11111', '22222', '33333'] as $pin) {
            User::factory()->create([
                'gym_id' => $this->gym->id,
                'role' => 'member',
                'is_active' => true,
                'pin_code' => $pin,
            ]);
        }

        $gymClass = GymClass::factory()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            // Free to book: the kiosk sends a priced drop-in to reception.
            'allow_drop_in' => false,
            'drop_in_price' => 0,
            'booking_opens_hours' => 48,
            'booking_closes_hours' => 0,
        ]);

        $this->schedule = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(3),
            'status' => 'scheduled',
            'booked_count' => 0,
            'waitlist_count' => 0,
        ]);
    }

    #[Test]
    public function on_the_gyms_server_every_classes_kiosk_books(): void
    {
        $this->book($this->first, '11111')->assertOk();
        $this->book($this->second, '22222')->assertOk();

        $this->assertSame(0, OfflineLease::query()->count());
    }

    #[Test]
    public function on_a_pc_that_can_still_reach_the_server_every_classes_kiosk_books(): void
    {
        $this->asHub(lastFetched: now()->subSeconds(20));

        $this->book($this->first, '11111')->assertOk();
        $this->book($this->second, '22222')->assertOk();

        $this->assertSame(0, OfflineLease::query()->count());
    }

    #[Test]
    public function on_a_pc_that_has_lost_the_server_the_second_classes_kiosk_is_sent_to_the_first(): void
    {
        $this->asHub(lastFetched: now()->subMinutes(10));

        $this->book($this->first, '11111')->assertOk();

        $refused = $this->book($this->second, '22222');
        $refused->assertStatus(409);
        $refused->assertJson(['success' => false, 'reason' => 'offline_booking_on_another_kiosk']);

        // Nobody was booked by the screen that was refused.
        $this->assertSame(1, (int) $this->schedule->fresh()->booked_count);

        // The first screen carries on, and each booking keeps the hold alive.
        $this->book($this->first, '22222')->assertOk();
    }

    #[Test]
    public function the_second_kiosk_takes_over_by_itself_once_the_first_goes_quiet(): void
    {
        $this->asHub(lastFetched: now()->subMinutes(10));

        $this->book($this->first, '11111')->assertOk();
        $this->book($this->second, '22222')->assertStatus(409);

        $this->travel((int) config('offline.leases.classes_booking_ttl', 120) + 5)->seconds();

        $this->book($this->second, '22222')->assertOk();

        // And now it is the first screen's turn to be told.
        $this->book($this->first, '33333')->assertStatus(409);
    }

    #[Test]
    public function two_tablets_opened_on_one_kiosk_link_count_as_two_screens(): void
    {
        $this->asHub(lastFetched: now()->subMinutes(10));

        $this->book($this->first, '11111', terminalId: 'tablet-a')->assertOk();
        $this->book($this->first, '22222', terminalId: 'tablet-b')->assertStatus(409);
        $this->book($this->first, '22222', terminalId: 'tablet-a')->assertOk();
    }

    // ─────────────────────────────────────────────────────────────────────

    private function book(KioskLink $link, string $pin, ?string $terminalId = null): TestResponse
    {
        return $this->postJson('/api/kiosk/'.$link->token().'/classes/book/pin', [
            'class_schedule_id' => $this->schedule->id,
            'pin' => $pin,
        ], array_filter([
            'X-Kiosk-Secret' => (string) $link->secret(),
            'X-Terminal-Id' => $terminalId,
        ]));
    }

    private function asHub(\DateTimeInterface $lastFetched): void
    {
        // A PC has no package rows. It knows what the gym pays for only from
        // what the server sent with its last pull.
        $entitlements = app(OfflineEntitlements::class);
        $snapshot = $entitlements->snapshot((int) $this->gym->id);

        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);

        $entitlements->store((int) $this->gym->id, $snapshot);

        OfflineCursor::forTable((int) $this->gym->id, 'users')
            ->forceFill(['last_pulled_at' => $lastFetched])
            ->save();
    }
}
