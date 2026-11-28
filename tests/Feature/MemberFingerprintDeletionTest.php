<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberFingerprintDeletionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function fingerprint_data_is_cleared_when_a_member_is_deleted(): void
    {
        $gym = Gym::factory()->create();

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'has_biometric_enrolled' => true,
            'fingerprint_id' => 'enroll:' . $gym->id . ':123',
            'fingerprint_enrolled_at' => now(),
            'biometric_template' => base64_encode(str_repeat('A', 200)),
        ]);

        $member->delete();

        $this->assertSoftDeleted('users', [
            'id' => $member->id,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'biometric_template' => null,
            'fingerprint_id' => null,
            'fingerprint_enrolled_at' => null,
            'has_biometric_enrolled' => 0,
        ]);
    }
}
