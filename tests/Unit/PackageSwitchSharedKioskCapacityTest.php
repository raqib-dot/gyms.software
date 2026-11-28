<?php

namespace Tests\Unit;

use App\Http\Controllers\SubscriptionController;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\PackageAddonConfigService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PackageSwitchSharedKioskCapacityTest extends TestCase
{
    public static function capacityCases(): array
    {
        return [
            'extra kiosk permits POS without legacy POS' => ['basic', 1, null, 1, 1, 1, false, true],
            'check-in consumes shared extra capacity' => ['basic', 1, null, 1, 2, 1, false, false],
            'downgrade accounts for target check-in capacity' => ['basic', 1, null, 2, 3, 1, false, false],
            'finite included POS plus extra kiosk' => ['scale', 8, 1, 1, 8, 2, false, true],
            'finite included POS plus extra exhausted' => ['scale', 8, 1, 1, 9, 2, false, false],
            'legacy POS and extra capacity retained' => ['basic', 1, null, 1, 1, 2, true, true],
            'unlimited bundled POS remains unlimited' => ['scale', 8, null, 0, 8, 20, false, true],
        ];
    }

    #[DataProvider('capacityCases')]
    public function test_target_plan_uses_shared_capacity(string $code, int $nonPosLimit, ?int $posLimit, int $extras, int $nonPosUsed, int $posUsed, bool $legacyPos, bool $allowed): void
    {
        $package = new GymPackage([
            'code' => $code, 'is_active' => true, 'price' => 50,
            'features' => ['classes_enabled' => true],
            'limits' => ['kiosk_licenses' => $nonPosLimit, 'kiosk_pos_licenses' => $posLimit],
        ]);
        $gym = \Mockery::mock(Gym::class)->makePartial();
        $gym->shouldReceive('hasActivePackageAddon')->with(PackageAddonConfigService::POS)->andReturn($legacyPos);
        $gym->shouldReceive('extraKioskAddonQuantity')->andReturn($extras);
        $gym->shouldReceive('activeNonPosKioskLinksCount')->andReturn($nonPosUsed);
        $gym->shouldReceive('activePosTerminalUsageCount')->andReturn($posUsed);

        $controller = (new \ReflectionClass(SubscriptionController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'validatePackageChangeAgainstUsage');
        $result = $method->invoke($controller, $gym, $package);

        if ($allowed) {
            $this->assertNull($result);
        } else {
            $this->assertIsString($result);
            $this->assertStringContainsString('POS', $result);
        }
    }
}
