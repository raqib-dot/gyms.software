<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\CheckIn;
use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckInFailureReasonDisplayTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_displays_a_clear_message_for_ambiguous_fingerprint_failures(): void
    {
        $gym = Gym::factory()->create();

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'failed',
            'failure_reason' => 'fingerprint_ambiguous',
            'is_valid' => false,
        ]);

        $this->assertSame('Fingerprint matches multiple members', $checkIn->failure_reason_display);
    }

    #[Test]
    public function it_displays_a_clear_message_when_the_fingerprint_service_is_offline(): void
    {
        $gym = Gym::factory()->create();

        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'failed',
            'failure_reason' => 'fingerprint_service_offline',
            'is_valid' => false,
        ]);

        $this->assertSame('Fingerprint service offline', $checkIn->failure_reason_display);
    }
}
