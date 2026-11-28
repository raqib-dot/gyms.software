<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\ClassBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MemberPortalClassBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_classes_page_lists_upcoming_sessions_with_book_action(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, ['name' => 'HIIT Blast']);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/classes');

        $response->assertOk();
        $response->assertSee('id="member-classes-root"', false);
        $response->assertSee('data-member-portal-shell="classes"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-classes-props');

        $this->assertSame('classes', $payload['nav']['active']);

        $sessions = $payload['browse']['sessions'];
        $this->assertCount(1, $sessions);
        $this->assertSame('HIIT Blast', $sessions[0]['name']);
        $this->assertSame($schedule->id, $sessions[0]['id']);
        $this->assertSame('book', $sessions[0]['state']);
        $this->assertSame("/member/classes/{$schedule->id}/book", $sessions[0]['book_path']);

        $this->assertSame('/member/classes/data', $payload['browse']['data_path']);
        $this->assertCount(14, $payload['browse']['days']);
        $this->assertSame([], $payload['rail']['bookings']['items']);
    }

    public function test_classes_data_endpoint_returns_browse_and_rail(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $this->createSchedule($gym, ['name' => 'Morning Yoga']);

        $response = $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/classes/data');

        $response->assertOk();
        $response->assertJsonPath('browse.sessions.0.name', 'Morning Yoga');
        $response->assertJsonStructure(['browse' => ['days', 'filters', 'sessions'], 'rail' => ['bookings', 'credits', 'favourites']]);
    }

    public function test_classes_data_endpoint_returns_not_found_when_classes_are_disabled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = $this->createMember($gym);

        $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/classes/data')
            ->assertNotFound();
    }

    public function test_member_can_book_a_session_over_json_and_receives_refreshed_payload(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, ['name' => 'Core Burn']);

        $response = $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book");

        $response->assertOk();
        $response->assertJsonPath('payload.browse.sessions.0.state', 'booked');
        $response->assertJsonPath('payload.rail.bookings.items.0.class_name', 'Core Burn');
        $this->assertNotSame('', (string) $response->json('message'));

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_member_can_rebook_a_session_they_previously_cancelled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, ['name' => 'Core Burn']);

        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book")
            ->assertOk();

        $booking = ClassBooking::query()
            ->where('class_schedule_id', $schedule->id)
            ->where('user_id', $member->id)
            ->firstOrFail();

        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/bookings/{$booking->id}/cancel")
            ->assertOk();

        // Rebooking reuses the cancelled row instead of tripping the
        // unique_booking_per_user index.
        $response = $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book");

        $response->assertOk();
        $response->assertJsonPath('payload.browse.sessions.0.state', 'booked');

        $this->assertDatabaseHas('class_bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
            'cancelled_at' => null,
        ]);
        $this->assertSame(1, ClassBooking::query()
            ->where('class_schedule_id', $schedule->id)
            ->where('user_id', $member->id)
            ->count());
    }

    public function test_booking_a_started_session_over_json_returns_an_error(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, [], [
            'starts_at' => now()->subHour(),
            'ends_at' => now(),
        ]);

        $response = $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book");

        $response->assertStatus(422);
        $this->assertNotSame('', (string) $response->json('message'));

        $this->assertDatabaseMissing('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_member_can_cancel_a_booking_over_json(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, [], ['booked_count' => 1]);

        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => null,
            'status' => 'confirmed',
        ]);

        $response = $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/bookings/{$booking->id}/cancel");

        $response->assertOk();
        $response->assertJsonPath('payload.browse.sessions.0.state', 'book');
        $response->assertJsonPath('payload.rail.bookings.items', []);

        $this->assertDatabaseHas('class_bookings', [
            'id' => $booking->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_booking_locks_the_member_before_counting_their_class_credits(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        app(ClassBookingService::class)->book($schedule->id, $member->id);

        // Two quick taps on different classes lock different session rows.
        // Only a lock on the member, taken before anything else is read,
        // makes the second booking wait and then count the first one.
        $this->assertNotEmpty($queries);
        $this->assertMatchesRegularExpression('/from [`"]?users[`"]?\b/', $queries[0]);
        $this->assertStringContainsString('for update', $queries[0]);
    }

    public function test_a_late_cancel_on_a_plan_with_a_class_limit_is_warned_about_and_explained(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'has_class_access' => true,
            'class_bookings_per_period' => 4,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);
        $schedule = $this->createSchedule($gym, ['name' => 'Spin', 'cancellation_hours' => 12], [
            'starts_at' => now()->addHours(3),
            'ends_at' => now()->addHours(4),
            'booked_count' => 1,
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        $page = $this->actingAs($member)->getJson('https://flexfitness.gyms.software/member/classes/data');

        $page->assertOk();
        $session = collect($page->json('browse.sessions'))->firstWhere('id', $schedule->id);
        $this->assertNotNull($session['late_cancel_from']);
        $this->assertSame(trans_choice('member_portal.classes.late_cancel_confirm', 12), $session['late_cancel_warning']);
        $this->assertNotNull($page->json('rail.bookings.items.0.late_cancel_from'));

        $response = $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/bookings/{$booking->id}/cancel", ['context' => 'bookings']);

        // "Booking cancelled." alone let members think they got the class back.
        $response->assertOk();
        $response->assertJsonPath('message', trans_choice('member_portal.classes.cancelled_late_message', 12));
        $this->assertDatabaseHas('class_bookings', ['id' => $booking->id, 'late_cancellation' => true]);

        // The bookings page filters its history from the gym's date, not the browser's UTC one.
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $response->json('payload.today'));
    }

    public function test_a_booking_that_costs_no_class_credit_gets_no_late_cancel_warning(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, ['cancellation_hours' => 12], [
            'starts_at' => now()->addHours(3),
            'ends_at' => now()->addHours(4),
            'booked_count' => 1,
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => null,
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        $page = $this->actingAs($member)->getJson('https://flexfitness.gyms.software/member/classes/data');
        $session = collect($page->json('browse.sessions'))->firstWhere('id', $schedule->id);
        $this->assertNull($session['late_cancel_from']);
        $this->assertNull($session['late_cancel_warning']);

        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/bookings/{$booking->id}/cancel")
            ->assertOk()
            ->assertJsonPath('message', __('member_portal.classes.cancelled_message'));
    }

    public function test_classes_page_returns_not_found_when_classes_are_disabled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = $this->createMember($gym);

        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/classes')
            ->assertNotFound();
    }

    public function test_member_can_book_an_open_session(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym);

        $response = $this->actingAs($member)
            ->from('https://flexfitness.gyms.software/member/classes')
            ->post("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book");

        $response->assertRedirect('https://flexfitness.gyms.software/member/classes');
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_member_is_waitlisted_when_session_is_full(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, [], [
            'max_capacity' => 1,
            'booked_count' => 1,
        ]);

        $response = $this->actingAs($member)
            ->from('https://flexfitness.gyms.software/member/classes')
            ->post("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book");

        $response->assertRedirect('https://flexfitness.gyms.software/member/classes');
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'waitlisted',
        ]);
    }

    public function test_booking_a_started_session_fails_with_error(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, [], [
            'starts_at' => now()->subHour(),
            'ends_at' => now(),
        ]);

        $response = $this->actingAs($member)
            ->from('https://flexfitness.gyms.software/member/classes')
            ->post("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book");

        $response->assertRedirect('https://flexfitness.gyms.software/member/classes');
        $response->assertSessionHasErrors('booking');

        $this->assertDatabaseMissing('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_member_can_cancel_their_own_booking(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, [], ['booked_count' => 1]);

        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => null,
            'status' => 'confirmed',
        ]);

        $response = $this->actingAs($member)
            ->from('https://flexfitness.gyms.software/member/bookings')
            ->post("https://flexfitness.gyms.software/member/bookings/{$booking->id}/cancel");

        $response->assertRedirect('https://flexfitness.gyms.software/member/bookings');
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('class_bookings', [
            'id' => $booking->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_member_cannot_cancel_another_members_booking(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);
        $otherMember = $this->createMember($gym);
        $schedule = $this->createSchedule($gym, [], ['booked_count' => 1]);

        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $otherMember->id,
            'membership_id' => null,
            'status' => 'confirmed',
        ]);

        $this->actingAs($member)
            ->post("https://flexfitness.gyms.software/member/bookings/{$booking->id}/cancel")
            ->assertNotFound();

        $this->assertDatabaseHas('class_bookings', [
            'id' => $booking->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_card_page_payload_has_member_details_and_wallet_unavailable_state(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym, [
            'member_number' => 'IP-00042',
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/card');

        $response->assertOk();
        $response->assertSee('id="member-card-root"', false);
        $response->assertSee('data-member-portal-shell="card"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-card-props');

        $this->assertSame('card', $payload['nav']['active']);
        $this->assertSame('IP-00042', $payload['card']['member_number']);
        $this->assertNotEmpty($payload['card']['qr_svg']);
        $this->assertFalse($payload['wallet']['configured']);
        $this->assertNull($payload['wallet']['apple']);
        $this->assertNull($payload['wallet']['google']);
        $this->assertNotContains('wallet', array_column($payload['methods']['items'], 'key'));
        $this->assertSame([], $payload['activity']['items']);
        $this->assertSame('/member/visits', $payload['activity']['view_all_href']);
        $this->assertCount(4, $payload['access_status']['rows']);
    }

    public function test_card_page_payload_has_wallet_buttons_when_configured(): void
    {
        config([
            'services.member_wallet.apple.enabled' => true,
            'services.member_wallet.apple.pass_url' => 'https://wallet.example.test/apple-pass',
            'services.member_wallet.google.enabled' => true,
            'services.member_wallet.google.pass_url' => 'https://wallet.example.test/google-pass',
        ]);

        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/card');

        $response->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-card-props');

        $this->assertTrue($payload['wallet']['configured']);
        $this->assertSame('https://wallet.example.test/apple-pass', $payload['wallet']['apple']['pass_url']);
        $this->assertSame('https://wallet.example.test/google-pass', $payload['wallet']['google']['pass_url']);
        $this->assertContains('wallet', array_column($payload['methods']['items'], 'key'));
    }

    public function test_card_page_payload_reflects_active_membership_pin_and_recent_check_ins(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = $this->createMember($gym, [
            'pin_code' => User::encodePinForStorage('12345'),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Iron Performance',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'check_in_method' => 'qr_code',
            'status' => 'success',
            'location' => 'Main Entrance',
            'checked_in_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/card');

        $response->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-card-props');

        $this->assertTrue($payload['card']['active']);
        $this->assertSame('Iron Performance', $payload['card']['plan_name']);
        $this->assertNotNull($payload['card']['validity']);

        $this->assertTrue($payload['pin']['is_set']);
        $this->assertSame('12345', $payload['pin']['value']);

        $this->assertCount(1, $payload['activity']['items']);
        $this->assertSame('Main Entrance', $payload['activity']['items'][0]['location']);
        $this->assertTrue($payload['activity']['items'][0]['ok']);

        $statusByKey = array_column($payload['access_status']['rows'], 'ok', 'key');
        $this->assertTrue($statusByKey['membership']);
        $this->assertTrue($statusByKey['pin']);
        $this->assertTrue($statusByKey['qr']);
    }

    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            "JSON island script tag #{$scriptId} not found in response."
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private function createMember(Gym $gym, array $attributes = []): User
    {
        return User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ], $attributes));
    }

    private function createSchedule(Gym $gym, array $classAttributes = [], array $scheduleAttributes = []): ClassSchedule
    {
        $class = GymClass::factory()->create(array_merge([
            'gym_id' => $gym->id,
        ], $classAttributes));

        return ClassSchedule::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDay()->setTime(18, 0),
            'ends_at' => now()->addDay()->setTime(19, 0),
        ], $scheduleAttributes));
    }

    private function createGymWithPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Member Portal Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }
}
