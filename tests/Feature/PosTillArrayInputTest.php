<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PosPrinter;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The till reads a handful of fields straight off the request with no rule in
 * front of them. Each one is meant to be a short piece of text, and a body that
 * sends a list there instead used to end in "Array to string conversion" and a
 * 500. A list is now read as nothing sent, or left for the cart rules to refuse.
 */
class PosTillArrayInputTest extends TestCase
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
    public function a_list_for_the_session_id_is_refused_as_no_session_id(): void
    {
        $body = ['session_instance_id' => ['a'], 'device_id' => ['b'], 'mode' => ['c'], 'terminal_version' => ['d']];

        $this->till('session/claim', $body)->assertStatus(422)->assertJsonPath('ok', false);
        $this->till('session/takeover', $body)->assertStatus(422)->assertJsonPath('ok', false);
        $this->till('session/heartbeat', $body)->assertStatus(422)->assertJsonPath('error', 'not_registered');
        $this->till('session/release', $body)->assertOk()->assertJsonPath('released', true);
    }

    #[Test]
    public function a_claim_with_lists_beside_a_real_session_id_still_claims_the_till(): void
    {
        $body = ['session_instance_id' => 'tab-1', 'device_id' => ['b'], 'mode' => ['c'], 'terminal_version' => ['d']];

        $this->till('session/claim', $body)->assertOk()->assertJsonPath('status', 'active');
        $this->till('session/heartbeat', $body)->assertOk();

        $this->assertDatabaseHas('pos_register_active_sessions', [
            'pos_register_id' => $this->till->id,
            'session_instance_id' => 'tab-1',
            'device_id' => null,
            'mode' => 'owner',
        ]);
    }

    #[Test]
    public function a_list_for_the_drawer_reason_opens_the_drawer_as_a_plain_no_sale(): void
    {
        $this->till('devices/cash-drawer/open', ['reason' => ['cash_sale']])
            ->assertOk()
            ->assertJsonPath('queued', true);
    }

    #[Test]
    public function a_list_for_a_discount_type_is_a_validation_error_at_checkout_and_on_hold(): void
    {
        foreach (['orders/checkout', 'orders/hold'] as $path) {
            $this->till($path, $this->cart(['cart_discount_type' => ['x'], 'cart_discount_value' => 5]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('cart_discount_type');

            $this->till($path, $this->cart(['discount' => ['type' => ['x'], 'value' => 5]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('discount.type');
        }

        $this->assertSame(0, Transaction::query()->count());
    }

    #[Test]
    public function a_list_for_the_void_reason_or_the_reprint_reference_is_read_as_blank(): void
    {
        $this->till('orders/checkout', $this->cart())->assertOk();

        $sale = Transaction::query()->where('gym_id', $this->gym->id)->latest('id')->firstOrFail();

        $this->till('orders/'.$sale->id.'/reprint-receipt', ['printed_locally' => true, 'client_ref' => ['a']])
            ->assertOk();

        // A paid sale is refunded, not voided, so the void is tried on a held bill.
        $this->till('orders/hold', array_diff_key($this->cart(), ['payments' => true]))->assertOk();

        $held = Transaction::query()->where('gym_id', $this->gym->id)->latest('id')->firstOrFail();
        $this->assertNotSame($sale->id, $held->id);

        $this->till('orders/'.$held->id.'/void', ['reason' => ['a']])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('Voided at the till', $held->refresh()->void_reason);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function till(string $path, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->staff)->postJson('/pos/register/'.$this->till->id.'/'.$path, $body);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function cart(array $extra = []): array
    {
        return $extra + [
            'cart_id' => 'cart-'.Str::random(10),
            'items' => [[
                'product_name' => 'Day pass',
                'quantity' => 1,
                'unit_price' => 10.00,
            ]],
            'payments' => [[
                'method' => 'cash',
                'amount' => 10.00,
                'tendered' => 10.00,
            ]],
        ];
    }
}
