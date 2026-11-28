<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Services\BiometricService;
use App\Exceptions\BiometricException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BiometricServiceTest extends TestCase
{
    use RefreshDatabase;

    private function callProtected(BiometricService $service, string $method, array $args = [])
    {
        $reflection = new \ReflectionClass($service);
        $m = $reflection->getMethod($method);
        $m->setAccessible(true);

        return $m->invokeArgs($service, $args);
    }

    private function makeCsvTemplate(int $count, ?int $overrideLast = null): string
    {
        $bytes = [];
        for ($i = 0; $i < $count; $i++) {
            $bytes[] = $i % 256;
        }

        if ($overrideLast !== null && $count > 0) {
            $bytes[$count - 1] = $overrideLast;
        }

        return implode(',', $bytes);
    }

    #[Test]
    public function it_validates_fingerprint_data()
    {
        $service = new BiometricService();

        // Valid base64 (must be long enough to satisfy service validation)
        $validBase64 = base64_encode(str_repeat('A', 200));
        $this->assertNull($this->callProtected($service, 'validateFingerprintData', [$validBase64]));

        // Valid CSV bytes (must have enough bytes to satisfy service validation)
        $validCsv = $this->makeCsvTemplate(200);
        $this->assertNull($this->callProtected($service, 'validateFingerprintData', [$validCsv]));

        // Empty data
        $this->expectException(BiometricException::class);
        $this->callProtected($service, 'validateFingerprintData', ['']);
    }

    #[Test]
    public function it_chooses_best_enrollment_template()
    {
        $service = new BiometricService();

        $t1 = $this->makeCsvTemplate(200);
        $t2 = $t1; // Identical
        $t3 = $this->makeCsvTemplate(200, 99); // Slightly different

        $templates = [
            $t1,
            $t2,
            $t3,
        ];

        $best = $service->chooseEnrollmentTemplate($templates);

        $this->assertEquals($t1, $best);
    }

    #[Test]
    public function it_calculates_match_score()
    {
        $service = new BiometricService();

        $t = $this->makeCsvTemplate(200);
        $score = $this->callProtected($service, 'matchScore', [$t, $t]);

        $this->assertEquals(1.0, $score);
    }

    #[Test]
    public function it_converts_template_to_bytes()
    {
        $service = new BiometricService();

        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('templateToBytes');
        $method->setAccessible(true);

        $bytes = $method->invoke($service, '1,2,255');

        $this->assertEquals([1, 2, 255], $bytes);
    }

    #[Test]
    public function it_handles_base64_templates()
    {
        $service = new BiometricService();

        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('templateToBytes');
        $method->setAccessible(true);

        $bytes = $method->invoke($service, base64_encode('test'));

        $this->assertIsArray($bytes);
        $this->assertNotEmpty($bytes);
    }

    #[Test]
    public function it_checks_service_availability()
    {
        $service = new BiometricService();

        $this->assertTrue($service->isAvailable());
    }

    #[Test]
    public function it_allows_the_fingerprint_engine_to_apply_its_match_threshold_and_margin()
    {
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.7);
        config()->set('services.biometric.match_margin', 0.05);

        $gym = \App\Models\Gym::factory()->create();
        $member = \App\Models\User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'fingerprint_id' => 'enroll:' . $gym->id . ':1',
            'biometric_template' => base64_encode(str_repeat('A', 200)),
        ]);
        $probe = base64_encode(str_repeat('B', 200));

        Http::fake([
            'https://bio.example.test/identify' => Http::response([
                'identified' => false,
                'best_user_id' => $member->id,
                'match_score' => 0.91,
                'second_best_score' => 0.0,
                'threshold' => 0.92,
                'margin' => 0.08,
            ]),
        ]);

        $service = new BiometricService();

        $this->assertNull($service->identifyMember((int) $gym->id, $probe));

        Http::assertSent(function (HttpRequest $request): bool {
            $payload = $request->data();

            return $request->url() === 'https://bio.example.test/identify'
                && array_key_exists('candidates', $payload)
                && ! array_key_exists('threshold', $payload)
                && ! array_key_exists('margin', $payload);
        });

        $this->assertSame(0.92, $service->lastIdentificationResult()['threshold']);
        $this->assertSame(0.08, $service->lastIdentificationResult()['margin']);
    }

    #[Test]
    public function it_rejects_mixed_finger_enrollment_using_the_engine_threshold_margin_floor()
    {
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.92);
        config()->set('services.biometric.match_margin', 0.08);

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $differentFinger = base64_encode(str_repeat('B', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::response([
                'verified' => false,
                'match_score' => 0.83,
                'threshold' => 0.92,
                'margin' => 0.08,
            ]),
        ]);

        $service = new BiometricService();

        try {
            $service->validateEnrollmentConsistency([$reference, $differentFinger], (int) $gym->id);
            $this->fail('Expected the mismatched scan to be rejected.');
        } catch (BiometricException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('required 0.84', $e->getMessage());
        }

        Http::assertSent(function (HttpRequest $request): bool {
            $payload = $request->data();

            return $request->url() === 'https://bio.example.test/verify'
                && ! array_key_exists('threshold', $payload)
                && ! array_key_exists('margin', $payload);
        });
    }

    #[Test]
    public function it_prefers_the_engine_threshold_over_the_nodes_own_config()
    {
        // A node left on the old 0.7 / 0.05 pair floors at 0.65 and would wave through
        // a scan the engine itself scores below its bar. The engine's numbers win.
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.7);
        config()->set('services.biometric.match_margin', 0.05);

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $differentFinger = base64_encode(str_repeat('B', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::response([
                'verified' => false,
                'match_score' => 0.70,
                'threshold' => 0.92,
                'margin' => 0.08,
            ]),
        ]);

        $service = new BiometricService();

        try {
            $service->validateEnrollmentConsistency([$reference, $differentFinger], (int) $gym->id);
            $this->fail('Expected the engine floor of 0.84 to reject a 0.70 score.');
        } catch (BiometricException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('required 0.84', $e->getMessage());
        }
    }

    #[Test]
    public function it_accepts_a_scan_that_clears_the_floor_but_not_the_threshold()
    {
        // The margin exists so a genuine recapture scoring a little under the verify
        // threshold still enrolls. Comparing against the threshold itself would
        // reject 0.85 here, and no other test would notice.
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.92);
        config()->set('services.biometric.match_margin', 0.08);

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $sameFinger = base64_encode(str_repeat('A', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::response([
                'verified' => false,
                'match_score' => 0.85,
                'threshold' => 0.92,
                'margin' => 0.08,
            ]),
        ]);

        $service = new BiometricService();

        $service->validateEnrollmentConsistency([$reference, $sameFinger], (int) $gym->id);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://bio.example.test/verify'
                && ! array_key_exists('threshold', $request->data());
        });
    }

    #[Test]
    public function it_checks_every_scan_against_the_reference_not_just_the_second()
    {
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.92);
        config()->set('services.biometric.match_margin', 0.08);

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $second = base64_encode(str_repeat('B', 200));
        $third = base64_encode(str_repeat('C', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::sequence()
                ->push(['verified' => true, 'match_score' => 0.95, 'threshold' => 0.92, 'margin' => 0.08])
                ->push(['verified' => false, 'match_score' => 0.40, 'threshold' => 0.92, 'margin' => 0.08]),
        ]);

        $service = new BiometricService();

        try {
            $service->validateEnrollmentConsistency([$reference, $second, $third], (int) $gym->id);
            $this->fail('Expected the third scan to be rejected.');
        } catch (BiometricException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('Scan 3', $e->getMessage());
        }
    }

    #[Test]
    public function it_ignores_an_engine_threshold_that_would_disable_the_check()
    {
        // A zeroed or garbled engine value must not floor the check at 0.0 and let a
        // second finger through. Fall back to config rather than accept anything.
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.92);
        config()->set('services.biometric.match_margin', 0.08);

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $differentFinger = base64_encode(str_repeat('B', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::response([
                'verified' => true,
                'match_score' => 0.10,
                'threshold' => 0,
                'margin' => 0,
            ]),
        ]);

        $service = new BiometricService();

        try {
            $service->validateEnrollmentConsistency([$reference, $differentFinger], (int) $gym->id);
            $this->fail('Expected a zero engine threshold to be ignored in favour of config.');
        } catch (BiometricException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('required 0.84', $e->getMessage());
        }
    }

    #[Test]
    public function it_falls_back_to_config_when_the_engine_reports_no_threshold()
    {
        // Engines older than the margin-reporting change answer with a score only.
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');
        config()->set('services.biometric.match_threshold', 0.92);
        config()->set('services.biometric.match_margin', 0.08);

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $differentFinger = base64_encode(str_repeat('B', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::response([
                'verified' => false,
                'match_score' => 0.83,
            ]),
        ]);

        $service = new BiometricService();

        try {
            $service->validateEnrollmentConsistency([$reference, $differentFinger], (int) $gym->id);
            $this->fail('Expected the config floor of 0.84 to reject a 0.83 score.');
        } catch (BiometricException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('required 0.84', $e->getMessage());
        }
    }

    #[Test]
    public function it_fails_closed_when_enrollment_consistency_engine_check_fails()
    {
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');

        $gym = \App\Models\Gym::factory()->create();
        $reference = base64_encode(str_repeat('A', 200));
        $probe = base64_encode(str_repeat('A', 200));

        Http::fake([
            'https://bio.example.test/verify' => Http::response([
                'success' => false,
                'error' => 'engine unavailable',
            ], 503),
        ]);

        $service = new BiometricService();

        $this->expectException(BiometricException::class);
        $this->expectExceptionCode(503);

        $service->validateEnrollmentConsistency([$reference, $probe], (int) $gym->id);
    }

    #[Test]
    public function it_gets_enrollment_stats()
    {
        $gym = \App\Models\Gym::factory()->create();
        \App\Models\User::factory()->count(5)->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        // Enroll 2 members
        \App\Models\User::where('gym_id', $gym->id)->limit(2)->update([
            'fingerprint_id' => 'test_id',
        ]);

        $service = new BiometricService();
        $stats = $service->getEnrollmentStats($gym->id);

        $this->assertEquals(5, $stats['total_members']);
        $this->assertEquals(2, $stats['enrolled_members']);
        $this->assertEquals(40.0, $stats['enrollment_rate']);
    }

    #[Test]
    public function it_gets_members_needing_enrollment()
    {
        $gym = \App\Models\Gym::factory()->create();
        \App\Models\User::factory()->count(3)->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $service = new BiometricService();
        $members = $service->getMembersNeedingEnrollment($gym->id, 2);

        $this->assertCount(2, $members);
    }

    #[Test]
    public function it_blocks_duplicate_fingerprint_enrollment_with_engine_matching()
    {
        config()->set('services.biometric.url', 'https://bio.example.test');
        config()->set('services.biometric.api_key', 'engine-key');

        $gym = \App\Models\Gym::factory()->create();
        $service = new BiometricService();

        $template = base64_encode(str_repeat('A', 200));

        $u1 = \App\Models\User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);
        $service->enrollFingerprint($u1, $template);

        Http::fake([
            'https://bio.example.test/identify' => Http::response([
                'identified' => true,
                'user_id' => $u1->id,
                'best_user_id' => $u1->id,
                'match_score' => 1.0,
                'second_best_score' => 0.0,
                'threshold' => 0.95,
                'margin' => 0.08,
            ]),
        ]);

        $u2 = \App\Models\User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);

        $this->expectException(BiometricException::class);
        $service->enrollFingerprint($u2, $template);
    }

    #[Test]
    public function it_handles_empty_template_array()
    {
        $service = new BiometricService();

        $this->expectException(BiometricException::class);
        $service->chooseEnrollmentTemplate([]);
    }

    #[Test]
    public function it_validates_fingerprint_data_size()
    {
        $service = new BiometricService();

        // Too small CSV
        $this->expectException(BiometricException::class);
        $this->callProtected($service, 'validateFingerprintData', ['1,2,3']);

        // Too small base64
        $this->expectException(BiometricException::class);
        $this->callProtected($service, 'validateFingerprintData', ['Hi']);
    }

    #[Test]
    public function it_handles_invalid_csv_bytes()
    {
        $service = new BiometricService();

        $this->expectException(BiometricException::class);
        $this->callProtected($service, 'validateFingerprintData', ['1,2,abc,4']);
    }

    #[Test]
    public function it_handles_out_of_range_bytes()
    {
        $service = new BiometricService();

        $this->expectException(BiometricException::class);
        $this->callProtected($service, 'validateFingerprintData', ['1,2,300,4']);
    }
}
