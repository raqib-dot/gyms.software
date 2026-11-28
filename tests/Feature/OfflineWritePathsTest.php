<?php

namespace Tests\Feature;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHubEvent;
use App\Models\OfflineOutboxEntry;
use App\Models\Product;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\ClassBookingService;
use App\Services\MembershipService;
use App\Services\ProductService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Everything a gym does while the line is down has to reach the cloud.
 *
 * Check-in had this wiring already; these are the other four ways a kiosk
 * changes the world — somebody leaves, somebody books a class, somebody buys
 * something, somebody joins. Each is the same shape: the row goes up whole,
 * and anything the front desk is also moving goes up as a delta.
 *
 * The delta rule is the one worth testing rather than trusting. A count sent
 * as a total looks right in every single-till test and quietly destroys the
 * other till's work the first time two of them sell the same thing.
 */
class OfflineWritePathsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $member;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);
        $this->member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'pin_code' => '20001',
            'date_of_birth' => now()->subYears(30)->toDateString(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Somebody leaves
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function checking_out_sends_the_same_visit_up_again(): void
    {
        $this->activeMembership();
        $this->asHub();

        $checkIn = app(CheckInService::class)->checkInByPin((int) $this->gym->id, '20001');
        app(CheckInService::class)->checkOut((int) $checkIn->id);

        $entry = $this->lastEntryOfType(OfflineHubEvent::TYPE_CHECK_OUT);

        $this->assertNotNull($entry, 'Somebody left and the cloud was never told.');

        $visit = collect($entry->payload)->firstWhere('table', 'check_ins');

        // The same row, matched on its uuid at the other end, so this lands as
        // an update to the visit already sent rather than as a second visit.
        $this->assertSame($checkIn->uuid, $visit['row']['uuid']);
        $this->assertNotNull($visit['row']['checked_out_at']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Somebody books a class
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function booking_a_class_moves_the_class_count_as_a_delta(): void
    {
        $this->activeMembership();
        $schedule = $this->schedule();
        $this->asHub();

        $booking = app(ClassBookingService::class)->book((int) $schedule->id, (int) $this->member->id);

        $entry = $this->lastEntryOfType(OfflineHubEvent::TYPE_CLASS_BOOKED);
        $this->assertNotNull($entry);

        $ops = collect($entry->payload);

        $this->assertSame($booking->uuid, $ops->firstWhere('table', 'class_bookings')['row']['uuid']);

        // Two tablets and the front desk all sell places in the same class.
        // A total would hand the class to whichever write landed last.
        $seats = $ops->firstWhere('column', 'booked_count');
        $this->assertNotNull($seats);
        $this->assertSame('adjust', $seats['op']);
        $this->assertSame(1, $seats['by']);
        $this->assertSame($schedule->uuid, $seats['uuid']);
    }

    #[Test]
    public function cancelling_gives_the_place_back(): void
    {
        $this->activeMembership();
        $schedule = $this->schedule();
        $this->asHub();

        $booking = app(ClassBookingService::class)->book((int) $schedule->id, (int) $this->member->id);
        app(ClassBookingService::class)->cancel((int) $booking->id);

        $entry = $this->lastEntryOfType(OfflineHubEvent::TYPE_CLASS_CANCELLED);
        $this->assertNotNull($entry);

        $seats = collect($entry->payload)->firstWhere('column', 'booked_count');

        $this->assertNotNull($seats);
        $this->assertSame(-1, $seats['by']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Somebody buys something
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_sale_sends_the_bill_and_its_lines(): void
    {
        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'price' => 10.00,
            'stock_quantity' => 20,
        ]);

        $this->asHub();

        $transaction = app(TransactionService::class)->createTransaction(
            (int) $this->gym->id,
            null,
            [[
                'product_id' => (int) $product->id,
                'quantity' => 2,
                'item_type' => 'product',
            ]],
            null,
        );

        $entry = $this->lastEntryOfType(OfflineHubEvent::TYPE_SALE);
        $this->assertNotNull($entry, 'A sale was rung up and the cloud was never told.');

        $ops = collect($entry->payload);
        $sale = $ops->firstWhere('table', 'transactions');

        $this->assertSame($transaction->uuid, $sale['row']['uuid']);

        // The lines travel with the bill. A sale with no lines is a total
        // nobody can explain.
        $this->assertNotNull($ops->firstWhere('table', 'transaction_items'));
    }

    #[Test]
    public function stock_travels_as_a_change_not_a_count(): void
    {
        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 20,
            'track_inventory' => true,
            'low_stock_threshold' => 0,
        ]);

        $this->asHub();

        app(ProductService::class)->adjustStock((int) $product->id, -3, 'sale');

        $entry = $this->lastEntryOfType(OfflineHubEvent::TYPE_SALE);
        $this->assertNotNull($entry);

        $op = collect($entry->payload)->firstWhere('column', 'stock_quantity');

        $this->assertSame('adjust', $op['op']);
        $this->assertSame($product->uuid, $op['uuid']);

        // -3, never 17. The front desk sold off this shelf too while the PC
        // was offline, and 17 would throw their sales away.
        $this->assertSame(-3, $op['by']);
    }

    #[Test]
    public function a_stock_change_of_nothing_is_not_queued(): void
    {
        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 20,
            'track_inventory' => true,
            'low_stock_threshold' => 0,
        ]);

        $this->asHub();

        app(ProductService::class)->adjustStock((int) $product->id, 0, 'recount');

        $this->assertNull($this->lastEntryOfType(OfflineHubEvent::TYPE_SALE));
    }

    // ─────────────────────────────────────────────────────────────────────
    // Somebody joins
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_membership_is_queued_behind_the_member_it_belongs_to(): void
    {
        $this->asHub();

        $membership = app(MembershipService::class)->createMembership($this->member, $this->plan);

        $entry = $this->lastEntryOfType(OfflineHubEvent::TYPE_MEMBERSHIP_STARTED);
        $this->assertNotNull($entry);

        $row = collect($entry->payload)->firstWhere('table', 'memberships')['row'];

        $this->assertSame((string) $membership->uuid, $row['uuid']);

        // The member crosses as a uuid, and the two share a stream so the
        // cloud never gets a membership belonging to nobody.
        $this->assertSame($this->member->uuid, $row['user_uuid']);
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertSame('user:'.$this->member->uuid, $entry->stream_key);
    }

    // ─────────────────────────────────────────────────────────────────────
    // And none of it on a cloud node
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_cloud_node_queues_none_of_this(): void
    {
        // Every install that exists today is this one. None of these paths may
        // start writing to a queue nothing will ever drain.
        $this->activeMembership();
        $schedule = $this->schedule();

        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 5,
            'track_inventory' => true,
            // Crosses the low-stock threshold on the sale below, so this also
            // covers that the alert stays out of the outbox.
            'low_stock_threshold' => 10,
        ]);

        $checkIn = app(CheckInService::class)->checkInByPin((int) $this->gym->id, '20001');
        app(CheckInService::class)->checkOut((int) $checkIn->id);
        app(ClassBookingService::class)->book((int) $schedule->id, (int) $this->member->id);
        app(ProductService::class)->adjustStock((int) $product->id, -1, 'sale');

        $this->assertSame(0, OfflineOutboxEntry::query()->count());
    }

    // ─────────────────────────────────────────────────────────────────────

    private function asHub(): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);
    }

    private function activeMembership(): Membership
    {
        return Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => 'active',
        ]);
    }

    private function schedule(): ClassSchedule
    {
        $class = GymClass::factory()->create([
            'gym_id' => $this->gym->id,
            'max_capacity' => 10,
            'cancellation_hours' => 0,
        ]);

        return ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
            'max_capacity' => 10,
            'booked_count' => 0,
            'waitlist_count' => 0,
            'status' => 'scheduled',
        ]);
    }

    private function lastEntryOfType(string $eventType): ?OfflineOutboxEntry
    {
        return OfflineOutboxEntry::query()
            ->where('event_type', $eventType)
            ->latest('id')
            ->first();
    }
}
