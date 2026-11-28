<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use App\Support\EmailConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClassTypeAdminTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_manager_can_open_create_edit_and_delete_class_types(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $manager = User::factory()->gymManager()->create(['gym_id' => $gym->id]);

        $this->actingAs($manager)->get(route('classes.index'))->assertOk();
        $this->actingAs($manager)->get(route('classes.create'))->assertOk();

        $this->actingAs($manager)
            ->postJson(route('classes.store'), $this->classBody(['name' => 'Spin']))
            ->assertCreated();

        $class = GymClass::query()->where('gym_id', $gym->id)->where('name', 'Spin')->firstOrFail();

        $this->actingAs($manager)->get(route('classes.show', $class))->assertOk();
        $this->actingAs($manager)->get(route('classes.edit', $class))->assertOk();
        $this->actingAs($manager)
            ->putJson(route('classes.update', $class), $this->classBody(['name' => 'Spin 45']))
            ->assertOk();
        $this->actingAs($manager)
            ->deleteJson(route('classes.destroy', $class))
            ->assertOk();

        $this->assertSoftDeleted('gym_classes', ['id' => $class->id]);
    }

    #[Test]
    public function front_desk_staff_still_cannot_manage_class_types(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $frontDesk = User::factory()->frontDesk()->create(['gym_id' => $gym->id]);

        $this->actingAs($frontDesk)->get(route('classes.index'))->assertForbidden();
        $this->actingAs($frontDesk)
            ->postJson(route('classes.store'), $this->classBody(['name' => 'Spin']))
            ->assertForbidden();
    }

    #[Test]
    public function a_new_class_type_never_clashes_with_an_old_slug(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        // Renamed after it was made: the name is free, the slug "yoga" is not.
        GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Yoga Flow', 'slug' => 'yoga']);

        $this->actingAs($owner)
            ->postJson(route('classes.store'), $this->classBody(['name' => 'Yoga']))
            ->assertCreated();

        // A different name that slugs to the same text.
        $this->actingAs($owner)
            ->postJson(route('classes.store'), $this->classBody(['name' => 'Yoga!']))
            ->assertCreated();

        $slugs = GymClass::query()->where('gym_id', $gym->id)->orderBy('id')->pluck('slug')->all();
        $this->assertSame(['yoga', 'yoga-2', 'yoga-3'], $slugs);
    }

    #[Test]
    public function a_deleted_class_types_name_can_be_used_again(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('classes.store'), $this->classBody(['name' => 'Boxing']))
            ->assertCreated();
        $first = GymClass::query()->where('gym_id', $gym->id)->where('name', 'Boxing')->firstOrFail();

        $this->actingAs($owner)->deleteJson(route('classes.destroy', $first))->assertOk();

        $this->actingAs($owner)
            ->postJson(route('classes.store'), $this->classBody(['name' => 'Boxing']))
            ->assertCreated();

        $second = GymClass::query()->where('gym_id', $gym->id)->where('name', 'Boxing')->firstOrFail();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('boxing-2', $second->slug);

        // Renaming another class type to that name works too.
        $other = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Pads']);
        $this->actingAs($owner)->deleteJson(route('classes.destroy', $second))->assertOk();
        $this->actingAs($owner)
            ->putJson(route('classes.update', $other), $this->classBody(['name' => 'Boxing']))
            ->assertOk();
        $this->assertSame('Boxing', $other->fresh()->name);
    }

    #[Test]
    public function clearing_the_difficulty_sets_all_levels(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Kettlebells',
            'difficulty_level' => 'advanced',
        ]);

        $this->actingAs($owner)
            // What the edit page sends for "Select difficulty (optional)".
            ->putJson(route('classes.update', $class), $this->classBody([
                'name' => 'Kettlebells',
                'difficulty_level' => null,
            ]))
            ->assertOk();

        $this->assertSame('all', $class->fresh()->difficulty_level);

        // A form that never sends the field keeps the saved level.
        $class->update(['difficulty_level' => 'beginner']);
        $this->actingAs($owner)
            ->putJson(route('classes.update', $class), $this->classBody(['name' => 'Kettlebells']))
            ->assertOk();

        $this->assertSame('beginner', $class->fresh()->difficulty_level);
    }

    #[Test]
    public function deleting_a_class_type_tells_the_members_booked_on_its_upcoming_sessions(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Pilates']);
        $session = $this->sessionAt($gym, $class, now()->addDays(2));

        $booked = $this->member($gym);
        $waiting = $this->member($gym);
        $alreadyCancelled = $this->member($gym);

        $this->booking($session, $booked, 'confirmed');
        $this->booking($session, $waiting, 'waitlisted');
        $this->booking($session, $alreadyCancelled, 'cancelled');

        Notification::fake();

        $this->actingAs($owner)->deleteJson(route('classes.destroy', $class))->assertOk();

        $this->assertSame('cancelled', ClassSchedule::withTrashed()->find($session->id)->status);
        Notification::assertSentTo($booked, ClassSessionCancelledNotification::class);
        Notification::assertSentTo($waiting, ClassSessionCancelledNotification::class);
        Notification::assertNotSentTo($alreadyCancelled, ClassSessionCancelledNotification::class);
    }

    #[Test]
    public function deleting_a_class_type_does_not_email_a_member_who_turned_off_emails(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Pilates']);
        $session = $this->sessionAt($gym, $class, now()->addDays(2));

        $optedOut = $this->member($gym);
        $optedOut->forceFill(['notification_preferences' => [EmailConsent::MEMBER_EMAIL_OPT_OUT => true]])->save();
        $optedIn = $this->member($gym);

        $this->booking($session, $optedOut, 'confirmed');
        $this->booking($session, $optedIn, 'waitlisted');

        Notification::fake();

        $this->actingAs($owner)->deleteJson(route('classes.destroy', $class))->assertOk();

        // Still told in the portal, just not by email.
        Notification::assertSentTo(
            $optedOut,
            ClassSessionCancelledNotification::class,
            fn ($notification, array $channels) => $channels === ['database']
        );
        Notification::assertSentTo(
            $optedIn,
            ClassSessionCancelledNotification::class,
            fn ($notification, array $channels) => $channels === ['mail', 'database']
        );
    }

    #[Test]
    public function cancelling_a_session_does_not_email_a_member_who_turned_off_emails(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Pilates']);
        $session = $this->sessionAt($gym, $class, now()->addDays(2));

        $optedOut = $this->member($gym);
        $optedOut->forceFill(['notification_preferences' => [EmailConsent::MEMBER_EMAIL_OPT_OUT => true]])->save();
        $optedIn = $this->member($gym);

        $this->booking($session, $optedOut, 'confirmed');
        $this->booking($session, $optedIn, 'confirmed');

        Notification::fake();

        $this->actingAs($owner)
            ->post(route('classes.schedules.cancel', $session), [
                'reason' => 'Coach is ill',
                'notify_members' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Notification::assertSentTo(
            $optedOut,
            ClassSessionCancelledNotification::class,
            fn ($notification, array $channels) => $channels === ['database']
        );
        Notification::assertSentTo(
            $optedIn,
            ClassSessionCancelledNotification::class,
            fn ($notification, array $channels) => $channels === ['mail', 'database']
        );
    }

    #[Test]
    public function the_cancellation_email_still_names_a_deleted_class_type(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Pilates']);
        $session = $this->sessionAt($gym, $class, now()->addDays(2));
        $member = $this->member($gym);

        $session->delete();
        $class->delete();

        // As the queue worker gets it: a fresh copy with no class loaded.
        $restored = ClassSchedule::withTrashed()->find($session->id);
        $notification = new ClassSessionCancelledNotification($restored, 'This class is no longer running.');

        $this->assertSame('Class Cancelled: Pilates', $notification->toMail($member)->subject);
        $this->assertSame('Pilates', $notification->toArray($member)['class_name']);
    }

    #[Test]
    public function staff_can_still_mark_todays_session_after_its_class_type_is_deleted(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'name' => 'Circuits']);

        // Started ten minutes ago, so deleting the class type leaves it on.
        $session = $this->sessionAt($gym, $class, now()->subMinutes(10));
        $arrived = $this->booking($session, $this->member($gym), 'confirmed');
        $absent = $this->booking($session, $this->member($gym), 'confirmed');

        $this->actingAs($owner)->deleteJson(route('classes.destroy', $class))->assertOk();
        $this->assertSame('scheduled', $session->fresh()->status);

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.check-in', $arrived))
            ->assertOk()
            ->assertJsonPath('message', 'Attendance recorded.');

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.no-show', $absent))
            ->assertOk()
            ->assertJsonPath('message', 'No-show recorded.');

        // Too late to cancel a started session: refused, not a server error.
        $late = $this->booking($session, $this->member($gym), 'confirmed');
        $this->actingAs($owner)
            ->postJson(route('classes.bookings.cancel', $late))
            ->assertStatus(422);

        $this->assertSame('attended', $arrived->fresh()->status);
        $this->assertSame('no_show', $absent->fresh()->status);
    }

    #[Test]
    public function booking_actions_on_another_gyms_session_are_not_found(): void
    {
        $gym = $this->createGymWithClassesPackage();
        $otherGym = $this->createGymWithClassesPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $otherClass = GymClass::factory()->create(['gym_id' => $otherGym->id]);
        $otherSession = $this->sessionAt($otherGym, $otherClass, now()->subMinutes(10));
        $booking = $this->booking($otherSession, $this->member($otherGym), 'confirmed');

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.check-in', $booking))
            ->assertNotFound();

        $this->assertSame('confirmed', ClassBooking::withoutGlobalScopes()->find($booking->id)->status);
    }

    private function sessionAt(Gym $gym, GymClass $class, \Illuminate\Support\Carbon $startsAt): ClassSchedule
    {
        return ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'status' => 'scheduled',
            'max_capacity' => 20,
        ]);
    }

    /**
     * The fields the create and edit pages always send.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function classBody(array $overrides): array
    {
        return array_merge([
            'category' => 'yoga',
            'duration_minutes' => 60,
            'max_capacity' => 20,
            'color' => '#2563EB',
            'requires_booking' => true,
            'allows_waitlist' => true,
            'is_active' => true,
        ], $overrides);
    }

    private function member(Gym $gym): User
    {
        return User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function booking(ClassSchedule $session, User $member, string $status): ClassBooking
    {
        return ClassBooking::factory()->create([
            'gym_id' => $session->gym_id,
            'class_schedule_id' => $session->id,
            'user_id' => $member->id,
            'status' => $status,
            'waitlist_position' => $status === 'waitlisted' ? 1 : null,
        ]);
    }

    private function createGymWithClassesPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'class-admin-'.uniqid(),
            'name' => 'Class Admin',
            'description' => 'Classes-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            // Session times are read in the gym's zone; keep it the same as
            // the test clock so "started ten minutes ago" means just that.
            'timezone' => config('app.timezone'),
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);
    }
}
