<?php

namespace Tests\Feature;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A kiosk must name the class it means in words both sides of offline mode agree on.
 *
 * The gym's server and the PC in the gym are separate MySQL databases with their own
 * AUTO_INCREMENT counters, so class #3 is a different class on each. A classes kiosk
 * renders its list from whichever side served the page and books against whichever
 * side answers — and the whole point of offline mode is that those stop being the
 * same machine partway through the day. Booking by row id would put somebody in
 * whatever class happened to be third on the other side, which is worse than
 * refusing them: nobody finds out until two people turn up for one spin bike.
 *
 * So the handle is the uuid, which is written once and copied unchanged.
 */
class KioskClassScheduleIdentityTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private KioskLink $link;

    private ClassSchedule $yoga;

    private ClassSchedule $spin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = $this->makeGym();
        $this->link = KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_CLASSES,
        ]);

        User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'is_active' => true,
            'pin_code' => '12345',
        ]);

        $this->yoga = $this->makeSchedule($this->gym, 'Yoga', now()->addHours(2));
        $this->spin = $this->makeSchedule($this->gym, 'Spin', now()->addHours(4));
    }

    #[Test]
    public function the_kiosk_is_handed_the_uuid_and_never_the_row_id(): void
    {
        // The header unlocks the screen without the redirect the ?secret= form does.
        $response = $this->get('/kiosk/'.$this->link->token().'/classes', [
            'X-Kiosk-Secret' => (string) $this->link->secret(),
        ]);
        $response->assertOk();

        $schedules = $response->viewData('kioskReactPayload')['data']['schedules'];

        $this->assertCount(2, $schedules);

        foreach ($schedules as $row) {
            $this->assertIsString($row['id']);
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                $row['id'],
                'The kiosk was handed something that is not a uuid, so it means nothing on the other side.',
            );
        }

        $this->assertSame($this->yoga->uuid, $schedules[0]['id']);
        $this->assertNotSame((string) $this->yoga->id, $schedules[0]['id']);
    }

    #[Test]
    public function a_uuid_books_the_class_it_names(): void
    {
        $this->book($this->spin->uuid)->assertOk();

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $this->spin->id,
            'status' => 'confirmed',
        ]);

        // The class next to it in the list was not touched.
        $this->assertDatabaseMissing('class_bookings', ['class_schedule_id' => $this->yoga->id]);
        $this->assertSame(0, (int) $this->yoga->fresh()->booked_count);
        $this->assertSame(1, (int) $this->spin->fresh()->booked_count);
    }

    #[Test]
    public function a_uuid_this_side_has_never_heard_of_books_nobody(): void
    {
        // What a stale handle looks like: the other side's class, gone from here.
        $refused = $this->book('3f2a1b9c-0000-4000-8000-000000000000');

        $refused->assertStatus(404);
        $refused->assertJson(['success' => false]);
        $this->assertSame(0, (int) $this->spin->fresh()->booked_count);
        $this->assertDatabaseCount('class_bookings', 0);
    }

    #[Test]
    public function another_gyms_class_cannot_be_booked_through_this_kiosk(): void
    {
        $elsewhere = $this->makeSchedule($this->makeGym(), 'Boxing', now()->addHours(3));

        $this->book($elsewhere->uuid)->assertStatus(404);

        $this->assertDatabaseCount('class_bookings', 0);
    }

    #[Test]
    public function a_tablet_still_holding_a_page_of_row_ids_keeps_working(): void
    {
        // Kiosks sit on one page for days. The tablets that were on the classes
        // screen when this change shipped are holding a list of ids, and they must
        // not start turning people away at the screen.
        $this->book((string) $this->spin->id)->assertOk();

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $this->spin->id,
            'status' => 'confirmed',
        ]);
    }

    #[Test]
    public function a_row_id_belonging_to_another_gym_is_refused_not_booked(): void
    {
        $elsewhere = $this->makeSchedule($this->makeGym(), 'Boxing', now()->addHours(3));

        $this->book((string) $elsewhere->id)->assertStatus(404);

        $this->assertDatabaseCount('class_bookings', 0);
    }

    #[Test]
    public function nothing_at_all_is_refused_rather_than_guessed(): void
    {
        $this->book('')->assertStatus(422);
        $this->assertDatabaseCount('class_bookings', 0);
    }

    // ─────────────────────────────────────────────────────────────────────

    private function book(string $identifier): TestResponse
    {
        return $this->postJson('/api/kiosk/'.$this->link->token().'/classes/book/pin', [
            'class_schedule_id' => $identifier,
            'pin' => '12345',
        ], ['X-Kiosk-Secret' => (string) $this->link->secret()]);
    }

    private function makeGym(): Gym
    {
        static $sequence = 0;
        $sequence++;

        $package = GymPackage::query()->create([
            'code' => 'kiosk-schedule-identity-'.$sequence,
            'name' => 'Kiosk schedule identity '.$sequence,
            'description' => 'Kiosk class schedule identity test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => true, 'kiosk' => true],
            'limits' => ['non_pos_kiosk_licenses' => 2],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'settings' => ['kiosk_enabled' => true],
        ]);
    }

    private function makeSchedule(Gym $gym, string $name, \DateTimeInterface $startsAt): ClassSchedule
    {
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => $name,
            'is_active' => true,
            // Free to book: the kiosk sends a priced drop-in to reception.
            'allow_drop_in' => false,
            'drop_in_price' => 0,
            'booking_opens_hours' => 48,
            'booking_closes_hours' => 0,
        ]);

        return ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => $startsAt,
            'ends_at' => (clone $startsAt)->modify('+1 hour'),
            'status' => 'scheduled',
            'booked_count' => 0,
            'waitlist_count' => 0,
        ]);
    }
}
