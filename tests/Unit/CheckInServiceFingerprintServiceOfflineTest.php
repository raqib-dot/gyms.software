<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Exceptions\BiometricException;
use App\Exceptions\CheckInException;
use App\Services\BiometricService;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class CheckInServiceFingerprintServiceOfflineTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_surfaces_a_service_offline_error_when_the_biometric_engine_returns_502(): void
    {
        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('isAvailable')->andReturn(true);
        $biometric->shouldReceive('identifyMember')
            ->andThrow(BiometricException::apiError('Bad Gateway', 502));

        $service = new CheckInService($biometric);

        $this->expectException(CheckInException::class);
        $this->expectExceptionCode(503);
        $this->expectExceptionMessage('Fingerprint service is offline');

        // Payload content is irrelevant here; identifyMember is mocked.
        $service->checkInByFingerprint(1, str_repeat('A', 120));
    }
}
