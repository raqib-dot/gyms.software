<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsFingerprintEnrollmentCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
    }

    public function test_cleanup_clears_fingerprints_left_on_deleted_users_and_reports_the_counts(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $enrolled = $this->enrolledMember($gym, 'enroll:'.$gym->id.':1');
        $removed = $this->enrolledMember($gym, 'enroll:'.$gym->id.':2');
        $this->softDeleteKeepingFingerprint($removed);

        $otherGym = Gym::factory()->create();
        $otherGymRemoved = $this->enrolledMember($otherGym, 'enroll:'.$otherGym->id.':3');
        $this->softDeleteKeepingFingerprint($otherGymRemoved);

        $response = $this->actingAs($owner)
            ->from(route('settings.database-cleanup'))
            ->post(route('settings.database-cleanup.biometric'));

        $response->assertRedirect(route('settings.database-cleanup'));
        $response->assertSessionHas('success', 'Fingerprint enrollments cleanup complete — removed 1 stale enrollment(s). Remaining enrollments: 1.');

        $this->assertDatabaseHas('users', [
            'id' => $removed->id,
            'biometric_template' => null,
            'fingerprint_id' => null,
            'fingerprint_enrolled_at' => null,
            'has_biometric_enrolled' => 0,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $enrolled->id,
            'fingerprint_id' => 'enroll:'.$gym->id.':1',
            'has_biometric_enrolled' => 1,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $otherGymRemoved->id,
            'fingerprint_id' => 'enroll:'.$otherGym->id.':3',
        ]);
    }

    public function test_reset_clears_every_fingerprint_in_the_gym_and_reports_how_many(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $first = $this->enrolledMember($gym, 'enroll:'.$gym->id.':1');
        $second = $this->enrolledMember($gym, 'enroll:'.$gym->id.':2');
        $removed = $this->enrolledMember($gym, 'enroll:'.$gym->id.':3');
        $this->softDeleteKeepingFingerprint($removed);

        $otherGym = Gym::factory()->create();
        $otherGymMember = $this->enrolledMember($otherGym, 'enroll:'.$otherGym->id.':4');

        $response = $this->actingAs($owner)
            ->from(route('settings.database-cleanup'))
            ->post(route('settings.database-cleanup.biometric.reset'));

        $response->assertRedirect(route('settings.database-cleanup'));
        $response->assertSessionHas('success', 'Fingerprint enrollments reset complete — cleared 3 enrollment(s) for this gym.');

        foreach ([$first, $second, $removed] as $user) {
            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'biometric_template' => null,
                'fingerprint_id' => null,
                'has_biometric_enrolled' => 0,
            ]);
        }
        $this->assertDatabaseHas('users', [
            'id' => $otherGymMember->id,
            'fingerprint_id' => 'enroll:'.$otherGym->id.':4',
        ]);
    }

    private function enrolledMember(Gym $gym, string $fingerprintId): User
    {
        return User::factory()->member()->create([
            'gym_id' => $gym->id,
            'has_biometric_enrolled' => true,
            'fingerprint_id' => $fingerprintId,
            'fingerprint_enrolled_at' => now(),
            'biometric_template' => base64_encode(str_repeat('A', 200)),
        ]);
    }

    /**
     * A row removed without the model's delete hook (a sync from another node,
     * or a delete from before the hook existed) still carries its fingerprint.
     */
    private function softDeleteKeepingFingerprint(User $user): void
    {
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => now()]);
    }
}
