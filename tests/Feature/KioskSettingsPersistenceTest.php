<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskSettingsPersistenceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function kiosk_settings_persist_and_disabling_kiosk_blocks_kiosk_routes(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Kiosk settings package',
            'description' => 'Kiosk settings package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signout_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $resp = $this->put(route('settings.kiosk.update'), [
            'enabled' => '0',
            'allow_guest_checkin' => '1',
            'require_waiver' => '1',
            'show_feedback_prompt' => '1',
            'registration_require_email_otp' => '1',
            'registration_collect_fingerprint' => '0',
            'idle_timeout' => 60,
            'theme' => 'dark',
            'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
        ]);

        $resp->assertRedirect();

        $gym->refresh();

        $this->assertIsArray($gym->kiosk_settings);
        $this->assertFalse((bool) ($gym->kiosk_settings['enabled'] ?? true));
        $this->assertTrue((bool) ($gym->kiosk_settings['registration_require_email_otp'] ?? false));
        $this->assertFalse((bool) ($gym->kiosk_settings['registration_collect_fingerprint'] ?? true));

        // Create a check-in kiosk token and verify the kiosk route is blocked.
        KioskLink::rotateForGym((int) $gym->id, KioskLink::TYPE_CHECK_IN, (int) $owner->id);
        $token = KioskLink::activeForGym((int) $gym->id, KioskLink::TYPE_CHECK_IN)?->token();
        $this->assertNotEmpty($token);

        $this->get(route('kiosk.index', ['token' => $token]))
            ->assertForbidden();
    }
}
