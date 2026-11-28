<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The PIN behind a kiosk tablet's hidden admin menu: the owner sets it on the
 * Terminals page, and a tablet asks its gym's site whether a PIN is right,
 * proving which gym it belongs to with its licence secret.
 */
class KioskAdminPinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.soft_maintenance_mode' => false]);
    }

    #[Test]
    public function a_linked_tablet_is_told_the_right_pin_is_right(): void
    {
        [$gym, $secret] = $this->linkedTablet();
        $this->setPin($gym, '4821');

        $this->verify($secret, '4821')->assertOk()->assertJson(['success' => true]);
    }

    #[Test]
    public function a_wrong_pin_is_refused_and_locks_the_tablet_out_after_five_tries(): void
    {
        [$gym, $secret] = $this->linkedTablet();
        $this->setPin($gym, '4821');

        for ($i = 0; $i < 5; $i++) {
            $this->verify($secret, '0000')->assertStatus(401)->assertJson(['error' => 'invalid_pin']);
        }

        $this->verify($secret, '4821')->assertStatus(429)->assertJson(['error' => 'locked_out']);
    }

    #[Test]
    public function a_gym_without_a_pin_says_so(): void
    {
        [, $secret] = $this->linkedTablet();

        $this->verify($secret, '4821')->assertStatus(409)->assertJson(['error' => 'no_pin']);
    }

    #[Test]
    public function a_tablet_without_a_live_secret_is_refused(): void
    {
        [$gym] = $this->linkedTablet();
        $this->setPin($gym, '4821');

        $this->verify('not-a-secret', '4821')->assertStatus(401)->assertJson(['error' => 'not_linked']);
        $this->postJson('/api/kiosk-app/admin-pin', ['pin' => '4821'])->assertStatus(401);
    }

    #[Test]
    public function one_gyms_pin_does_not_open_another_gyms_tablet(): void
    {
        [$gym] = $this->linkedTablet();
        $this->setPin($gym, '4821');
        [$otherGym, $otherSecret] = $this->linkedTablet();
        $this->setPin($otherGym, '9999');

        $this->verify($otherSecret, '4821')->assertStatus(401);
    }

    #[Test]
    public function the_pin_is_never_serialised_with_the_gym(): void
    {
        [$gym] = $this->linkedTablet();
        $this->setPin($gym, '4821');

        $this->assertArrayNotHasKey('kiosk_admin_pin_hash', $gym->fresh()->toArray());
    }

    #[Test]
    public function an_owner_sets_changes_and_removes_the_pin_on_the_terminals_page(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)
            ->put(route('settings.kiosk.admin-pin.update'), [
                'kiosk_admin_pin' => '4821',
                'kiosk_admin_pin_confirmation' => '4821',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertTrue(Hash::check('4821', (string) $gym->kiosk_admin_pin_hash));
        $this->assertNotNull($gym->kiosk_admin_pin_set_at);

        $this->actingAs($owner)
            ->put(route('settings.kiosk.admin-pin.update'), ['remove' => '1'])
            ->assertRedirect();

        $this->assertNull($gym->fresh()->kiosk_admin_pin_hash);
    }

    #[Test]
    public function a_signed_in_tablet_takes_a_changed_pin_straight_away(): void
    {
        $owner = $this->owner();
        $secret = (string) KioskLink::rotateForGym((int) $owner->gym_id, KioskLink::TYPE_CHECK_IN)->secret();

        $this->changePinOnTerminalsPage($owner, '4821');
        $this->verify($secret, '4821')->assertOk()->assertJson(['success' => true]);

        $this->changePinOnTerminalsPage($owner, '7305');
        $this->verify($secret, '7305')->assertOk()->assertJson(['success' => true]);
        $this->verify($secret, '4821')->assertStatus(401)->assertJson(['error' => 'invalid_pin']);
    }

    #[Test]
    public function changing_the_pin_lets_a_locked_out_tablet_in_with_the_new_one(): void
    {
        $owner = $this->owner();
        $secret = (string) KioskLink::rotateForGym((int) $owner->gym_id, KioskLink::TYPE_CHECK_IN)->secret();
        $this->changePinOnTerminalsPage($owner, '4821');

        for ($i = 0; $i < 5; $i++) {
            $this->verify($secret, '0000')->assertStatus(401);
        }
        $this->verify($secret, '4821')->assertStatus(429)->assertJson(['error' => 'locked_out']);

        $this->changePinOnTerminalsPage($owner, '7305');

        $this->verify($secret, '7305')->assertOk()->assertJson(['success' => true]);
    }

    #[Test]
    public function the_pin_must_be_four_to_eight_digits_typed_twice(): void
    {
        $owner = $this->owner();

        foreach ([['12', '12'], ['12ab', '12ab'], ['123456789', '123456789'], ['4821', '4822']] as [$pin, $again]) {
            $this->actingAs($owner)
                ->put(route('settings.kiosk.admin-pin.update'), [
                    'kiosk_admin_pin' => $pin,
                    'kiosk_admin_pin_confirmation' => $again,
                ])
                ->assertSessionHasErrors('kiosk_admin_pin');
        }

        $this->assertNull(Gym::query()->findOrFail($owner->gym_id)->kiosk_admin_pin_hash);
    }

    /**
     * @return array{0: Gym, 1: string}
     */
    private function linkedTablet(): array
    {
        $gym = Gym::factory()->subscribed()->create();
        $link = KioskLink::rotateForGym((int) $gym->id, KioskLink::TYPE_CHECK_IN);

        return [$gym, (string) $link->secret()];
    }

    private function setPin(Gym $gym, string $pin): void
    {
        $gym->forceFill(['kiosk_admin_pin_hash' => Hash::make($pin)])->save();
    }

    private function changePinOnTerminalsPage(User $owner, string $pin): void
    {
        $this->actingAs($owner)
            ->put(route('settings.kiosk.admin-pin.update'), [
                'kiosk_admin_pin' => $pin,
                'kiosk_admin_pin_confirmation' => $pin,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    private function verify(string $secret, string $pin)
    {
        return $this->withHeader('X-Kiosk-Secret', $secret)
            ->postJson('/api/kiosk-app/admin-pin', ['pin' => $pin]);
    }

    private function owner(): User
    {
        // The Terminals page sits behind the current-plan check, and a gym
        // with no package has no current plan, so the owner's gym needs one
        // or every PIN change is turned away before it is saved.
        $package = GymPackage::query()->create([
            'code' => 'kiosk-pin-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create(['gym_package_id' => $package->id]);

        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_OWNER,
        ]);
    }
}
