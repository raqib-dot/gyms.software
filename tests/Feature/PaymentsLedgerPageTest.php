<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsPaymentsPayload;
use Tests\TestCase;

class PaymentsLedgerPageTest extends TestCase
{
    use RefreshDatabase, ReadsPaymentsPayload;

    private const NOW = '2026-08-05 10:00:00';

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse(self::NOW));

        $this->gym = Gym::factory()->create([
            'currency' => 'GBP',
            'country' => 'GB',
        ]);

        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function the_ledger_ships_every_payment_with_its_member_amount_and_status(): void
    {
        $member = $this->member('Zach', 'Matthews');

        $payment = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'payment_reference' => 'PAY260805ABCDEFGH',
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'card_brand' => 'visa',
            'card_last_four' => '4242',
            'amount' => 39.00,
            'status' => 'succeeded',
            'processed_at' => Carbon::parse(self::NOW),
        ]);

        $response = $this->actingAs($this->owner)->get(route('payments.index'))->assertOk();
        $payload = $this->paymentsPayload($response);

        $this->assertSame('Payments', $payload['meta']['title']);
        $this->assertSame('£', $payload['meta']['currency_symbol']);

        $row = $this->paymentRow($payload, $payment->payment_reference);
        $this->assertNotNull($row);
        $this->assertSame('Zach Matthews', $row['member']['name']);
        $this->assertSame('ZM', $row['member']['initials']);
        $this->assertSame('£39.00', $row['amount']['formatted']);
        $this->assertSame('succeeded', $row['status']['key']);
        $this->assertSame('good', $row['status']['tone']);
        $this->assertSame('Card', $row['method']['label']);
        $this->assertSame('4242', $row['method']['last_four']);
        $this->assertSame('Stripe', $row['provider']['label']);
    }

    #[Test]
    public function a_payment_with_no_member_reads_as_a_walk_in(): void
    {
        $payment = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => null,
            'status' => 'succeeded',
        ]);

        $payload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );

        $row = $this->paymentRow($payload, $payment->payment_reference);
        $this->assertNotNull($row);
        $this->assertTrue($row['member']['is_walk_in']);
        $this->assertSame('Walk-in payment', $row['member']['name']);
    }

    #[Test]
    public function the_metric_tiles_count_what_is_collected_pending_and_failed(): void
    {
        $member = $this->member('Nikki', 'Butler');

        Payment::factory()->count(3)->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'amount' => 50.00,
            'status' => 'succeeded',
            'processed_at' => Carbon::parse(self::NOW),
            'refund_amount' => 0,
        ]);

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'amount' => 20.00,
            'status' => 'pending',
        ]);

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'amount' => 30.00,
            'status' => 'failed',
        ]);

        $payload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );

        $this->assertSame('5', $this->paymentMetric($payload, 'total')['value']);
        $this->assertSame('1', $this->paymentMetric($payload, 'pending')['value']);
        $this->assertSame('1', $this->paymentMetric($payload, 'failed')['value']);
        $this->assertSame('£150.00', $this->paymentMetric($payload, 'collected')['value']);
        $this->assertSame('£150.00', $this->paymentMetric($payload, 'month_revenue')['value']);
    }

    #[Test]
    public function refunds_come_off_what_the_gym_actually_kept(): void
    {
        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member('Karen', 'Young')->id,
            'amount' => 100.00,
            'refund_amount' => 25.00,
            'status' => 'succeeded',
            'processed_at' => Carbon::parse(self::NOW),
        ]);

        $payload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );

        $this->assertSame('£75.00', $this->paymentMetric($payload, 'collected')['value']);
    }

    #[Test]
    public function the_status_filter_narrows_the_ledger(): void
    {
        $member = $this->member('Evie', 'Powell');

        $failed = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
        ]);

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'succeeded',
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('payments.data', ['status' => 'failed']))
            ->assertOk();

        $references = array_column($response->json('payments'), 'reference');

        $this->assertSame([$failed->payment_reference], $references);
        $this->assertSame(1, $response->json('pagination.total'));
    }

    #[Test]
    public function the_search_box_finds_a_payment_by_member_name(): void
    {
        $wanted = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member('Heather', 'Thompson')->id,
        ]);

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member('Lauren', 'Bailey')->id,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('payments.data', ['search' => 'Heather']))
            ->assertOk();

        $this->assertSame(
            [$wanted->payment_reference],
            array_column($response->json('payments'), 'reference')
        );
    }

    #[Test]
    public function payments_from_another_gym_never_appear(): void
    {
        $otherGym = Gym::factory()->create(['country' => 'GB']);

        Payment::factory()->create([
            'gym_id' => $otherGym->id,
            'user_id' => User::factory()->create(['gym_id' => $otherGym->id])->id,
        ]);

        $payload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );

        $this->assertSame([], $payload['board']['payments']);
        $this->assertSame('0', $this->paymentMetric($payload, 'total')['value']);
    }

    #[Test]
    public function the_three_payment_methods_arrive_with_their_on_off_state(): void
    {
        $payload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );

        $this->assertCount(3, $payload['methods']);
        $this->assertNotNull($this->paymentMethod($payload, 'stripe'));
        $this->assertNotNull($this->paymentMethod($payload, 'gocardless'));

        $cash = $this->paymentMethod($payload, 'cash_at_reception');
        $this->assertTrue($cash['enabled'], 'Cash at the till is on by default.');
        $this->assertTrue($cash['supported']);
    }

    #[Test]
    public function turning_a_method_on_writes_the_setting_the_integrations_screen_reads(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'stripe', 'enabled' => true])
            ->assertOk();

        $this->gym->refresh();

        $this->assertTrue(data_get($this->gym->settings, 'payments.providers.stripe.enabled'));
        $this->assertTrue(data_get($this->gym->settings, 'integrations.stripe.enabled'));
        $this->assertContains('stripe', data_get($this->gym->settings, 'payments.surfaces.member_portal.methods'));
    }

    #[Test]
    public function turning_a_method_off_leaves_the_other_two_alone(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'stripe', 'enabled' => true])
            ->assertOk();
        $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'gocardless', 'enabled' => true])
            ->assertOk();
        $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'stripe', 'enabled' => false])
            ->assertOk();

        $this->gym->refresh();

        $this->assertFalse(data_get($this->gym->settings, 'payments.providers.stripe.enabled'));
        $this->assertTrue(data_get($this->gym->settings, 'payments.providers.gocardless.enabled'));
    }

    #[Test]
    public function cash_stays_on_when_both_providers_are_off(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'cash_at_reception', 'enabled' => false])
            ->assertOk();

        $this->gym->refresh();

        $this->assertTrue(data_get($this->gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception'));
        $this->assertStringContainsString('stays on', $response->json('message'));
    }

    #[Test]
    public function switching_cash_leaves_a_connected_provider_nobody_switched_by_hand_on(): void
    {
        // Connecting Stripe or GoCardless stores no on/off flag, and checkout
        // treats a connected provider with no flag as on. One switch here
        // rewrites all three, so they must be read the way checkout reads them.
        GymPaymentConnection::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_ledger_1',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
        GymPaymentConnection::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_LEDGER_1',
            'metadata' => ['creditor_verification_status' => 'successful'],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'cash_at_reception', 'enabled' => false])
            ->assertOk();

        $methods = collect($response->json('methods'))->keyBy('key');
        $this->assertTrue($methods['stripe']['enabled']);
        $this->assertTrue($methods['gocardless']['enabled']);
        $this->assertFalse($methods['cash_at_reception']['enabled']);

        $gym = $this->gym->fresh();
        $availability = app(PaymentMethodAvailabilityService::class);

        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));
        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'gocardless'));
        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present'));
    }

    #[Test]
    public function a_provider_the_gym_country_cannot_use_is_refused(): void
    {
        $this->gym->forceFill(['country' => 'CN'])->save();

        $this->actingAs($this->owner)
            ->postJson(route('payments.methods'), ['method' => 'stripe', 'enabled' => true])
            ->assertStatus(422);

        $this->gym->refresh();
        $this->assertNotTrue(data_get($this->gym->settings, 'payments.providers.stripe.enabled'));
    }

    #[Test]
    public function staff_without_finance_rights_cannot_change_the_methods(): void
    {
        $receptionist = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'receptionist',
        ]);

        $this->actingAs($receptionist)
            ->postJson(route('payments.methods'), ['method' => 'stripe', 'enabled' => true])
            ->assertForbidden();
    }

    #[Test]
    public function front_desk_and_managers_cannot_switch_payment_methods_but_can_still_take_cash(): void
    {
        // The switches rewrite gym-wide settings (website, portal and kiosk
        // payment methods) that only the owner may change elsewhere.
        $settingsBefore = $this->gym->fresh()->settings;

        foreach ([User::ROLE_GYM_FRONT_DESK, User::ROLE_GYM_MANAGER] as $role) {
            $staff = User::factory()->create([
                'gym_id' => $this->gym->id,
                'role' => $role,
            ]);

            $this->actingAs($staff)
                ->postJson(route('payments.methods'), ['method' => 'stripe', 'enabled' => false])
                ->assertForbidden();

            $payload = $this->paymentsPayload(
                $this->actingAs($staff)->get(route('payments.index'))->assertOk()
            );
            $this->assertFalse($payload['permissions']['manage'], "{$role} sees the method switches.");
            $this->assertTrue($payload['permissions']['collect'], "{$role} lost the till.");

            $this->actingAs($staff)
                ->postJson(route('payments.collect'), [
                    'member_id' => $this->member('Desk', ucfirst(str_replace('_', '', $role)))->id,
                    'amount' => 5,
                ])
                ->assertOk();
        }

        $this->assertEquals($settingsBefore, $this->gym->fresh()->settings);

        $ownerPayload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );
        $this->assertTrue($ownerPayload['permissions']['manage']);
    }

    #[Test]
    public function cash_taken_at_the_till_is_saved_in_the_gym_currency(): void
    {
        $this->gym->forceFill(['currency' => 'EUR'])->save();
        $member = $this->member('Lena', 'Vogel');

        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), [
                'member_id' => $member->id,
                'amount' => 12.50,
            ])
            ->assertOk();

        $payment = Payment::query()
            ->where('payment_reference', $response->json('reference'))
            ->firstOrFail();

        // Saved as GBP before, so the receipt and payment page said £.
        $this->assertSame('EUR', $payment->currency);
    }

    #[Test]
    public function the_repair_puts_earlier_till_cash_back_in_the_gym_currency(): void
    {
        $this->gym->forceFill(['currency' => 'EUR'])->save();
        $member = $this->member('Lena', 'Vogel');

        $cash = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'currency' => 'GBP',
            'status' => 'succeeded',
            'metadata' => ['collected_at_till' => true],
        ]);
        $refund = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'currency' => 'GBP',
            'amount' => -5,
            'status' => 'refunded',
            'metadata' => ['refund_entry' => true, 'refund_for_payment_id' => $cash->id],
        ]);

        // A gym with other payments in pounds may have traded in pounds when
        // it took the cash, so it is left for someone to check.
        $switched = Gym::factory()->create(['currency' => 'USD']);
        $switchedMember = User::factory()->create(['gym_id' => $switched->id, 'role' => 'member']);
        $switchedCash = Payment::factory()->create([
            'gym_id' => $switched->id,
            'user_id' => $switchedMember->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'currency' => 'GBP',
            'status' => 'succeeded',
            'metadata' => ['collected_at_till' => true],
        ]);
        Payment::factory()->create([
            'gym_id' => $switched->id,
            'user_id' => $switchedMember->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'currency' => 'GBP',
            'status' => 'succeeded',
        ]);

        \Illuminate\Support\Facades\Log::spy();

        $connection = \Illuminate\Support\Facades\DB::getDefaultConnection();
        \App\Support\Billing\TillCashCurrencyRepair::run($connection, $connection);
        // Twice, as a second deploy would: nothing more changes.
        \App\Support\Billing\TillCashCurrencyRepair::run($connection, $connection);

        $this->assertSame('EUR', $cash->fresh()->currency);
        $this->assertSame('EUR', $refund->fresh()->currency);
        $this->assertSame('GBP', $switchedCash->fresh()->currency);

        // The gym left alone is named with a count and the statement to run
        // once someone knows the till took dollars.
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => ($context['gym_id'] ?? null) === (int) $switched->id
                && $message === 'Left 1 cash payment(s) taken at the till for gym '.$switched->id.' in GBP. The gym has 1 other payment(s) in GBP, so it may have traded in pounds then. If the till took USD, run fix_by_hand on the database that holds its payments.'
                && ($context['other_gbp_payment_count'] ?? null) === 1
                && ($context['fix_by_hand'] ?? null) === "UPDATE payments SET currency = 'USD' WHERE gym_id = {$switched->id} AND currency = 'GBP' AND id IN ({$switchedCash->id});");
    }

    #[Test]
    public function taking_cash_at_the_till_writes_a_settled_payment(): void
    {
        $member = $this->member('Abigail', 'Jones');

        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), [
                'member_id' => $member->id,
                'amount' => 26.75,
                'note' => 'Day pass',
            ])
            ->assertOk();

        $payment = Payment::query()
            ->where('payment_reference', $response->json('reference'))
            ->firstOrFail();

        $this->assertSame((int) $this->gym->id, (int) $payment->gym_id);
        $this->assertSame((int) $member->id, (int) $payment->user_id);
        $this->assertSame('26.75', (string) $payment->amount);
        $this->assertSame('cash', $payment->payment_method);
        $this->assertSame('manual', $payment->payment_provider);
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame('Day pass', $payment->notes);
        $this->assertTrue(data_get($payment->metadata, 'collected_at_till'));
    }

    #[Test]
    public function taking_cash_sends_back_headline_tiles_that_include_it(): void
    {
        // The tiles were only built for the first page load, so after staff
        // recorded cash the totals at the top still left it out. The gym
        // trades in euros so the tiles must not fall back to pounds either.
        $this->gym->forceFill(['currency' => 'EUR'])->save();
        $member = $this->member('Abigail', 'Jones');

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'amount' => 50.00,
            'status' => 'succeeded',
            'processed_at' => Carbon::parse(self::NOW),
            'refund_amount' => 0,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), [
                'member_id' => $member->id,
                'amount' => 26.75,
            ])
            ->assertOk();

        $metrics = collect($response->json('metrics'))->keyBy('key');

        $this->assertSame('2', $metrics['total']['value']);
        $this->assertSame('€76.75', $metrics['collected']['value']);
        $this->assertSame('€76.75', $metrics['month_revenue']['value']);
    }

    #[Test]
    public function retrying_a_payment_sends_back_headline_tiles_that_include_it(): void
    {
        // Retry refreshed the table but not the totals above it, so a payment
        // that went through on retry was missing from Collected and This month.
        $member = $this->member('Priya', 'Shah');

        $failed = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'payment_method' => 'card',
            'amount' => 40.00,
            'status' => 'failed',
            'retry_count' => 0,
            'processed_at' => Carbon::parse(self::NOW),
            'refund_amount' => 0,
        ]);

        // Standing in for the card company: the retry is a new attempt, and
        // this time it goes through.
        $this->mock(PaymentService::class, function ($mock) use ($failed): void {
            $mock->shouldReceive('retryPayment')->once()->andReturnUsing(
                fn (): Payment => Payment::factory()->create([
                    'gym_id' => $failed->gym_id,
                    'user_id' => $failed->user_id,
                    'payment_method' => 'card',
                    'amount' => 40.00,
                    'status' => 'succeeded',
                    'retry_count' => 1,
                    'processed_at' => now(),
                    'refund_amount' => 0,
                ])
            );
        });

        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $failed))
            ->assertOk()
            ->assertJsonPath('message', 'Payment collected.');

        $metrics = collect($response->json('metrics'))->keyBy('key');

        $this->assertSame('2', $metrics['total']['value']);
        $this->assertSame('£40.00', $metrics['collected']['value']);
        $this->assertSame('£40.00', $metrics['month_revenue']['value']);
    }

    #[Test]
    public function cash_cannot_be_taken_while_the_method_is_switched_off(): void
    {
        $settings = is_array($this->gym->settings) ? $this->gym->settings : [];
        data_set($settings, 'payments.surfaces.kiosk_registration.pay_at_reception', false);
        $this->gym->forceFill(['settings' => $settings])->save();

        $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), [
                'member_id' => $this->member('Sam', 'Reed')->id,
                'amount' => 10,
            ])
            ->assertStatus(422);

        $this->assertSame(0, Payment::query()->where('gym_id', $this->gym->id)->count());
    }

    #[Test]
    public function cash_cannot_be_taken_for_a_member_of_another_gym(): void
    {
        $otherGym = Gym::factory()->create(['country' => 'GB']);
        $stranger = User::factory()->create(['gym_id' => $otherGym->id, 'role' => 'member']);

        $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), [
                'member_id' => $stranger->id,
                'amount' => 10,
            ])
            ->assertStatus(422);
    }

    #[Test]
    public function a_payment_with_no_retries_left_cannot_be_retried(): void
    {
        $payment = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member('Rhys', 'Owen')->id,
            'status' => 'failed',
            'retry_count' => 3,
        ]);

        $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $payment))
            ->assertStatus(422);
    }

    #[Test]
    public function the_provider_strip_reports_what_each_method_took_today(): void
    {
        $member = $this->member('Nikki', 'Butler');

        Payment::factory()->count(2)->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'payment_provider' => 'stripe',
            'payment_method' => 'card',
            'amount' => 25.00,
            'status' => 'succeeded',
            'created_at' => Carbon::parse(self::NOW),
        ]);

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'payment_provider' => 'stripe',
            'payment_method' => 'card',
            'amount' => 25.00,
            'status' => 'failed',
            'created_at' => Carbon::parse(self::NOW),
        ]);

        $payload = $this->paymentsPayload(
            $this->actingAs($this->owner)->get(route('payments.index'))->assertOk()
        );

        $stripe = $this->paymentProvider($payload, 'stripe');
        $this->assertSame('£50.00', $stripe['volume']);
        $this->assertSame(3, $stripe['transactions']);
        $this->assertEqualsWithDelta(66.7, $stripe['success_rate'], 0.1);
    }

    #[Test]
    public function the_failure_card_groups_reasons_staff_can_act_on(): void
    {
        $member = $this->member('Evie', 'Powell');

        Payment::factory()->count(2)->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'failure_reason' => 'Insufficient funds in the account',
            'amount' => 40.00,
        ]);

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'failed',
            'failure_reason' => 'Card was declined by the issuer',
            'amount' => 30.00,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('payments.insights'))
            ->assertOk();

        $reasons = collect($response->json('failures.reasons'))->keyBy('label');

        $this->assertSame(2, $reasons['Insufficient funds']['count']);
        $this->assertSame('£80.00', $reasons['Insufficient funds']['amount']);
        $this->assertSame(1, $reasons['Card declined']['count']);
    }

    #[Test]
    public function the_upcoming_card_totals_what_is_scheduled_ahead(): void
    {
        $member = $this->member('Karen', 'Young');

        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'pending',
            'amount' => 49.00,
            'scheduled_date' => Carbon::parse(self::NOW)->addDays(2)->toDateString(),
        ]);

        // Beyond the default seven-day window, so it must not be counted.
        Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'status' => 'pending',
            'amount' => 99.00,
            'scheduled_date' => Carbon::parse(self::NOW)->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson(route('payments.insights'))
            ->assertOk();

        $this->assertSame(1, $response->json('upcoming.total_count'));
        $this->assertSame('£49.00', $response->json('upcoming.total_amount'));

        $wider = $this->actingAs($this->owner)
            ->getJson(route('payments.insights', ['upcoming_range' => 30]))
            ->assertOk();

        $this->assertSame(2, $wider->json('upcoming.total_count'));
        $this->assertSame('£148.00', $wider->json('upcoming.total_amount'));
    }

    private function member(string $first, string $last): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'first_name' => $first,
            'last_name' => $last,
        ]);
    }
}
