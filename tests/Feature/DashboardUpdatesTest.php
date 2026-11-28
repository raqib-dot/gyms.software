<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\User;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\CheckIn;
use App\Models\Membership;
use App\Models\GymClass;
use App\Models\GymNetwork;
use App\Models\ClassSchedule;
use App\Models\WebcamCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardUpdatesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function dashboard_displays_correct_data()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        $response = $this->get('/dashboard/view');

        $response->assertStatus(200)
                 ->assertViewHasAll(['stats', 'recentActivity', 'recentTransactions', 'checkInTrends', 'revenueTrends', 'membershipBreakdown', 'upcomingClasses', 'alerts']);
    }

    #[Test]
    public function dashboard_payload_includes_the_gym_timezone(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'tz-dashboard-' . strtolower(Str::random(8)),
            'name' => 'Timezone Dashboard Package',
            'description' => 'Timezone Dashboard Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'timezone' => 'America/Chicago',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $response = $this->actingAs($user)->get('/dashboard/view');

        $response->assertOk();
        $response->assertSee('"timezone":"America\\/Chicago"', false);
    }

    #[Test]
    public function dashboard_payload_uses_active_linked_gym_context_when_session_switches_gyms(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'linked-dashboard-' . strtolower(Str::random(8)),
            'name' => 'Linked Dashboard Package',
            'description' => 'Linked Dashboard Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $network = GymNetwork::query()->create([
            'name' => 'Linked Dashboard Network',
            'share_dataset' => false,
            'gym_package_id' => $package->id,
        ]);

        $homeGym = Gym::factory()->create([
            'gym_network_id' => $network->id,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'timezone' => 'Europe/London',
        ]);

        $linkedGym = Gym::factory()->create([
            'gym_network_id' => $network->id,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'timezone' => 'America/Chicago',
        ]);

        $user = User::factory()->create([
            'gym_id' => $homeGym->id,
            'role' => 'gym_owner',
        ]);

        $response = $this
            ->actingAs($user)
            ->withSession(['active_gym_id' => $linkedGym->id])
            ->get('/dashboard/view');

        $response->assertOk();
        $response->assertSee('"gymId":' . $linkedGym->id, false);
        $response->assertSee('"timezone":"America\\/Chicago"', false);
    }

    #[Test]
    public function occupancy_endpoint_returns_data()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        $response = $this->getJson('/dashboard/occupancy');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data' => [
                         'current_occupancy',
                         'max_capacity',
                         'percentage',
                     ],
                 ]);
    }

    #[Test]
    public function occupancy_endpoint_returns_zero_when_no_check_ins_today_even_if_old_check_ins_are_still_open()
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $members = User::factory()->count(9)->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        foreach ($members as $member) {
            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'status' => 'success',
                'checked_in_at' => now()->subDay()->setTime(10, 0),
                'checked_out_at' => null,
            ]);
        }

        $this->actingAs($owner);

        $response = $this->getJson('/dashboard/occupancy');

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('data.current_occupancy'));
    }

    #[Test]
    public function occupancy_endpoint_decreases_after_checkout()
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'success',
            'checked_in_at' => now()->subMinutes(10),
            'checked_out_at' => null,
        ]);

        $this->actingAs($owner);

        $before = $this->getJson('/dashboard/occupancy');
        $before->assertStatus(200);
        $this->assertSame(1, $before->json('data.current_occupancy'));

        $checkIn->update([
            'checked_out_at' => now(),
        ]);

        $after = $this->getJson('/dashboard/occupancy');
        $after->assertStatus(200);
        $this->assertSame(0, $after->json('data.current_occupancy'));
    }

    #[Test]
    public function dashboard_shows_upcoming_classes_within_the_next_week()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $gymClass = GymClass::create([
            'gym_id' => $gym->id,
            'name' => 'Test Yoga',
            'slug' => 'test-yoga',
            'description' => 'Test class',
            'short_description' => 'Test class',
            'category' => 'yoga',
            'difficulty_level' => 'all',
            'duration_minutes' => 60,
            'max_capacity' => 10,
            'min_capacity' => 1,
            'requires_booking' => true,
            'booking_opens_hours' => 168,
            'booking_closes_hours' => 1,
            'cancellation_hours' => 12,
            'allows_waitlist' => true,
            'waitlist_max' => 5,
            'requires_membership' => false,
            'allowed_membership_plans' => null,
            'requires_equipment' => false,
            'required_equipment' => null,
            'allow_drop_in' => false,
            'drop_in_price' => null,
            'currency' => 'GBP',
            'is_featured' => false,
            'display_order' => 0,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $startsAt = now()->addDays(2)->setTime(7, 30);
        $endsAt = (clone $startsAt)->addMinutes(60);

        $schedule = ClassSchedule::create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'duration_minutes' => 60,
            'max_capacity' => null,
            'location' => 'Studio A',
            'notes' => null,
            'is_recurring' => false,
            'recurrence_rule' => null,
            'parent_schedule_id' => null,
            'booked_count' => 0,
            'waitlist_count' => 0,
            'attended_count' => 0,
            'status' => 'scheduled',
        ]);

        $this->actingAs($user);

        $response = $this->get('/dashboard/view');

        $response->assertStatus(200)
            ->assertViewHas('upcomingClasses', function ($upcoming) use ($schedule) {
                return $upcoming instanceof \Illuminate\Support\Collection
                    && $upcoming->contains(fn ($row) => (int) $row->id === (int) $schedule->id);
            });
    }

    #[Test]
    public function dashboard_upcoming_classes_do_not_include_other_gym_classes()
    {
        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $homeClass = GymClass::factory()->create(['gym_id' => $gym->id]);
        $otherClass = GymClass::factory()->create(['gym_id' => $otherGym->id]);

        $homeSchedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $homeClass->id,
            'starts_at' => now()->addDay()->setTime(8, 0),
            'ends_at' => now()->addDay()->setTime(9, 0),
            'status' => 'scheduled',
        ]);

        $otherSchedule = ClassSchedule::factory()->create([
            'gym_id' => $otherGym->id,
            'gym_class_id' => $otherClass->id,
            'starts_at' => now()->addDay()->setTime(10, 0),
            'ends_at' => now()->addDay()->setTime(11, 0),
            'status' => 'scheduled',
        ]);

        $response = $this->actingAs($user)->get('/dashboard/view');

        $response->assertStatus(200)
            ->assertViewHas('upcomingClasses', function ($upcoming) use ($gym, $homeSchedule, $otherSchedule) {
                return $upcoming instanceof \Illuminate\Support\Collection
                    && $upcoming->contains(fn ($row) => (int) $row->id === (int) $homeSchedule->id)
                    && !$upcoming->contains(fn ($row) => (int) $row->id === (int) $otherSchedule->id)
                    && $upcoming->every(fn ($row) => (int) $row->gym_id === (int) $gym->id);
            });
    }

    #[Test]
    public function dashboard_upcoming_classes_are_not_hard_capped_to_five_items()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $gymClass = GymClass::factory()->create(['gym_id' => $gym->id]);

        for ($i = 0; $i < 6; $i++) {
            $start = now()->addDays(1)->addHours($i);
            ClassSchedule::factory()->create([
                'gym_id' => $gym->id,
                'gym_class_id' => $gymClass->id,
                'starts_at' => $start,
                'ends_at' => (clone $start)->addHour(),
                'status' => 'scheduled',
            ]);
        }

        $response = $this->actingAs($user)->get('/dashboard/view');

        $response->assertStatus(200)
            ->assertViewHas('upcomingClasses', function ($upcoming) {
                return $upcoming instanceof \Illuminate\Support\Collection
                    && $upcoming->count() >= 6;
            });
    }

    #[Test]
    public function recent_check_ins_endpoint_returns_data()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        // Create some check-ins
        CheckIn::factory()->count(3)->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($user);

        $response = $this->getJson('/dashboard/recent-check-ins');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data' => [
                         '*' => [
                             'id',
                             'check_in_id',
                             'event_type',
                             'initials',
                             'name',
                             'method',
                             'time',
                             'relative',
                             'event_at',
                             'status',
                             'is_failed',
                             'failure_reason',
                             'webcam_capture_url',
                         ],
                     ],
                 ]);
    }

    #[Test]
    public function activity_live_endpoint_returns_station_payload_with_current_and_last_sign_ins()
    {
        $originalNow = Carbon::getTestNow();
        Carbon::setTestNow(Carbon::create(2026, 3, 30, 12, 0, 0, 'UTC'));

        try {
            $gym = Gym::factory()->create();
            $owner = User::factory()->create([
                'gym_id' => $gym->id,
                'role' => 'gym_owner',
            ]);

            $member = User::factory()->create([
                'gym_id' => $gym->id,
                'role' => 'member',
                'first_name' => 'Amina',
                'last_name' => 'Khan',
            ]);

            $membership = Membership::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'status' => 'active',
                'end_date' => now()->addDays(9)->toDateString(),
            ]);

            $previousSignIn = CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
                'status' => 'success',
                'check_in_method' => 'pin',
                'checked_in_at' => now()->subMinutes(35),
                'checked_out_at' => now()->subMinutes(10),
            ]);

            $currentSignIn = CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
                'status' => 'success',
                'check_in_method' => 'qr_code',
                'checked_in_at' => now()->subMinutes(3),
                'checked_out_at' => null,
            ]);

            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'status' => 'failed',
                'check_in_method' => 'pin',
                'checked_in_at' => now()->subMinute(),
                'failure_reason' => 'invalid_pin',
                'is_valid' => false,
            ]);

            $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

            $response->assertOk()
                ->assertJsonStructure([
                    'success',
                    'data' => [
                        'generated_at',
                        'timezone',
                        'stats' => [
                            'current_occupancy',
                            'max_capacity',
                            'occupancy_percentage',
                            'sign_ins_today',
                            'check_outs_today',
                            'failed_attempts_today',
                            'unique_members_today',
                            'guest_visits_today',
                            'expiring_soon',
                        ],
                        'current_sign_in' => [
                            'id',
                            'name',
                            'member_number',
                            'initials',
                            'member_profile_url',
                            'method',
                            'check_in_status',
                            'check_in_status_label',
                            'attempt_tone',
                            'failure_reason',
                            'checked_in_at',
                            'checked_in_label',
                            'checked_in_relative',
                            'photo_url',
                            'plan_name',
                            'membership_status',
                            'membership_status_label',
                            'membership_status_tone',
                            'expiry_date',
                            'expiry_label',
                            'expiry_relative',
                            'expiry_state',
                        ],
                        'last_sign_in' => [
                            'id',
                        ],
                        'events',
                    ],
                ]);

            $this->assertSame($currentSignIn->id, $response->json('data.current_sign_in.id'));
            $this->assertSame($previousSignIn->id, $response->json('data.last_sign_in.id'));
            $this->assertSame($membership->fresh()->end_date?->toDateString(), $response->json('data.current_sign_in.expiry_date'));
        } finally {
            Carbon::setTestNow($originalNow);
        }
    }

    #[Test]
    public function activity_live_payload_uses_profile_as_primary_with_capture_pip_for_recognised_successful_sign_in(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Aaliyah',
            'last_name' => 'Rahman',
        ]);

        $photoPath = 'member-photos/profile-' . $member->id . '.jpg';
        Storage::disk('local')->put($photoPath, 'member-photo-bytes');
        $member->forceFill(['photo_path' => $photoPath])->save();
        $this->assertNotNull($member->fresh()->photo_url);

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'success',
            'check_in_method' => 'pin',
            'checked_in_at' => now()->subSeconds(20),
        ]);

        $capture = WebcamCapture::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_id' => $checkIn->id,
            's3_key' => 'webcam-captures/' . Str::uuid() . '.jpg',
            'reason' => 'manual_capture',
            'captured_at' => now()->subSeconds(20),
            'reviewed' => false,
        ]);

        $checkIn->forceFill(['webcam_capture_id' => $capture->id])->save();

        $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

        $response->assertOk();

        $expectedCaptureUrl = route('webcam-captures.image', $capture, false);
        $memberProfilePhotoUrl = route('members.photo', ['member' => $member->id]);

        $this->assertSame($memberProfilePhotoUrl, $response->json('data.current_sign_in.photo_url'));
        $this->assertSame($expectedCaptureUrl, $response->json('data.current_sign_in.photo_pip_url'));
        $this->assertSame($memberProfilePhotoUrl, $response->json('data.events.0.photo_url'));
        $this->assertSame($expectedCaptureUrl, $response->json('data.events.0.photo_pip_url'));
    }

    #[Test]
    public function activity_page_history_uses_profile_as_primary_with_capture_pip_for_recognised_successful_sign_in(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Bilal',
            'last_name' => 'Iqbal',
        ]);

        $photoPath = 'member-photos/profile-' . $member->id . '.jpg';
        Storage::disk('local')->put($photoPath, 'member-photo-bytes');
        $member->forceFill(['photo_path' => $photoPath])->save();
        $this->assertNotNull($member->fresh()->photo_url);

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'success',
            'check_in_method' => 'qr_code',
            'checked_in_at' => now()->subSeconds(10),
        ]);

        $capture = WebcamCapture::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_id' => $checkIn->id,
            's3_key' => 'webcam-captures/' . Str::uuid() . '.jpg',
            'reason' => 'manual_capture',
            'captured_at' => now()->subSeconds(10),
            'reviewed' => false,
        ]);

        $checkIn->forceFill(['webcam_capture_id' => $capture->id])->save();

        $response = $this->actingAs($owner)->get('/dashboard/activity');

        $response->assertOk();

        $payload = $response->viewData('activityPayload');
        $record = collect($payload['records'])->firstWhere('id', $checkIn->id);

        $this->assertNotNull($record);
        $this->assertSame($member->fresh()->photo_url, $record['photos']['signup']);
        $this->assertSame(route('webcam-captures.image', $capture, false), $record['photos']['capture']);
    }

    #[Test]
    public function activity_live_invalid_pin_attempt_never_falls_back_to_member_profile_photo(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Sara',
            'last_name' => 'Khan',
        ]);

        $photoPath = 'member-photos/profile-' . $member->id . '.jpg';
        Storage::disk('local')->put($photoPath, 'member-photo-bytes');
        $member->forceFill(['photo_path' => $photoPath])->save();
        $this->assertNotNull($member->fresh()->photo_url);

        $failedAttempt = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'check_in_method' => 'pin',
            'is_valid' => false,
            'checked_in_at' => now()->subSeconds(15),
        ]);

        $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

        $response->assertOk();
        $this->assertSame($failedAttempt->id, $response->json('data.current_sign_in.id'));
        $this->assertNull($response->json('data.current_sign_in.photo_url'));
    }

    #[Test]
    public function activity_page_invalid_pin_attempt_never_uses_member_profile_photo_preview(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Zain',
            'last_name' => 'Ahmed',
        ]);

        $photoPath = 'member-photos/profile-' . $member->id . '.jpg';
        Storage::disk('local')->put($photoPath, 'member-photo-bytes');
        $member->forceFill(['photo_path' => $photoPath])->save();
        $this->assertNotNull($member->fresh()->photo_url);

        $failedAttempt = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'check_in_method' => 'pin',
            'is_valid' => false,
            'checked_in_at' => now()->subSeconds(10),
        ]);

        $response = $this->actingAs($owner)->get('/dashboard/activity');

        $response->assertOk();

        $payload = $response->viewData('activityPayload');
        $record = collect($payload['records'])->firstWhere('id', $failedAttempt->id);

        $this->assertNotNull($record);
        $this->assertNull($record['photos']['signup']);
        $this->assertNull($record['member']['photo_url']);
    }

    #[Test]
    public function activity_live_payload_uses_the_active_gym_timezone_for_timestamp_labels(): void
    {
        $originalTimezone = (string) config('app.timezone', 'UTC');
        $originalDefaultTimezone = date_default_timezone_get();

        try {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');
            Carbon::setTestNow(Carbon::create(2026, 1, 15, 18, 30, 0, 'UTC'));

            $gym = Gym::factory()->create([
                'timezone' => 'America/Los_Angeles',
            ]);

            $owner = User::factory()->create([
                'gym_id' => $gym->id,
                'role' => 'gym_owner',
            ]);

            $member = User::factory()->create([
                'gym_id' => $gym->id,
                'role' => 'member',
            ]);

            $checkInAtUtc = Carbon::now('UTC')->subMinutes(11);
            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'status' => 'success',
                'check_in_method' => 'pin',
                'checked_in_at' => $checkInAtUtc,
                'checked_out_at' => null,
            ]);

            $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

            $response->assertOk();
            $this->assertSame('America/Los_Angeles', $response->json('data.timezone'));
            $payloadCheckedInAt = (string) $response->json('data.current_sign_in.checked_in_at');
            $this->assertSame(
                Carbon::parse($payloadCheckedInAt)->setTimezone('America/Los_Angeles')->format('D d M, H:i'),
                $response->json('data.current_sign_in.checked_in_label')
            );
            $this->assertStringContainsString(
                '-08:00',
                $payloadCheckedInAt
            );
        } finally {
            Carbon::setTestNow();
            config(['app.timezone' => $originalTimezone]);
            date_default_timezone_set($originalDefaultTimezone);
        }
    }

    #[Test]
    public function activity_page_exposes_gym_timezone_for_live_sync_rendering(): void
    {
        $gym = Gym::factory()->create([
            'timezone' => 'America/Chicago',
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $response = $this->actingAs($owner)->get('/dashboard/activity');

        $response->assertOk();
        $response->assertSee('"timezone":"America\\/Chicago"', false);
        $this->assertSame('America/Chicago', $response->viewData('activityPayload')['timezone']);
    }

    #[Test]
    public function activity_live_endpoint_surfaces_failed_membership_attempt_as_primary_snapshot()
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $previousMember = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $previousMembership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $previousMember->id,
            'status' => 'active',
            'end_date' => now()->addDays(30)->toDateString(),
        ]);

        $previousSignIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $previousMember->id,
            'membership_id' => $previousMembership->id,
            'status' => 'success',
            'checked_in_at' => now()->subMinutes(3),
            'checked_out_at' => null,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Faisal',
            'last_name' => 'Iqbal',
        ]);

        $expiredMembership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'expired',
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $failedAttempt = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $expiredMembership->id,
            'status' => 'failed',
            'failure_reason' => 'membership_expired',
            'is_valid' => false,
            'checked_in_at' => now()->subMinute(),
            'checked_out_at' => null,
        ]);

        $response = $this->actingAs($owner)->getJson('/dashboard/activity/live');

        $response->assertOk();

        $this->assertSame($failedAttempt->id, $response->json('data.current_sign_in.id'));
        $this->assertSame($previousSignIn->id, $response->json('data.last_sign_in.id'));
        $this->assertSame('failed', $response->json('data.current_sign_in.check_in_status'));
        $this->assertSame('Membership Expired', $response->json('data.current_sign_in.failure_reason'));
        $this->assertSame(route('members.show', ['member' => $member->id], false), $response->json('data.current_sign_in.member_profile_url'));
        $this->assertSame('expired', $response->json('data.current_sign_in.membership_status'));
    }

    #[Test]
    public function recent_check_ins_endpoint_includes_failed_and_check_out_events()
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        // Successful check-in that has already checked out today.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'checked_in_at' => now()->subMinutes(20),
            'checked_out_at' => now()->subMinutes(5),
            'status' => 'success',
        ]);

        // Failed attempt today.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'checked_in_at' => now()->subMinutes(10),
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'is_valid' => false,
        ]);

        $this->actingAs($owner);

        $response = $this->getJson('/dashboard/recent-check-ins?include_failed=1&include_checkouts=1');

        $response->assertStatus(200);

        $rows = $response->json('data') ?? [];
        $types = collect($rows)->pluck('event_type')->all();

        $this->assertContains('check_in', $types);
        $this->assertContains('check_out', $types);
        $this->assertContains('failed_check_in', $types);
    }

    #[Test]
    public function no_plan_dashboard_shows_plan_prompt_and_restricts_sidebar_links()
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get('/dashboard');

        $response->assertOk();
        $response->assertSee('No active paid plan');
        $response->assertSee('href="' . route('settings.billing') . '"', false);

        $response->assertDontSee('Check-in Trends');
        $response->assertDontSee('Recent Transactions');
        // The React topbar always embeds the "Quick Add" label string in its
        // JSON props; the restriction is that no quick-add items are offered.
        $response->assertSee('"quickAddItems":[]', false);
        $response->assertDontSee('View Members');
        $response->assertDontSee('href="' . route('settings.database-cleanup') . '"', false);
        $response->assertDontSee('href="' . route('settings.kiosk') . '"', false);

        // The sidebar is a React island, so its links live in the JSON props
        // payload rather than in server-rendered anchors.
        $sidebarHrefs = $this->ownerSidebarHrefs($response->getContent());

        $this->assertContains(route('settings.index'), $sidebarHrefs);
        $this->assertNotContains(route('members.index'), $sidebarHrefs);
        $this->assertNotContains(route('memberships.index'), $sidebarHrefs);
        $this->assertNotContains(route('settings.staff'), $sidebarHrefs);
    }

    /**
     * @return list<string>
     */
    private function ownerSidebarHrefs(string $html): array
    {
        $this->assertSame(
            1,
            preg_match('/<script[^>]*id="owner-sidebar-nav-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
            'Owner sidebar nav JSON payload not found in page.'
        );

        $nav = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($nav);

        $hrefs = [];
        foreach ($nav as $section) {
            foreach (($section['items'] ?? []) as $item) {
                $hrefs[] = $item['href'] ?? '';
            }
        }

        return $hrefs;
    }

    #[Test]
    public function no_plan_gym_cannot_open_feature_pages_and_is_redirected_to_billing()
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get('/members');

        $response->assertRedirect(route('settings.billing'));
        $response->assertSessionHas('error');
    }

    #[Test]
    public function paid_signup_package_is_treated_as_current_during_launch_trial()
    {
        $package = GymPackage::query()->create([
            'code' => 'paid-signup-dashboard-' . strtolower(Str::random(8)),
            'name' => 'Paid Signup Dashboard Package',
            'description' => 'Package selected during signup',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'approved_at' => now(),
            'is_active' => true,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get('/dashboard');

        $response->assertOk();
        $response->assertDontSee('No active paid plan');
        $response->assertSee('modern-dashboard-root', false);
    }

    #[Test]
    public function chart_data_endpoint_returns_correct_data_for_check_ins()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        $response = $this->getJson('/dashboard/chart-data/check-ins');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data' => [
                         '*' => [
                             'date',
                             'count',
                             'failed_count',
                         ],
                     ],
                 ]);
    }

    #[Test]
    public function chart_data_endpoint_returns_correct_data_for_revenue()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        $response = $this->getJson('/dashboard/chart-data/revenue');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data',
                 ]);
    }

    #[Test]
    public function chart_data_endpoint_fails_for_invalid_type()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        $response = $this->getJson('/dashboard/chart-data/invalid');

        $response->assertStatus(404);
    }
}
