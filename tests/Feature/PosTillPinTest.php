<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\PosRegisterUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staff can set their own till PIN, so a shift can be opened and a manager
 * can approve at the counter.
 *
 * Nothing in the app used to set users.till_pin_hash. Every shift sign-on
 * answered "no till PIN yet" and every manager approval "that PIN does not
 * belong to a manager here", for every gym.
 */
class PosTillPinTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private PosRegister $till;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function a_cashier_sets_a_till_pin_and_opens_a_shift_with_it(): void
    {
        $cashier = $this->cashier();

        $this->openShift($cashier, '4826')
            ->assertStatus(403)
            ->assertJson(['error' => 'no_pin'])
            ->assertJsonPath('message', 'You do not have a till PIN yet. Set one on your profile page, then try again.');

        $this->setPin($cashier, '4826')
            ->assertRedirect(route('profile.index').'#till-pin')
            ->assertSessionHasNoErrors();

        $cashier->refresh();
        $this->assertNotNull($cashier->till_pin_set_at);
        $this->assertTrue(Hash::check('4826', (string) $cashier->till_pin_hash));

        $this->openShift($cashier, '4826')->assertOk()->assertJson(['ok' => true]);

        $this->assertTrue(
            PosRegisterSession::query()->where('pos_register_id', $this->till->id)->whereNull('closed_at')->exists(),
            'Signing on with the PIN did not open a shift.'
        );
    }

    #[Test]
    public function a_manager_sets_a_pin_and_it_approves_at_the_till(): void
    {
        $manager = $this->manager();
        $cashier = $this->cashier();

        $this->setPin($manager, '5937')->assertSessionHasNoErrors();

        $this->actingAs($cashier)
            ->postJson('/pos/register/'.$this->till->id.'/manager-override', [
                'pin' => '5937',
                'reason' => 'Refund at the counter',
                'context' => ['scope' => 'refund'],
            ])
            ->assertOk()
            ->assertJsonPath('approver.id', $manager->id);
    }

    #[Test]
    public function the_account_password_is_needed_to_set_a_pin(): void
    {
        $cashier = $this->cashier();

        $this->setPin($cashier, '4826', 'not-my-password')
            ->assertSessionHasErrors(['till_pin_password'], null, 'tillPin');

        $this->assertNull($cashier->fresh()->till_pin_hash);
    }

    #[Test]
    public function a_password_sent_as_a_list_is_refused_like_a_missing_one(): void
    {
        $cashier = $this->cashier();

        $this->actingAs($cashier)->put(route('profile.till-pin'), [
            'till_pin_password' => ['password'],
            'till_pin' => '4826',
            'till_pin_confirmation' => '4826',
        ])->assertSessionHasErrors(['till_pin_password'], null, 'tillPin');

        $this->assertSame('Enter your account password.', session('errors')->getBag('tillPin')->first('till_pin_password'));
        $this->assertNull($cashier->fresh()->till_pin_hash);
    }

    #[Test]
    public function a_pin_that_is_not_four_to_six_numbers_or_is_easy_to_guess_is_refused(): void
    {
        $cashier = $this->cashier();

        foreach (['123', '1234567', '12a4', '1111', '1234', '654321'] as $pin) {
            $this->setPin($cashier, $pin)->assertSessionHasErrors(['till_pin'], null, 'tillPin');
        }

        $this->actingAs($cashier)->put(route('profile.till-pin'), [
            'till_pin_password' => 'password',
            'till_pin' => '4826',
            'till_pin_confirmation' => '4827',
        ])->assertSessionHasErrors(['till_pin'], null, 'tillPin');

        $this->assertNull($cashier->fresh()->till_pin_hash);
    }

    #[Test]
    public function a_manager_cannot_take_a_pin_another_manager_already_uses(): void
    {
        $first = $this->manager();
        $second = $this->manager();

        $this->setPin($first, '5937')->assertSessionHasNoErrors();
        $this->setPin($second, '5937')->assertSessionHasErrors(['till_pin'], null, 'tillPin');

        $this->assertNull($second->fresh()->till_pin_hash);
    }

    #[Test]
    public function a_manager_cannot_keep_trying_pins_to_find_a_colleagues(): void
    {
        $first = $this->manager();
        $second = $this->manager();

        $this->setPin($first, '5937')->assertSessionHasNoErrors();

        // Somebody working through PINs one by one mostly gets ordinary
        // saves. Those use up the day's allowance too, not only the one that
        // turns out to be a colleague's.
        foreach (['8264', '3719', '6042', '2958', '7351'] as $pin) {
            $this->setPin($second, $pin)->assertSessionHasNoErrors();
        }

        // The colleague's PIN is not checked any more today, so the answer
        // gives nothing away.
        $this->setPin($second, '5937')->assertSessionHasErrors(['till_pin'], null, 'tillPin');
        $this->assertSame(
            'You have changed your till PIN too many times today. Try again tomorrow.',
            session('errors')->getBag('tillPin')->first('till_pin')
        );
        $this->assertTrue(Hash::check('7351', (string) $second->fresh()->till_pin_hash));
        $this->assertSame(0, $this->clashesFor($second));

        // The next day the form answers again, a clash counts as one of the
        // day's saves, and it goes on the audit trail for the owner.
        $this->travel(25)->hours();

        $this->setPin($second, '5937')->assertSessionHasErrors(['till_pin'], null, 'tillPin');
        $this->assertSame('Pick a different PIN.', session('errors')->getBag('tillPin')->first('till_pin'));
        $this->assertSame(1, $this->clashesFor($second));

        foreach (['4082', '9163', '2750', '6481'] as $pin) {
            $this->setPin($second, $pin)->assertSessionHasNoErrors();
        }
        $this->setPin($second, '3917')->assertSessionHasErrors(['till_pin'], null, 'tillPin');
        $this->assertTrue(Hash::check('6481', (string) $second->fresh()->till_pin_hash));

        // A cashier's PIN never approves anything, so they are not held back.
        $cashier = $this->cashier();
        foreach (['5937', '8264', '3719', '6042', '2958', '7351'] as $pin) {
            $this->setPin($cashier, $pin)->assertSessionHasNoErrors();
        }
    }

    #[Test]
    public function two_managers_on_one_pin_cannot_approve(): void
    {
        // Set directly, the way PINs could clash before the profile check.
        foreach ([$this->manager(), $this->manager()] as $manager) {
            $manager->forceFill(['till_pin_hash' => Hash::make('5937')])->save();
        }

        $this->actingAs($this->cashier())
            ->postJson('/pos/register/'.$this->till->id.'/manager-override', [
                'pin' => '5937',
                'context' => ['scope' => 'refund'],
            ])
            ->assertStatus(409)
            ->assertJson(['error' => 'shared_pin']);
    }

    #[Test]
    public function a_member_cannot_set_a_till_pin(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $response = $this->actingAs($member)->put(route('profile.till-pin'), [
            'till_pin_password' => 'password',
            'till_pin' => '4826',
            'till_pin_confirmation' => '4826',
        ]);

        $this->assertContains($response->getStatusCode(), [302, 403]);
        $this->assertNull($member->fresh()->till_pin_hash);
    }

    #[Test]
    public function the_pin_hash_never_goes_out_in_json(): void
    {
        $cashier = $this->cashier();
        $cashier->forceFill(['till_pin_hash' => Hash::make('4826')])->save();

        $this->assertArrayNotHasKey('till_pin_hash', $cashier->fresh()->toArray());
    }

    #[Test]
    public function the_profile_page_offers_the_till_pin_form_to_till_staff(): void
    {
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->get(route('profile.index'))
            ->assertOk()
            ->assertSee('Till PIN')
            ->assertSee('You do not have a till PIN yet.')
            ->assertSee(route('profile.till-pin'), false);
    }

    // Helpers.

    private function cashier(): User
    {
        $cashier = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
            'is_active' => true,
        ]);

        PosRegisterUser::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $this->till->id,
            'user_id' => $cashier->id,
            'can_discount' => false,
            'can_refund' => false,
        ]);

        return $cashier;
    }

    private function manager(): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_MANAGER,
            'is_active' => true,
        ]);
    }

    private function clashesFor(User $user): int
    {
        return \App\Models\AuditLog::query()->withoutGlobalScopes()
            ->where('event', 'till_pin_clash')
            ->where('user_id', $user->id)
            ->count();
    }

    private function setPin(User $user, string $pin, string $password = 'password'): TestResponse
    {
        return $this->actingAs($user)->put(route('profile.till-pin'), [
            'till_pin_password' => $password,
            'till_pin' => $pin,
            'till_pin_confirmation' => $pin,
        ]);
    }

    private function openShift(User $user, string $pin): TestResponse
    {
        return $this->actingAs($user)->postJson('/pos/register/'.$this->till->id.'/shift/authenticate', [
            'pin' => $pin,
            'mode' => 'open',
            'opening_float' => 50,
        ]);
    }
}
