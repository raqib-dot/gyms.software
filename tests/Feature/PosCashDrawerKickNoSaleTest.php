<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PosCashMovement;
use App\Models\PosPrinter;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The drawer opens through the receipt printer, so the till asks the server
 * for a kick after a cash sale and after a drop or paid-out as well as for a
 * plain "open drawer". Only the last one is a no-sale. The others are already
 * on record and must not add a second, misleading row to the shift.
 */
class PosCashDrawerKickNoSaleTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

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
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->staff = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $printer = PosPrinter::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Counter printer',
            'purpose' => PosPrinter::PURPOSE_RECEIPT,
            'connection_type' => 'network',
            'address' => '192.168.1.50',
            'paper_size' => '80mm',
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
            'settings' => ['receipt_printer_id' => $printer->id],
        ]);

        PosRegisterSession::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $this->till->id,
            'opened_by_user_id' => $this->staff->id,
            'opened_at' => now(),
            'opening_float' => 0,
        ]);
    }

    #[Test]
    public function the_kick_after_a_cash_sale_opens_the_drawer_without_recording_a_no_sale(): void
    {
        $this->kick('cash_sale')->assertOk()->assertJsonPath('queued', true);

        $this->assertSame(1, $this->kickJobs()->count(), 'The drawer still has to open.');
        $this->assertSame(0, PosCashMovement::query()->count(), 'A cash sale is not a no-sale.');
        $this->assertNull($this->kickJobs()->first()->payload['pos_cash_movement_id']);
    }

    #[Test]
    public function a_drop_recorded_from_the_cash_drawer_screen_leaves_one_row_not_two(): void
    {
        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/cash-drawer/event', [
                'type' => 'drop',
                'amount' => '50.00',
                'reason' => 'Safe drop',
            ])
            ->assertOk();

        $this->kick('cash_event')->assertOk();

        $this->assertSame(1, $this->kickJobs()->count());
        $this->assertSame(
            [PosCashMovement::TYPE_DROP],
            PosCashMovement::query()->orderBy('id')->pluck('type')->all()
        );
    }

    #[Test]
    public function opening_the_drawer_by_hand_is_still_recorded_as_a_no_sale(): void
    {
        $this->kick('manual')->assertOk();
        $this->kick(null)->assertOk();

        $this->assertSame(2, $this->kickJobs()->count());
        $this->assertSame(
            2,
            PosCashMovement::query()->where('type', PosCashMovement::TYPE_NO_SALE)->count()
        );
        $this->assertNotNull($this->kickJobs()->first()->payload['pos_cash_movement_id']);
    }

    #[Test]
    public function a_drawer_the_till_app_opened_itself_is_recorded_without_a_second_kick(): void
    {
        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/devices/cash-drawer/open', [
                'reason' => 'manual',
                'opened_on_till' => true,
            ])
            ->assertOk()
            ->assertJsonPath('queued', false);

        $this->assertSame(0, $this->kickJobs()->count(), 'The drawer is already open.');
        $this->assertSame(
            1,
            PosCashMovement::query()->where('type', PosCashMovement::TYPE_NO_SALE)->count()
        );
    }

    #[Test]
    public function the_till_is_told_the_address_of_the_printer_it_prints_to(): void
    {
        $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/devices/status')
            ->assertOk()
            ->assertJsonPath('print_target.name', 'Counter printer')
            ->assertJsonPath('print_target.address', '192.168.1.50')
            ->assertJsonPath('print_target.paper_size', '80mm');
    }

    private function kick(?string $reason): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/devices/cash-drawer/open',
            $reason === null ? [] : ['reason' => $reason]
        );
    }

    private function kickJobs(): \Illuminate\Database\Eloquent\Builder
    {
        return PosPrintJob::query()->where('payload->kind', 'cash_drawer_kick')->orderBy('id');
    }
}
