<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A front desk account can only work a till it has been added to, and the till
 * form is where the owner adds it. Nothing used to write that list at all, so
 * front desk staff were told to ask the owner for something the owner had no
 * way to do.
 */
class PosTillStaffListTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private User $frontDesk;

    private KioskLink $posLink;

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
            'features' => ['epos' => true, 'kiosk' => true, 'kiosk_pos_enabled' => true],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->owner = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $this->frontDesk = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_front_desk',
            'name' => 'Priya Desk',
        ]);

        // The till is not in the menu: it opens from the POS terminal link.
        $this->posLink = KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_POS,
            'short_code' => KioskLink::generateUniqueShortCode(),
            'settings' => ['enabled' => true],
        ]);
    }

    /**
     * The front desk computer has the till open from its terminal link.
     */
    private function openTillFromLinkAs(User $staff): void
    {
        $this->actingAs($staff)
            ->get(route('pos.index', ['secret' => $this->posLink->secret()]))
            ->assertRedirect(route('pos.index'));
    }

    #[Test]
    public function the_owner_adds_front_desk_staff_when_creating_a_till_and_they_can_open_it(): void
    {
        $response = $this->saveTill(null, ['staff' => [
            ['user_id' => $this->frontDesk->id, 'can_discount' => true, 'can_refund' => false],
        ]])->assertStatus(201);

        $tillId = (int) $response->json('register.id');

        $this->assertDatabaseHas('pos_register_users', [
            'gym_id' => $this->gym->id,
            'pos_register_id' => $tillId,
            'user_id' => $this->frontDesk->id,
            'can_discount' => 1,
            'can_refund' => 0,
        ]);

        $response->assertJsonPath('payload.staff.0.id', $this->frontDesk->id);
        $response->assertJsonPath('payload.staff.0.name', 'Priya Desk');
        $response->assertJsonPath('payload.registers.0.staff.0.userId', $this->frontDesk->id);
        $response->assertJsonPath('payload.registers.0.staff.0.canDiscount', true);
        $response->assertJsonPath('payload.registers.0.staff.0.canRefund', false);

        // One till they are on, so /pos takes them straight to it.
        $this->openTillFromLinkAs($this->frontDesk);
        $this->get('/pos')
            ->assertRedirect(route('pos.register', ['register' => $tillId]));
    }

    #[Test]
    public function saving_a_till_changes_and_removes_staff(): void
    {
        $till = $this->till();
        $second = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_front_desk']);

        $this->saveTill($till, ['staff' => [
            ['user_id' => $this->frontDesk->id, 'can_discount' => false, 'can_refund' => false],
            ['user_id' => $second->id, 'can_discount' => false, 'can_refund' => false],
        ]])->assertOk();

        $this->saveTill($till, ['staff' => [
            ['user_id' => $second->id, 'can_discount' => true, 'can_refund' => true],
        ]])->assertOk();

        $this->assertDatabaseMissing('pos_register_users', [
            'pos_register_id' => $till->id,
            'user_id' => $this->frontDesk->id,
        ]);
        $this->assertDatabaseHas('pos_register_users', [
            'pos_register_id' => $till->id,
            'user_id' => $second->id,
            'can_discount' => 1,
            'can_refund' => 1,
        ]);
        $this->assertSame(1, PosRegisterUser::query()->withoutGlobalScopes()->where('pos_register_id', $till->id)->count());

        // Through the terminal link, so the refusal is the till's own, not the gate's.
        $this->openTillFromLinkAs($this->frontDesk);
        $this->get('/pos/registers/'.$till->id)->assertForbidden();

        $this->saveTill($till, ['staff' => []])->assertOk();
        $this->assertSame(0, PosRegisterUser::query()->withoutGlobalScopes()->where('pos_register_id', $till->id)->count());
    }

    #[Test]
    public function a_save_that_sends_no_staff_list_leaves_the_staff_alone(): void
    {
        $till = $this->till();

        PosRegisterUser::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $till->id,
            'user_id' => $this->frontDesk->id,
            'can_discount' => true,
            'can_refund' => false,
        ]);

        $this->saveTill($till, [])->assertOk();

        $this->assertDatabaseHas('pos_register_users', [
            'pos_register_id' => $till->id,
            'user_id' => $this->frontDesk->id,
            'can_discount' => 1,
        ]);
    }

    #[Test]
    public function only_this_gyms_front_desk_accounts_can_be_added(): void
    {
        $till = $this->till();

        $otherGym = Gym::factory()->create();
        $outsider = User::factory()->create(['gym_id' => $otherGym->id, 'role' => 'gym_front_desk']);
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        foreach ([$outsider, $member] as $user) {
            $this->saveTill($till, ['staff' => [['user_id' => $user->id]]])
                ->assertStatus(422)
                ->assertJsonValidationErrors('staff.0.user_id');
        }

        $this->saveTill($till, ['staff' => 'everyone'])->assertStatus(422);
        $this->saveTill($till, ['staff' => [['user_id' => ['a']]]])->assertStatus(422);

        $this->assertSame(0, PosRegisterUser::query()->withoutGlobalScopes()->count());
    }

    private function till(): PosRegister
    {
        return PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function saveTill(?PosRegister $till, array $extra): TestResponse
    {
        $url = $till === null ? '/pos/settings/registers' : '/pos/settings/registers/'.$till->id;

        return $this->actingAs($this->owner)->postJson($url, [
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
            'default_float' => 0,
            'stripe_terminal_reader_id' => null,
            'receipt_printer_id' => null,
            'enabled_payment_methods' => null,
        ] + $extra);
    }
}
