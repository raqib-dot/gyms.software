<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A kiosk token is the terminal's identity. Revoking or rotating a link has
 * to stop the old token at once, and the lookup must not depend on who else
 * happens to be signed in on the device.
 */
class KioskLinkRevocationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_revoked_link_no_longer_resolves_by_its_full_token(): void
    {
        $link = $this->kioskLink($this->kioskGym());
        $token = $link->token();

        $this->assertNotNull(KioskLink::resolveToken($token));

        $link->revoke();

        $this->assertNull(KioskLink::resolveToken($token));
        $this->get('/kiosk/'.$token.'?secret='.$link->secret())->assertNotFound();
        $this->getJson('/api/kiosk/'.$token.'/occupancy', ['X-Kiosk-Secret' => $link->secret()])->assertNotFound();
    }

    #[Test]
    public function rotating_a_link_kills_the_old_token_and_serves_the_new_one(): void
    {
        $gym = $this->kioskGym();
        $old = $this->kioskLink($gym);
        $oldToken = $old->token();

        $new = KioskLink::rotateForGym($gym->id, KioskLink::TYPE_CHECK_IN, $old->license_tier);

        $this->assertNull(KioskLink::resolveToken($oldToken));
        $this->assertTrue($new->is(KioskLink::resolveToken($new->token())));
    }

    #[Test]
    public function an_owner_of_another_gym_signed_in_on_the_device_still_reaches_the_terminal(): void
    {
        $link = $this->kioskLink($this->kioskGym());

        $otherGym = Gym::factory()->create(['gym_package_id' => null, 'subscription_status' => 'none', 'is_active' => false]);
        $otherOwner = User::factory()->create([
            'gym_id' => $otherGym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
        ]);

        $this->actingAs($otherOwner)
            ->get('/kiosk/'.$link->token().'?secret='.$link->secret())
            ->assertRedirect('/kiosk/'.$link->token());
    }

    private function kioskGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-revoke-'.str()->lower((string) str()->uuid()),
            'name' => 'Kiosk Revoke',
            'description' => 'Package with a kiosk',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 2,
            ],
        ]);

        return Gym::factory()->subscribed()->create(['gym_package_id' => $package->id]);
    }

    private function kioskLink(Gym $gym): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['enabled' => true],
        ]);
    }
}
