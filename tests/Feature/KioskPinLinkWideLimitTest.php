<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Support\Settings\GymAccessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The per-terminal PIN limit is keyed on the X-Terminal-Id header, which the
 * caller chooses. A fresh header on every request used to mean unlimited
 * guesses at 5-digit PINs. A link-wide limit now stops that.
 */
class KioskPinLinkWideLimitTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function changing_the_terminal_header_does_not_get_around_the_pin_lockout(): void
    {
        [$gym, $link] = $this->kiosk();
        $max = GymAccessRules::pinMaxAttempts($gym);
        $allowance = $max * 5;

        for ($i = 0; $i < $allowance; $i++) {
            $status = $this->postJson('/api/kiosk/' . $link->token() . '/check-in/pin', ['pin' => '99999'], [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'terminal-' . $i,
            ])->getStatusCode();

            $this->assertNotSame(429, $status, "Locked out early, on attempt {$i}.");
        }

        $this->postJson('/api/kiosk/' . $link->token() . '/check-in/pin', ['pin' => '99999'], [
            'X-Kiosk-Secret' => (string) $link->secret(),
            'X-Terminal-Id' => 'yet-another-terminal',
        ])->assertStatus(429);
    }

    #[Test]
    public function one_terminal_is_still_locked_out_at_the_gyms_own_limit(): void
    {
        [$gym, $link] = $this->kiosk();
        $max = GymAccessRules::pinMaxAttempts($gym);

        for ($i = 0; $i < $max; $i++) {
            $this->postJson('/api/kiosk/' . $link->token() . '/check-in/pin', ['pin' => '99999'], [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'front-desk',
            ]);
        }

        $this->postJson('/api/kiosk/' . $link->token() . '/check-in/pin', ['pin' => '99999'], [
            'X-Kiosk-Secret' => (string) $link->secret(),
            'X-Terminal-Id' => 'front-desk',
        ])->assertStatus(429);
    }

    /**
     * @return array{0: Gym, 1: KioskLink}
     */
    private function kiosk(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pin-limit-' . str()->lower((string) str()->uuid()),
            'name' => 'Pin Limit',
            'description' => 'Package with a kiosk',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => ['kiosk_signin_register_enabled' => true],
            'limits' => ['kiosk_signin_register_licenses' => 2],
        ]);

        $gym = Gym::factory()->subscribed()->create(['gym_package_id' => $package->id]);
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['enabled' => true],
        ]);

        return [$gym, $link];
    }
}
