<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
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
 * The Device hub on the till lets whoever is working it take a printer off
 * the list. The till that printed to it is pointed at none, a printer with
 * receipts still waiting is kept, and another gym's printer is out of reach.
 */
class PosDeviceHubRemovePrinterTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

    private PosPrinter $printer;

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

        $this->printer = $this->makePrinter($this->gym, 'Counter printer', '192.168.1.90');
        $this->till = $this->makeTill($this->printer);
    }

    #[Test]
    public function the_till_can_take_a_printer_off_the_list_and_is_pointed_at_none(): void
    {
        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/devices/printer/'.$this->printer->id.'/delete')
            ->assertOk()
            ->assertJsonPath('message', 'Printer removed.');

        $this->assertDatabaseMissing('pos_printers', ['id' => $this->printer->id]);

        $till = PosRegister::query()->withoutGlobalScopes()->findOrFail($this->till->id);
        $this->assertEmpty($till->settings['receipt_printer_id'] ?? null);
    }

    #[Test]
    public function a_printer_with_receipts_waiting_is_kept(): void
    {
        PosPrintJob::query()->create([
            'gym_id' => $this->gym->id,
            'pos_printer_id' => $this->printer->id,
            'pos_register_id' => $this->till->id,
            'job_type' => 'test_page',
            'status' => PosPrintJob::STATUS_QUEUED,
            'payload' => ['kind' => 'test_page'],
        ]);

        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/devices/printer/'.$this->printer->id.'/delete')
            ->assertStatus(422);

        $this->assertDatabaseHas('pos_printers', ['id' => $this->printer->id]);
    }

    #[Test]
    public function another_gyms_printer_cannot_be_removed_from_this_till(): void
    {
        $otherGym = Gym::factory()->create([
            'gym_package_id' => $this->gym->gym_package_id,
            'currency' => 'GBP',
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $theirs = $this->makePrinter($otherGym, 'Their printer', '192.168.1.91');

        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/devices/printer/'.$theirs->id.'/delete')
            ->assertNotFound();

        $this->assertDatabaseHas('pos_printers', ['id' => $theirs->id]);
    }

    private function makePrinter(Gym $gym, string $name, string $address): PosPrinter
    {
        return PosPrinter::query()->create([
            'gym_id' => $gym->id,
            'name' => $name,
            'purpose' => PosPrinter::PURPOSE_RECEIPT,
            'connection_type' => 'network',
            'address' => $address,
            'paper_size' => '80mm',
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    private function makeTill(PosPrinter $printer): PosRegister
    {
        $till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
            'settings' => ['receipt_printer_id' => $printer->id],
        ]);

        PosRegisterSession::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $till->id,
            'opened_by_user_id' => $this->staff->id,
            'opened_at' => now(),
            'opening_float' => 0,
        ]);

        return $till;
    }
}
