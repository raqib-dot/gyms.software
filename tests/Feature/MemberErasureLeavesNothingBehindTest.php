<?php

namespace Tests\Feature;

use App\Jobs\RepairAuditLogSecretsJob;
use App\Models\AuditLog;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Models\UserDocument;
use App\Models\WebcamCapture;
use App\Services\ClassBookingService;
use App\Services\DatabaseCleanupService;
use App\Services\GoCardlessBillingService;
use App\Services\MemberDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * What a deleted or purged member leaves behind.
 *
 * - Software Admin deleted the user row alone, so the member's memberships
 *   kept renewing and their Direct Debit kept collecting.
 * - Every save copied the whole member row into audit_logs, fingerprint
 *   template and password hash included, and the copies outlived the member.
 * - Purging a member left their photo, documents and check-in photos on disk,
 *   and must never take another gym's file a CSV-imported path points at.
 * - A deleted member's upcoming class places stayed taken.
 * - Purging a deleted class type took every past session and booking with it.
 */
class MemberErasureLeavesNothingBehindTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $this->gym = Gym::factory()->create();
        $this->admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function software_admin_delete_stops_the_members_billing_and_memberships(): void
    {
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $given) use ($profile) {
                $this->assertSame($profile->id, $given->id);
                $given->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->admin)
            ->deleteJson("/api/super-admin/users/{$member->id}")
            ->assertOk()
            ->assertJsonPath('message', 'User soft deleted.');

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
    }

    #[Test]
    public function software_admin_delete_keeps_the_member_when_their_direct_debit_cannot_be_stopped(): void
    {
        [$member, $membership] = $this->payingMember();
        $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->andThrow(new RuntimeException('GoCardless is down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->admin)
            ->deleteJson("/api/super-admin/users/{$member->id}")
            ->assertStatus(422);

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);

        // The bulk delete lists the member as skipped instead, and says so in
        // the message, the only part of the reply the admin page shows.
        $response = $this->actingAs($this->admin)
            ->postJson('/api/super-admin/users/bulk-action', ['action' => 'soft_delete', 'ids' => [$member->id]])
            ->assertOk()
            ->assertJsonPath('updated_count', 0)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('skipped.0.id', $member->id);

        $message = (string) $response->json('message');
        $this->assertStringContainsString('Deleted 0 users. 1 user was kept because their payments could not be stopped.', $message);
        $this->assertStringContainsString("members:mark-billing-stopped {$member->id}", $message);
        $this->assertStringNotContainsString('Settings', $message);

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function software_admin_page_delete_says_what_support_can_do_when_billing_cannot_be_stopped(): void
    {
        [$member, $membership] = $this->payingMember();
        $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->andThrow(new RuntimeException('GoCardless is down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->admin)
            ->delete(route('admin.users.destroy', $member))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('error', fn (string $error): bool => str_contains($error, 'Nothing was deleted.')
                && str_contains($error, "members:mark-billing-stopped {$member->id}"));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
    }

    #[Test]
    public function rejecting_a_signup_keeps_them_when_their_direct_debit_cannot_be_stopped(): void
    {
        [$member, $membership] = $this->payingMember();
        $this->directDebitFor($member);
        // Still waiting for approval.
        DB::table('users')->where('id', $member->id)->update(['approved_at' => null]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->andThrow(new RuntimeException('GoCardless is down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->admin)
            ->postJson("/api/super-admin/approvals/{$member->id}/reject", ['reason' => 'Duplicate signup'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', fn (string $reason): bool => str_contains($reason, 'Nothing was deleted.'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertStringNotContainsString('Rejected during approval review', (string) $member->fresh()->notes);

        $response = $this->actingAs($this->admin)
            ->postJson('/api/super-admin/approvals/bulk', [
                'action' => 'reject',
                'ids' => [$member->id],
                'reason' => 'Duplicate signup',
            ])
            ->assertOk()
            ->assertJsonPath('rejected_count', 0)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('skipped.0.id', $member->id);

        $this->assertStringContainsString(
            'Rejected 0 signups. 1 user was kept because their payments could not be stopped.',
            (string) $response->json('message')
        );
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function restoring_a_deleted_member_says_their_memberships_stay_deleted(): void
    {
        [$member, $membership] = $this->payingMember();

        $this->actingAs($this->admin)
            ->deleteJson("/api/super-admin/users/{$member->id}")
            ->assertOk();

        $this->actingAs($this->admin)
            ->postJson("/api/super-admin/users/{$member->id}/restore")
            ->assertOk()
            ->assertJsonPath('message', 'User restored. Their memberships stay deleted and their payments stay stopped. Add a new membership if they should keep training.');

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
    }

    #[Test]
    public function software_admin_bulk_and_page_deletes_remove_the_memberships_too(): void
    {
        [$bulkMember, $bulkMembership] = $this->payingMember();
        [$pageMember, $pageMembership] = $this->payingMember();

        $this->actingAs($this->admin)
            ->postJson('/api/super-admin/users/bulk-action', ['action' => 'soft_delete', 'ids' => [$bulkMember->id]])
            ->assertOk()
            ->assertJsonPath('updated_count', 1);

        $this->actingAs($this->admin)
            ->delete(route('admin.users.destroy', $pageMember))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('users', ['id' => $bulkMember->id]);
        $this->assertSoftDeleted('memberships', ['id' => $bulkMembership->id]);
        $this->assertSoftDeleted('users', ['id' => $pageMember->id]);
        $this->assertSoftDeleted('memberships', ['id' => $pageMembership->id]);
    }

    #[Test]
    public function deleting_a_member_gives_their_upcoming_class_places_back(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $class = GymClass::factory()->create(['gym_id' => $this->gym->id]);

        $upcoming = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $upcoming->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        $past = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDays(3)->addHour(),
        ]);
        $attended = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $past->id,
            'user_id' => $member->id,
            'status' => 'attended',
        ]);

        $this->assertSame(1, (int) $upcoming->fresh()->booked_count);

        app(MemberDeletionService::class)->deleteMember($member);

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', ClassBooking::withoutGlobalScopes()->find($booking->id)->status);
        $this->assertSame(0, (int) $upcoming->fresh()->booked_count);

        // Past classes are the member's attendance history and stay as they were.
        $this->assertSame('attended', ClassBooking::withoutGlobalScopes()->find($attended->id)->status);
        $this->assertSame(1, (int) $past->fresh()->booked_count);
    }

    #[Test]
    public function deleting_a_member_moves_the_next_person_on_the_waitlist_up(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $waiting = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $class = GymClass::factory()->create(['gym_id' => $this->gym->id, 'requires_membership' => false]);
        $full = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'max_capacity' => 1,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
        ]);
        ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $full->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);
        $queued = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $full->id,
            'user_id' => $waiting->id,
            'status' => 'waitlisted',
        ]);

        app(MemberDeletionService::class)->deleteMember($member);

        $this->assertSame('confirmed', ClassBooking::withoutGlobalScopes()->find($queued->id)->status);
        $this->assertSame(1, (int) $full->fresh()->booked_count);
        $this->assertSame(0, (int) $full->fresh()->waitlist_count);
    }

    #[Test]
    public function a_class_place_that_cannot_be_given_back_does_not_undo_the_delete(): void
    {
        [$member, $membership] = $this->payingMember();
        $upcoming = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => GymClass::factory()->create(['gym_id' => $this->gym->id])->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $upcoming->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        // A busy class: the session lock times out.
        $bookings = Mockery::mock(ClassBookingService::class);
        $bookings->shouldReceive('cancel')->andThrow(new \PDOException('Lock wait timeout exceeded; try restarting transaction'));
        $this->app->instance(ClassBookingService::class, $bookings);

        app(MemberDeletionService::class)->deleteMember($member);

        // Their payments were already stopped, so the delete stands.
        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        // The place is left for staff to cancel on the roster.
        $this->assertSame('confirmed', ClassBooking::withoutGlobalScopes()->find($booking->id)->status);
    }

    #[Test]
    public function the_audit_log_never_copies_a_fingerprint_template_or_password(): void
    {
        $member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'date_of_birth' => '1990-05-01',
        ]);

        $created = $this->latestAuditFor($member, AuditLog::EVENT_CREATED);
        $this->assertArrayNotHasKey('password', $created->new_values);
        $this->assertSame($member->email, $created->new_values['email']);

        $member->forceFill(['biometric_template' => 'RAW-FINGERPRINT-TEMPLATE', 'has_biometric_enrolled' => true])->save();

        $updated = $this->latestAuditFor($member, AuditLog::EVENT_UPDATED);
        $stored = json_encode([$updated->old_values, $updated->new_values]);
        $this->assertStringNotContainsString('RAW-FINGERPRINT-TEMPLATE', $stored);
        // The row still says the fingerprint changed.
        $this->assertSame(AuditLog::HIDDEN_VALUE, $updated->new_values['biometric_template']);
        $this->assertArrayHasKey('has_biometric_enrolled', $updated->new_values);
        // Columns that did not change are no longer copied.
        $this->assertArrayNotHasKey('date_of_birth', $updated->new_values);
        $this->assertArrayNotHasKey('date_of_birth', $updated->old_values);
        $this->assertArrayNotHasKey('password', $updated->old_values);

        $member->delete();

        $deleted = $this->latestAuditFor($member, AuditLog::EVENT_DELETED);
        $stored = json_encode($deleted->old_values);
        $this->assertStringNotContainsString('RAW-FINGERPRINT-TEMPLATE', $stored);
        $this->assertArrayNotHasKey('password', $deleted->old_values);
        $this->assertArrayNotHasKey('biometric_template', $deleted->old_values);
    }

    #[Test]
    public function purging_a_member_removes_their_files_check_in_photos_and_copied_details(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $neighbour = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $photo = "member-photos/{$this->gym->id}/photo_1.jpg";
        $avatar = 'avatars/member.jpg';
        $document = "user-documents/{$member->id}/passport.pdf";
        $capture = "gyms/{$this->gym->id}/check-in-captures/2026/09/01/capture_1.jpg";
        $olderCapture = "webcam-captures/{$this->gym->id}/2025/12/01/capture_0.jpg";
        $failedPin = "gyms/{$this->gym->id}/check-in-captures/2026/09/01/capture_3.jpg";
        $otherCapture = "gyms/{$this->gym->id}/check-in-captures/2026/09/01/capture_2.jpg";

        foreach ([$photo, $document, $capture, $olderCapture, $failedPin, $otherCapture] as $path) {
            Storage::disk('local')->put($path, 'x');
        }
        Storage::disk('public')->put($avatar, 'x');

        DB::table('users')->where('id', $member->id)->update(['photo_path' => $photo, 'avatar_path' => $avatar]);

        UserDocument::query()->create([
            'user_id' => $member->id,
            'gym_id' => $this->gym->id,
            'name' => 'Passport',
            'type' => UserDocument::TYPE_IDENTITY,
            'path' => $document,
            'mime_type' => 'application/pdf',
            'size_bytes' => 1,
        ]);
        $memberCapture = $this->captureFor($member, $capture);
        $memberOlderCapture = $this->captureFor($member, $olderCapture);
        // A failed PIN may show someone else trying the member's PIN.
        $failedAttempt = $this->captureFor($member, $failedPin, 'failed_pin');
        $neighbourCapture = $this->captureFor($neighbour, $otherCapture);

        $member->forceFill(['medical_conditions' => ['Asthma']])->save();
        $aboutMember = $this->latestAuditFor($member, AuditLog::EVENT_UPDATED);

        $member->delete();
        DB::table('users')->where('id', $member->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $this->gym->id, 30);

        $this->assertSame(1, $counts['users'] ?? null);
        Storage::disk('local')->assertMissing($photo);
        Storage::disk('public')->assertMissing($avatar);
        Storage::disk('local')->assertMissing($document);
        Storage::disk('local')->assertMissing($capture);
        Storage::disk('local')->assertMissing($olderCapture);
        $this->assertNull(WebcamCapture::withoutGlobalScopes()->find($memberCapture->id));
        $this->assertNull(WebcamCapture::withoutGlobalScopes()->find($memberOlderCapture->id));

        // The failed attempt stays as the gym's evidence, no longer linked to the member.
        Storage::disk('local')->assertExists($failedPin);
        $this->assertNull(WebcamCapture::withoutGlobalScopes()->find($failedAttempt->id)?->user_id);
        $this->assertNotNull(WebcamCapture::withoutGlobalScopes()->find($failedAttempt->id));

        // Another member's check-in photos stay.
        Storage::disk('local')->assertExists($otherCapture);
        $this->assertNotNull(WebcamCapture::withoutGlobalScopes()->find($neighbourCapture->id));

        // The audit row stays, without the member's details.
        $aboutMember = AuditLog::withoutGlobalScopes()->find($aboutMember->id);
        $this->assertNotNull($aboutMember);
        $this->assertNull($aboutMember->old_values);
        $this->assertNull($aboutMember->new_values);
    }

    #[Test]
    public function software_admin_purge_removes_the_members_files_too(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $photo = "member-photos/{$this->gym->id}/photo_2.jpg";
        Storage::disk('local')->put($photo, 'x');
        DB::table('users')->where('id', $member->id)->update(['photo_path' => $photo]);
        $member->delete();

        $this->actingAs($this->admin)
            ->post(route('admin.users.purge-soft-deleted'))
            ->assertRedirect(route('admin.users.index'));

        $this->assertNull(User::withTrashed()->find($member->id));
        Storage::disk('local')->assertMissing($photo);
    }

    #[Test]
    public function purging_a_member_keeps_a_photo_another_member_still_uses(): void
    {
        Storage::fake('local');

        // A CSV import can give two members the same photo path, once with a
        // leading slash.
        $shared = "member-photos/{$this->gym->id}/imported.jpg";
        $sharedWithSlash = "member-photos/{$this->gym->id}/imported-2.jpg";
        Storage::disk('local')->put($shared, 'x');
        Storage::disk('local')->put($sharedWithSlash, 'x');

        $purged = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $alsoPurged = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $keeps = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $keepsToo = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        DB::table('users')->where('id', $purged->id)->update(['photo_path' => $shared]);
        DB::table('users')->where('id', $keeps->id)->update(['photo_path' => $shared]);
        DB::table('users')->where('id', $alsoPurged->id)->update(['photo_path' => $sharedWithSlash]);
        DB::table('users')->where('id', $keepsToo->id)->update(['photo_path' => '/'.$sharedWithSlash]);

        foreach ([$purged, $alsoPurged] as $member) {
            $member->delete();
            DB::table('users')->where('id', $member->id)->update(['deleted_at' => now()->subDays(60)]);
        }

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $this->gym->id, 30);

        $this->assertSame(2, $counts['users'] ?? null);
        Storage::disk('local')->assertExists($shared);
        Storage::disk('local')->assertExists($sharedWithSlash);
    }

    #[Test]
    public function purging_a_member_never_deletes_a_file_outside_their_own_folders(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $otherGym = Gym::factory()->create();

        // Files the private and public disks hold for this and other gyms,
        // at paths anyone can guess.
        $otherLogo = "gyms/{$otherGym->id}/logo-dark.png";
        $ownLogo = "gyms/{$this->gym->id}/logo-dark.png";
        $otherMemberPhoto = "member-photos/{$otherGym->id}/photo_9.jpg";
        $export = 'gdpr-exports/gdpr-export-1-1790000000.json';
        $otherCapture = "gyms/{$otherGym->id}/check-in-captures/2026/09/01/capture_9.jpg";
        $publicLogo = "gym-logos/{$otherGym->id}.png";

        foreach ([$otherLogo, $ownLogo, $otherMemberPhoto, $export, $otherCapture] as $path) {
            Storage::disk('local')->put($path, 'x');
        }
        Storage::disk('public')->put($publicLogo, 'x');

        // A CSV import stores whatever photo path the file gives.
        $pointsAtOtherLogo = $this->purgedMemberWith(['photo_path' => $otherLogo, 'avatar_path' => $publicLogo]);
        $pointsAtOwnLogo = $this->purgedMemberWith(['photo_path' => '/'.$ownLogo]);
        $pointsAtOtherMember = $this->purgedMemberWith(['photo_path' => $otherMemberPhoto]);

        UserDocument::query()->create([
            'user_id' => $pointsAtOwnLogo->id,
            'gym_id' => $this->gym->id,
            'name' => 'Export',
            'type' => UserDocument::TYPE_IDENTITY,
            'path' => $export,
            'mime_type' => 'application/json',
            'size_bytes' => 1,
        ]);
        $this->captureFor($pointsAtOtherMember, $otherCapture);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $this->gym->id, 1);

        $this->assertSame(3, $counts['users'] ?? null);
        Storage::disk('local')->assertExists($otherLogo);
        Storage::disk('local')->assertExists($ownLogo);
        Storage::disk('local')->assertExists($otherMemberPhoto);
        Storage::disk('local')->assertExists($export);
        Storage::disk('local')->assertExists($otherCapture);
        Storage::disk('public')->assertExists($publicLogo);
    }

    #[Test]
    public function purging_a_deleted_class_type_keeps_its_past_sessions_and_bookings(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $withHistory = GymClass::factory()->create(['gym_id' => $this->gym->id]);
        $pastSession = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $withHistory->id,
            'starts_at' => now()->subDays(90),
            'ends_at' => now()->subDays(90)->addHour(),
        ]);
        $attendance = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $pastSession->id,
            'user_id' => $member->id,
            'status' => 'attended',
        ]);

        $unused = GymClass::factory()->create(['gym_id' => $this->gym->id]);

        $onlyDeletedSessions = GymClass::factory()->create(['gym_id' => $this->gym->id]);
        $deletedSession = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $onlyDeletedSessions->id,
        ]);
        $deletedSession->delete();
        DB::table('class_schedules')->where('id', $deletedSession->id)->update(['deleted_at' => now()->subDays(60)]);

        foreach ([$withHistory, $unused, $onlyDeletedSessions] as $class) {
            $class->delete();
            DB::table('gym_classes')->where('id', $class->id)->update(['deleted_at' => now()->subDays(60)]);
        }

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $this->gym->id, 30);

        $this->assertSame(2, $counts['classes'] ?? null);
        $this->assertNull(GymClass::withTrashed()->withoutGlobalScopes()->find($unused->id));
        $this->assertNull(GymClass::withTrashed()->withoutGlobalScopes()->find($onlyDeletedSessions->id));

        $this->assertNotNull(GymClass::withTrashed()->withoutGlobalScopes()->find($withHistory->id));
        $this->assertDatabaseHas('class_schedules', ['id' => $pastSession->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('class_bookings', ['id' => $attendance->id, 'status' => 'attended']);
    }

    #[Test]
    public function the_repair_takes_secrets_out_of_audit_rows_already_written(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $updated = AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => [
                'email' => 'a@example.test',
                'date_of_birth' => '1990-05-01T00:00:00.000000Z',
                'is_active' => true,
                'password' => 'old-hash',
                'biometric_template' => null,
            ],
            'new_values' => [
                'email' => 'a@example.test',
                'date_of_birth' => '1990-05-01',
                'is_active' => 1,
                'password' => 'old-hash',
                'biometric_template' => 'RAW-FINGERPRINT-TEMPLATE',
            ],
        ]);
        $created = AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_CREATED,
            'new_values' => ['email' => 'a@example.test', 'password' => 'hash', 'pin_code' => 'enc'],
        ]);
        $aboutPurged = AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id + 1000,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => ['address' => '1 High Street'],
            'new_values' => ['address' => '2 High Street'],
        ]);
        $webhook = AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $this->gym->id,
            'event' => 'stripe.webhook',
            'new_values' => ['access_token' => 'kept as written'],
        ]);

        $migration = require base_path('database/migrations/2026_09_27_160000_take_member_secrets_out_of_audit_logs.php');
        $migration->up();
        // Running it again changes nothing.
        $migration->up();

        $updated = AuditLog::withoutGlobalScopes()->find($updated->id);
        $this->assertSame(['biometric_template' => AuditLog::HIDDEN_VALUE], $updated->new_values);
        $this->assertSame(['biometric_template' => AuditLog::HIDDEN_VALUE], $updated->old_values);

        $created = AuditLog::withoutGlobalScopes()->find($created->id);
        $this->assertSame(['email' => 'a@example.test'], $created->new_values);

        $aboutPurged = AuditLog::withoutGlobalScopes()->find($aboutPurged->id);
        $this->assertNull($aboutPurged->old_values);
        $this->assertNull($aboutPurged->new_values);

        // Rows the app wrote on purpose are not whole-row copies and are left alone.
        $this->assertSame(['access_token' => 'kept as written'], AuditLog::withoutGlobalScopes()->find($webhook->id)->new_values);
    }

    #[Test]
    public function the_repair_reads_a_date_written_in_the_gyms_timezone_as_unchanged(): void
    {
        $this->gym->forceFill(['timezone' => 'Europe/London'])->save();
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        // Saved during a London request in summer: the cast side is the
        // same date and time one hour earlier in UTC.
        $row = AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => [
                'date_of_birth' => '1990-04-30T23:00:00.000000Z',
                'last_login_at' => '2026-08-02T10:59:12.000000Z',
                'last_check_in_at' => '2026-08-02 09:00:00',
            ],
            'new_values' => [
                'date_of_birth' => '1990-05-01',
                'last_login_at' => '2026-08-02 11:59:12',
                // A real change of one hour, both sides written raw.
                'last_check_in_at' => '2026-08-02 10:00:00',
            ],
        ]);

        $migration = require base_path('database/migrations/2026_09_27_160000_take_member_secrets_out_of_audit_logs.php');
        $migration->up();

        $row = AuditLog::withoutGlobalScopes()->find($row->id);
        $this->assertSame(['last_check_in_at' => '2026-08-02 09:00:00'], $row->old_values);
        $this->assertSame(['last_check_in_at' => '2026-08-02 10:00:00'], $row->new_values);
    }

    #[Test]
    public function the_queued_repair_carries_on_from_where_the_last_run_stopped(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $rows = collect(range(1, 3))->map(fn (int $i) => AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => ['password' => "old-{$i}", 'email' => 'a@example.test'],
            'new_values' => ['password' => "new-{$i}", 'email' => 'a@example.test'],
        ]));
        $aboutPurged = AuditLog::query()->create([
            'gym_id' => $this->gym->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id + 1000,
            'event' => AuditLog::EVENT_UPDATED,
            'old_values' => ['address' => '1 High Street'],
            'new_values' => ['address' => '2 High Street'],
        ]);

        // One row a run: every run queues the next (the test queue runs them at once).
        RepairAuditLogSecretsJob::dispatch(0, 60, 1);

        foreach ($rows as $row) {
            $row = AuditLog::withoutGlobalScopes()->find($row->id);
            $this->assertSame(['password' => AuditLog::HIDDEN_VALUE], $row->old_values);
            $this->assertSame(['password' => AuditLog::HIDDEN_VALUE], $row->new_values);
        }
        $this->assertNull(AuditLog::withoutGlobalScopes()->find($aboutPurged->id)->new_values);

        // The same by hand, for a node whose queue is not running.
        $this->artisan('audit:hide-member-secrets', ['--after-id' => 0])
            ->expectsOutputToContain('Done.')
            ->assertSuccessful();
    }

    #[Test]
    public function the_repair_gives_back_places_deleted_members_still_hold(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $class = GymClass::factory()->create(['gym_id' => $this->gym->id]);
        $upcoming = ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $upcoming->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        // Deleted the old way, leaving the booking in place.
        DB::table('users')->where('id', $member->id)->update(['deleted_at' => now()->subDay()]);

        $migration = require base_path('database/migrations/2026_09_27_160100_give_back_class_places_held_by_deleted_members.php');
        $migration->up();
        $migration->up();

        $this->assertSame('cancelled', ClassBooking::withoutGlobalScopes()->find($booking->id)->status);
        $this->assertSame(0, (int) $upcoming->fresh()->booked_count);
    }

    #[Test]
    public function leftover_member_files_are_listed_then_deleted_on_request(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $inUse = "member-photos/{$this->gym->id}/in-use.jpg";
        $leftover = "member-photos/{$this->gym->id}/leftover.jpg";
        $justUploaded = "member-photos/{$this->gym->id}/just-uploaded.jpg";
        $document = 'user-documents/999999/passport.pdf';
        $avatar = 'avatars/leftover.jpg';

        foreach ([$inUse, $leftover, $justUploaded, $document] as $path) {
            Storage::disk('local')->put($path, 'x');
        }
        Storage::disk('public')->put($avatar, 'x');
        DB::table('users')->where('id', $member->id)->update(['photo_path' => $inUse]);

        $monthAgo = now()->subDays(30)->getTimestamp();
        foreach ([$inUse, $leftover, $document] as $path) {
            touch(Storage::disk('local')->path($path), $monthAgo);
        }
        touch(Storage::disk('public')->path($avatar), $monthAgo);

        $this->artisan('members:delete-leftover-files')->assertSuccessful();
        Storage::disk('local')->assertExists($leftover);

        $this->artisan('members:delete-leftover-files', ['--apply' => true])->assertSuccessful();

        Storage::disk('local')->assertMissing($leftover);
        Storage::disk('local')->assertMissing($document);
        Storage::disk('public')->assertMissing($avatar);
        Storage::disk('local')->assertExists($inUse);
        Storage::disk('local')->assertExists($justUploaded);
    }

    private function latestAuditFor(User $member, string $event): AuditLog
    {
        return AuditLog::withoutGlobalScopes()
            ->where('auditable_type', User::class)
            ->where('auditable_id', $member->id)
            ->where('event', $event)
            ->latest('id')
            ->firstOrFail();
    }

    private function captureFor(User $member, string $path, string $reason = 'security_check'): WebcamCapture
    {
        return WebcamCapture::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            's3_key' => $path,
            'local_path' => $path,
            'reason' => $reason,
            'captured_at' => now(),
            'reviewed' => false,
        ]);
    }

    /**
     * A member of this gym, deleted two days ago, with these columns set as
     * a CSV import would set them.
     *
     * @param  array<string, mixed>  $columns
     */
    private function purgedMemberWith(array $columns): User
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        DB::table('users')->where('id', $member->id)->update($columns + ['deleted_at' => now()->subDays(2)]);

        return $member;
    }

    /**
     * @return array{0: User, 1: Membership}
     */
    private function payingMember(): array
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'duration_days' => null,
            'is_active' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        return [$member, $membership];
    }

    private function directDebitFor(User $member): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_ADMIN_'.$member->id,
            'provider_mandate_id' => 'MD_ADMIN_'.$member->id,
            'provider_subscription_id' => 'SB_ADMIN_'.$member->id,
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
    }
}
